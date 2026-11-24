<?php
namespace Kanboard\Plugin\Lifeboat\Core\Archive;

use InvalidArgumentException;
use Kanboard\Plugin\Lifeboat\Core\Data\TableHasher;
use Kanboard\Plugin\Lifeboat\Core\Db\TableInfo;
use Kanboard\Plugin\Lifeboat\Core\Fs\PrivateFile;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use ZipArchive;

/**
 * Builds the plaintext zip (spec: Archive) under tmp/: tables/<name>.jsonl.gz, files/<path>, then
 * manifest.json last. ZipArchive reads added files only at close(), so each table is gzip-streamed into its
 * own 0600 temp file next to the zip and those temp files live until finish() or abort().
 *
 * An unfinished writer aborts when it is destroyed (an exception unwinding past it). A fatal error or a killed
 * process is different: ext/zip's own free handler still runs zip_close and can leave a partial plaintext zip
 * (and table temp files) in tmp/. Removing those is the job of the start-of-run TempFiles::sweep() and of the
 * caller's shutdown handler, not this class.
 */
final class ArchiveWriter
{
    private const FLUSH_BYTES = 1 << 16;

    private ZipArchive $zip;
    private TempFiles $temps;
    private EntryPolicy $policy;
    /** @var list<string> */
    private array $tempPaths = [];
    /** @var array<string, array{rows: int, sha256: string, columns: list<string>, float_precision: array<string, string>}> */
    private array $tables = [];
    /** @var list<array{path: string, size: int, sha256: string}> */
    private array $files = [];
    /** @var array<string, string> lower-cased path => crc32b (hex) recorded at addFile() */
    private array $fileCrc = [];
    private bool $done = false;

    private function __construct(private readonly string $path)
    {
    }

    /** Opens a new zip at $tmpZipPath (created 0600 if it doesn't exist; an existing file is overwritten). */
    public static function open(string $tmpZipPath): self
    {
        $w = new self($tmpZipPath);
        $w->temps = new TempFiles(dirname($tmpZipPath));
        $w->policy = new EntryPolicy();
        if (!file_exists($tmpZipPath)) {
            fclose(PrivateFile::create($tmpZipPath));
        }
        $w->zip = new ZipArchive();
        if ($w->zip->open($tmpZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Cannot open the archive for writing');
        }

        return $w;
    }

    /**
     * Streams the rows (Normaliser::row() output, canonical order) into tables/<name>.jsonl.gz, one line per
     * row exactly as TableHasher hashes it over the table's columns and float precision.
     *
     * @param iterable<array<string, int|string|null>> $normalisedRows
     * @return array{rows: int, sha256: string}
     */
    public function addTable(string $name, TableInfo $t, iterable $normalisedRows): array
    {
        $this->live();
        $entry = 'tables/'.$name.'.jsonl.gz';
        $this->policy->check($entry);
        if (isset($this->tables[$name])) {
            throw new InvalidArgumentException('Table already added');
        }
        $columns = array_keys($t->columns);
        $precision = array_filter(array_map(fn (array $c) => $c['float'], $t->columns), fn ($p) => $p !== null);
        $hasher = new TableHasher($columns, $precision);

        $tmp = $this->temps->create('.jsonl.gz');
        try {
            $fh = fopen($tmp, 'wb');
            if ($fh === false) {
                throw new \RuntimeException('Cannot open a table temp file');
            }
            try {
                $deflate = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]);
                $buffer = '';
                foreach ($normalisedRows as $row) {
                    try {
                        $buffer .= $hasher->add($row)."\n";
                    } catch (\JsonException $e) {
                        throw new LifeboatException('invalid_utf8', ['table' => $name, 'row' => $hasher->rows() + 1], $e);
                    }
                    if (strlen($buffer) >= self::FLUSH_BYTES) {
                        PrivateFile::writeAll($fh, deflate_add($deflate, $buffer, ZLIB_NO_FLUSH));
                        $buffer = '';
                    }
                }
                PrivateFile::writeAll($fh, deflate_add($deflate, $buffer, ZLIB_FINISH));
            } finally {
                fclose($fh);
            }
            if (!$this->zip->addFile($tmp, $entry) || !$this->zip->setCompressionName($entry, ZipArchive::CM_STORE)) {
                throw new \RuntimeException('Cannot add a table to the archive');
            }
        } catch (\Throwable $e) {
            $this->temps->release($tmp);
            throw $e;
        }
        $this->tempPaths[] = $tmp;
        $this->tables[$name] = ['rows' => $hasher->rows(), 'sha256' => $hasher->digest(), 'columns' => $columns, 'float_precision' => $precision];

