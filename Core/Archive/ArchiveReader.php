<?php
namespace Kanboard\Plugin\Lifeboat\Core\Archive;

use InvalidArgumentException;
use Kanboard\Plugin\Lifeboat\Core\Fs\PrivateFile;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use ZipArchive;

/**
 * Reads a decrypted archive zip without ever extracting it wholesale. open() checks every entry against the
 * EntryPolicy before reading a byte, then parses the manifest and requires the entries to be exactly what it
 * lists. Rows and files are streamed; every decompressed byte counts against the policy's caps as it is
 * produced, never trusting the sizes the zip declares.
 *
 * Failures are archive_invalid with context ['rule' => …]; a table whose rows don't match its manifest count
 * and digest is verify_failed; too little free disk for a file is disk_space.
 */
final class ArchiveReader
{
    private const CHUNK = 1 << 16;
    /** Compressed bytes per inflate step: a deflate stream expands at most ~1032x, so ~8 MiB out per step. */
    private const GZ_CHUNK = 8192;

    private ZipArchive $zip;
    private Manifest $manifest;
    /** @var array<string, int> checked entry name => zip index */
    private array $index;
    private int $total = 0;

    private function __construct(private readonly EntryPolicy $policy)
    {
    }

    public static function open(string $plainZipPath, EntryPolicy $p): self
    {
        $r = new self($p);
        $zip = new ZipArchive();
        if (is_link($plainZipPath) || !is_file($plainZipPath) || $zip->open($plainZipPath, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            self::refuse('zip');
        }
        $r->zip = $zip;
        $names = $p->checkZip($zip);
        $r->index = array_flip($names);

        if (!in_array('manifest.json', $names, true)) {
            self::refuse('manifest');
        }
        try {
            $data = json_decode($r->readEntry('manifest.json', $p->maxManifestBytes), true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            self::refuse('manifest');
        }
        if (!is_array($data)) {
            self::refuse('manifest');
        }
        $r->manifest = Manifest::fromArray($data);

        $listed = ['manifest.json' => true];
        foreach ($r->manifest->tables as $t) {
            $listed['tables/'.$t['name'].'.jsonl.gz'] = true;
        }
        foreach ($r->manifest->files as $f) {
            $p->check('files/'.$f['path']);
            $listed['files/'.$f['path']] = true;
        }
        $present = array_fill_keys(array_filter($names, fn (string $n) => !str_ends_with($n, '/')), true);
        if (array_diff_key($present, $listed) !== []) {
            self::refuse('unlisted');
        }
        if (array_diff_key($listed, $present) !== []) {
            self::refuse('missing');
        }

        return $r;
    }

    public function manifest(): Manifest
    {
        return $this->manifest;
    }

    /**
     * The table's rows, decoded line by line from its gzip stream: each line at most maxLineBytes, the table at
     * most maxTableBytes decompressed, and the stored gzip bytes fed to inflate count against the same table
     * and total caps (empty deflate blocks inflate to nothing). A row is a JSON object whose keys are exactly
     * the manifest's columns and whose values are int, string or null. After the last
     * row the count and the SHA-256 of the decompressed stream must equal the manifest's (verify_failed).
     *
     * @return \Generator<int, array<string, int|string|null>>
     */
    public function rows(string $table): \Generator
    {
        $meta = $this->manifest->table($table) ?? self::refuse('unlisted');
        $columns = $meta['columns'];
        sort($columns, SORT_STRING);
        $stream = $this->stream('tables/'.$table.'.jsonl.gz');
        $inflate = inflate_init(ZLIB_ENCODING_GZIP);
        $ctx = hash_init('sha256');
        $buffer = '';
        $tableBytes = 0;
        $fed = 0;
        $ended = false;
        $rows = 0;
        try {
            while (!feof($stream)) {
                $chunk = fread($stream, self::GZ_CHUNK);
                if ($chunk === false) {
                    self::refuse('unreadable');
                }
                if ($chunk === '') {
                    continue;
                }
                if ($ended) {
                    self::refuse('gzip');
                }
                $fed += strlen($chunk);
                if ($fed > $this->policy->maxTableBytes) {
                    self::refuse('table_size');
                }
                $this->count(strlen($chunk));
                $out = @inflate_add($inflate, $chunk, ZLIB_SYNC_FLUSH);
                if ($out === false) {
                    self::refuse('gzip');
                }
                if (inflate_get_status($inflate) === ZLIB_STREAM_END) {
                    $ended = true;
                    if (inflate_get_read_len($inflate) !== $fed) {
                        self::refuse('gzip');
                    }
                }
                $tableBytes += strlen($out);
                if ($tableBytes > $this->policy->maxTableBytes) {
                    self::refuse('table_size');
                }
                $this->count(strlen($out));
                hash_update($ctx, $out);
                $buffer .= $out;

                $at = 0;
                while (($nl = strpos($buffer, "\n", $at)) !== false) {
                    if ($nl - $at > $this->policy->maxLineBytes) {
                        self::refuse('line');
                    }
                    $rows++;
                    yield self::row(substr($buffer, $at, $nl - $at), $columns);
                    $at = $nl + 1;
                }
                $buffer = substr($buffer, $at);
                if (strlen($buffer) > $this->policy->maxLineBytes) {
                    self::refuse('line');
                }
            }
        } finally {
            fclose($stream);
        }
        if (!$ended || $buffer !== '') {
            self::refuse('gzip');
        }
        if ($rows !== $meta['rows'] || hash_final($ctx) !== $meta['sha256']) {
            throw new LifeboatException('verify_failed', ['table' => $table]);
        }
    }

    /**
     * Writes the manifest-listed attachment files/<path> to <$destDir>/<path>: parent directories are created
     * 0700 and may not be symlinks or leave $destDir; the bytes go to a 0600 part file beside the target, are
     * checked against the manifest's size and SHA-256 as they stream, and only then renamed over the target
     * (a new inode: an existing file or hardlink at the target is replaced, never written through).
     */
    public function extractFile(string $path, string $dest): void
    {
        $this->policy->check('files/'.$path);
        $meta = $this->manifest->file($path) ?? self::refuse('unlisted');
        $size = $meta['size'];
        if ($this->total + $size > $this->policy->maxTotalBytes) {
            self::refuse('total_size');
        }
        $root = realpath($dest);
        if ($root === false || !is_dir($root)) {
            throw new InvalidArgumentException('Destination is not a directory');
        }
        $free = ($this->policy->freeBytes)($root);
        if ($free !== false && $free < $size) {
            throw new LifeboatException('disk_space', ['need' => $size]);
        }

        $segments = explode('/', $path);
        $file = array_pop($segments);
        $dir = $root;
        foreach ($segments as $segment) {
            $dir .= '/'.$segment;
            if (is_link($dir) || (file_exists($dir) && !is_dir($dir))) {
                self::refuse('destination');
            }
            PrivateFile::directory($dir);
        }
        if (realpath($dir) !== $dir) {
            self::refuse('destination');
        }
        $target = $dir.'/'.$file;
        if (!is_link($target) && is_dir($target)) {
            self::refuse('destination');
        }

        $part = $dir.'/.lifeboat-'.bin2hex(random_bytes(8)).'.part';
        $out = PrivateFile::create($part);
        $in = null;
        try {
            $in = $this->stream('files/'.$path);
            $ctx = hash_init('sha256');
            $n = 0;
            while (!feof($in)) {
                $chunk = fread($in, self::CHUNK);
                if ($chunk === false) {
                    self::refuse('unreadable');
                }
                $n += strlen($chunk);
                if ($n > $size) {
                    self::refuse('size');
                }
                $this->count(strlen($chunk));
                hash_update($ctx, $chunk);
                PrivateFile::writeAll($out, $chunk);
            }
            if ($n !== $size) {
                self::refuse('size');
            }
            if (hash_final($ctx) !== $meta['sha256']) {
                self::refuse('sha256');
            }
            if (!fflush($out) || !fsync($out)) {
                throw new \RuntimeException('Write failed');
            }
            fclose($out);
            $out = null;
            if (!rename($part, $target)) {
                throw new \RuntimeException('Cannot move the file into place');
            }
        } finally {
            if ($out !== null) {
                fclose($out);
            }
            if ($in !== null) {
                fclose($in);
            }
            if (file_exists($part)) {
                @unlink($part);
            }
        }
    }

    public function close(): void
    {
        $this->zip->close();
    }

    /** @return resource reading the entry open() checked under this name, by its zip index */
    private function stream(string $entry)
    {
        $s = isset($this->index[$entry]) ? $this->zip->getStreamIndex($this->index[$entry]) : false;
        if ($s === false) {
            self::refuse('unreadable');
        }
        return $s;
    }

    private function readEntry(string $entry, int $cap): string
    {
        $s = $this->stream($entry);
        try {
            $bytes = '';
            while (!feof($s)) {
                $chunk = fread($s, self::CHUNK);
                if ($chunk === false) {
                    self::refuse('unreadable');
                }
                $this->count(strlen($chunk));
                $bytes .= $chunk;
                if (strlen($bytes) > $cap) {
                    self::refuse('manifest_size');
                }
            }
            return $bytes;
        } finally {
            fclose($s);
        }
    }

    private function count(int $bytes): void
    {
        $this->total += $bytes;
        if ($this->total > $this->policy->maxTotalBytes) {
            self::refuse('total_size');
        }
    }

    /**
     * @param string[] $columns the manifest's columns, sorted (rows are written sorted by column name)
     * @return array<string, int|string|null>
     */
    private static function row(string $line, array $columns): array
    {
        if ($line === '' || $line[0] !== '{') {
            self::refuse('row');
        }
        try {
            $row = json_decode($line, true, 2, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            self::refuse('json');
        }
        if (array_map('strval', array_keys($row)) !== $columns) {
            self::refuse('columns');
        }
        foreach ($row as $value) {
            if (!(is_int($value) || is_string($value) || $value === null)) {
                self::refuse('row');
            }
        }
        return $row;
    }

    private static function refuse(string $rule): never
    {
        throw new LifeboatException('archive_invalid', ['rule' => $rule]);
    }
}