        return ['rows' => $hasher->rows(), 'sha256' => $hasher->digest()];
    }

    /**
     * Adds an attachment as files/<relative>. $absolute must be a regular file, not a symlink. Its size and
     * SHA-256 are recorded now (files() returns them for the manifest); ZipArchive reads it at finish().
     */
    public function addFile(string $relative, string $absolute): void
    {
        $this->live();
        $this->policy->check('files/'.$relative);
        if (is_link($absolute) || !is_file($absolute)) {
            throw new InvalidArgumentException('Not a regular file');
        }
        $key = strtolower($relative);
        if (isset($this->fileCrc[$key])) {
            throw new InvalidArgumentException('File already added');
        }
        [$size, $sha256, $crc] = self::digest($absolute);
        if (!$this->zip->addFile($absolute, 'files/'.$relative)) {
            throw new \RuntimeException('Cannot add a file to the archive');
        }
        $this->files[] = ['path' => $relative, 'size' => $size, 'sha256' => $sha256];
        $this->fileCrc[$key] = $crc;
    }

    /**
     * @return list<array{name: string, rows: int, sha256: string, columns: list<string>, float_precision: array<string, string>}>
     *     the manifest's `tables`, in add order
     */
    public function tables(): array
    {
        $tables = [];
        foreach ($this->tables as $name => $t) {
            $tables[] = ['name' => (string) $name] + $t;
        }

        return $tables;
    }

    /** @return list<array{path: string, size: int, sha256: string}> the manifest's `files`, in add order */
    public function files(): array
    {
        return $this->files;
    }

    /**
     * Writes manifest.json as the last entry and closes the zip. The manifest's tables and files must be
     * exactly what was added (InvalidArgumentException otherwise; the writer stays open to abort()).
     *
     * ZipArchive reads attachments only now, so after close the zip is reopened and each file entry's CRC-32
     * and size compared with what addFile() recorded: an attachment changed in between makes this throw
     * \RuntimeException and discards the zip instead of shipping bytes that disagree with the manifest.
     */
    public function finish(Manifest $m): void
    {
        $this->live();
        $tables = [];
        foreach ($m->tables as $t) {
            $tables[$t['name']] = ['rows' => $t['rows'], 'sha256' => $t['sha256'], 'columns' => $t['columns'], 'float_precision' => $t['float_precision']];
        }
        if (self::canonical($tables) !== self::canonical($this->tables) || $m->files !== $this->files || ($this->files !== [] && !$m->includesFiles)) {
            throw new InvalidArgumentException('Manifest does not match the added entries');
        }
        $json = json_encode($m->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        try {
            if (!$this->zip->addFromString('manifest.json', $json) || !$this->zip->close()) {
                throw new \RuntimeException('Cannot write the archive');
            }
            $this->done = true;
            chmod($this->path, 0600);
            $this->verifyFiles();
        } catch (\Throwable $e) {
            if ($this->done && is_file($this->path) && !is_link($this->path)) {
                @unlink($this->path);
            }
            throw $e;
        } finally {
            $this->releaseTemps();
        }
    }

    /** Discards everything: the zip is never written and its path and the table temp files are deleted. */
    public function abort(): void
    {
        if ($this->done) {
            return;
        }
        $this->done = true;
        try {
            $this->zip->unchangeAll();
            @$this->zip->close();
        } catch (\Throwable) {
            // already closed by a finish() whose close failed; the unlink below still discards the file
        }
        $this->releaseTemps();
        if (is_file($this->path) && !is_link($this->path)) {
            @unlink($this->path);
        }
    }

    public function __destruct()
    {
        if (isset($this->zip)) {
            $this->abort();
        }
    }

    /** @return array{0: int, 1: string, 2: string} size, sha256 and crc32b of the file, in one read */
    private static function digest(string $absolute): array
    {
        $fh = fopen($absolute, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('Cannot read a file for the archive');
        }
        try {
            $sha = hash_init('sha256');
            $crc = hash_init('crc32b');
            $size = 0;
            while (!feof($fh)) {
                $chunk = fread($fh, 1 << 16);
                if ($chunk === false) {
                    throw new \RuntimeException('Cannot read a file for the archive');
                }
                $size += strlen($chunk);
                hash_update($sha, $chunk);
                hash_update($crc, $chunk);
            }
        } finally {
            fclose($fh);
        }

        return [$size, hash_final($sha), hash_final($crc)];
    }

    private function verifyFiles(): void
    {
        if ($this->files === []) {
            return;
        }
        $zip = new ZipArchive();
        if ($zip->open($this->path, ZipArchive::RDONLY) !== true) {
            throw new \RuntimeException('Cannot reopen the archive');
        }
        try {
            foreach ($this->files as $f) {
                $stat = $zip->statName('files/'.$f['path']);
                if ($stat === false || $stat['size'] !== $f['size'] || sprintf('%08x', $stat['crc']) !== $this->fileCrc[strtolower($f['path'])]) {
                    throw new \RuntimeException('An attachment changed while the archive was written');
                }
            }
        } finally {
            $zip->close();
        }
    }

    private function live(): void
    {
        if ($this->done) {
            throw new \LogicException('Archive already finished');
        }
    }

    private function releaseTemps(): void
    {
        foreach ($this->tempPaths as $p) {
            $this->temps->release($p);
        }
        $this->tempPaths = [];
    }

    /** Order-insensitive comparison form: tables by name, float precision by column. */
    private static function canonical(array $tables): array
    {
        ksort($tables, SORT_STRING);
        foreach ($tables as &$t) {
            ksort($t['float_precision'], SORT_STRING);
        }
        return $tables;
    }
}
