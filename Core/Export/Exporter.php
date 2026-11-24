<?php
namespace Kanboard\Plugin\Lifeboat\Core\Export;

use InvalidArgumentException;
use Kanboard\Plugin\Lifeboat\Core\Archive\ArchiveWriter;
use Kanboard\Plugin\Lifeboat\Core\Archive\Manifest;
use Kanboard\Plugin\Lifeboat\Core\Archive\TempFiles;
use Kanboard\Plugin\Lifeboat\Core\Crypto\ArchiveCipher;
use Kanboard\Plugin\Lifeboat\Core\Data\Normaliser;
use Kanboard\Plugin\Lifeboat\Core\Data\RowReader;
use Kanboard\Plugin\Lifeboat\Core\Db\Connection;
use Kanboard\Plugin\Lifeboat\Core\Db\Introspector;
use Kanboard\Plugin\Lifeboat\Core\Db\TableInfo;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use Kanboard\Plugin\Lifeboat\Core\Policy;
use PDO;

/**
 * A backup (spec: Flows → Backup, steps 1–3): pre-flight free disk, snapshot, stream every table but
 * Policy::NEVER_COPIED (Lifeboat's own tables included) into a plaintext zip under tmp/, add the files tree,
 * write the manifest last, then encrypt the zip to ExportRequest::outPath under the manifest's archive id.
 *
 * The plaintext zip and the SQLite snapshot copy are released in a `finally`; on any failure nothing is left
 * at outPath (ArchiveCipher writes a part file and renames only once the last chunk is out).
 */
final class Exporter
{
    /** @var \Closure(string): (int|float|false) */
    private readonly \Closure $freeBytes;

    /**
     * @param ?\Closure(string): (int|float|false) $freeBytes free bytes on the filesystem holding a directory;
     *     defaults to disk_free_space(). false means unknown, and the pre-flight lets the export run.
     */
    public function __construct(private readonly PDO $pdo, private readonly TempFiles $tmp, ?\Closure $freeBytes = null)
    {
        $this->freeBytes = $freeBytes ?? static fn (string $dir): float|false => @disk_free_space($dir);
    }

    public function export(ExportRequest $r): ExportResult
    {
        $files = $r->filesDir === null ? [] : self::walk($r->filesDir);
        $this->preflight($files);

        $id = random_bytes(16);
        $zipPath = $this->tmp->create('.zip');
        try {
            $writer = ArchiveWriter::open($zipPath);
            try {
                $this->addTables($writer);
                foreach ($files as [$relative, $absolute]) {
                    clearstatcache(true, $absolute);
                    if (is_link($absolute) || !is_file($absolute)) {
                        continue; // deleted (or swapped for a link) since the walk: not in the archive
                    }
                    $writer->addFile($relative, $absolute);
                }
                $manifest = new Manifest(
                    archiveId: bin2hex($id),
                    createdAt: time(),
                    kanboardVersion: $r->kanboardVersion,
                    sourceEngine: Connection::driver($this->pdo),
                    plugins: $r->plugins,
                    tables: $writer->tables(),
                    files: $writer->files(),
                    includesFiles: $r->filesDir !== null,
                );
                $writer->finish($manifest);
            } catch (\Throwable $e) {
                $writer->abort();
                throw $e;
            }
            ArchiveCipher::encrypt($zipPath, $r->outPath, $r->key, $id);
        } finally {
            $this->tmp->release($zipPath);
        }

        clearstatcache(true, $r->outPath);
        $size = filesize($r->outPath);
        $sha256 = hash_file('sha256', $r->outPath);
        if ($size === false || $sha256 === false) {
            throw new \RuntimeException('Cannot read the written archive');
        }

        return new ExportResult(bin2hex($id), $r->outPath, $size, $sha256, $manifest);
    }

    /** Streams every exported table from the snapshot. The snapshot ends before files are added. */
    private function addTables(ArchiveWriter $writer): void
    {
        $snapshot = new Snapshot();
        try {
            $read = $snapshot->begin($this->pdo, $this->tmp);
            $introspector = new Introspector($read);
            foreach ($introspector->tables() as $name) {
                if (in_array($name, Policy::NEVER_COPIED, true)) {
                    continue;
                }
                $info = $introspector->table($name);
                $writer->addTable($name, $info, self::normalised($read, $info));
            }
        } finally {
            unset($read, $introspector);
            $snapshot->end();
        }
    }

    /** @return \Generator<int, array<string, int|string|null>> */
    private static function normalised(PDO $pdo, TableInfo $info): \Generator
    {
        foreach ((new RowReader($pdo, $info))->rows() as $row) {
            yield Normaliser::row($row, $info);
        }
    }

    /**
     * Free disk under tmp/ must be at least twice the estimate (table bytes plus the files tree): room for the
     * plaintext zip (and on SQLite the snapshot copy) plus the encrypted archive.
     *
     * @param list<array{0: string, 1: string, 2: int}> $files
     */
    private function preflight(array $files): void
    {
        $estimate = $this->tableBytes() + array_sum(array_column($files, 2));
        $need = 2 * $estimate;
        $free = ($this->freeBytes)($this->tmp->dir());
        if ($free !== false && $free < $need) {
            throw new LifeboatException('disk_space', ['need' => $need, 'free' => (int) $free]);
        }
    }

    /** The engine's own size of the data: SQLite's page count × page size, MySQL data_length, Postgres relation sizes. */
    private function tableBytes(): int
    {
        return match (Connection::driver($this->pdo)) {
            'sqlite' => (int) $this->pdo->query('PRAGMA page_count')->fetchColumn() * (int) $this->pdo->query('PRAGMA page_size')->fetchColumn(),
            'mysql' => (int) $this->pdo->query("SELECT COALESCE(SUM(data_length), 0) FROM information_schema.tables
                WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'")->fetchColumn(),
            'postgres' => (int) $this->pdo->query("SELECT COALESCE(SUM(pg_total_relation_size(c.oid)), 0) FROM pg_class c
                JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p')")->fetchColumn(),
        };
    }

    /**
     * The regular files under $root as [relative path with '/', absolute path, size], sorted by relative path
     * (byte order). Symlinks, to files or directories, are skipped and never followed; so is anything that is
     * neither a file nor a directory.
     *
     * @return list<array{0: string, 1: string, 2: int}>
     */
    private static function walk(string $root): array
    {
        $real = realpath($root);
        if ($real === false || !is_dir($real)) {
            throw new InvalidArgumentException('The files directory is not a directory');
        }
        $files = [];
        self::walkDir($real, '', $files);
        usort($files, fn (array $a, array $b) => strcmp($a[0], $b[0]));

        return $files;
    }

    private static function walkDir(string $dir, string $prefix, array &$files): void
    {
        $names = @scandir($dir);
        if ($names === false) {
            throw new \RuntimeException('Cannot read the files directory');
        }
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir.'/'.$name;
            $relative = $prefix === '' ? $name : $prefix.'/'.$name;
            if (is_link($path)) {
                continue;
            }
            if (is_dir($path)) {
                self::walkDir($path, $relative, $files);
            } elseif (is_file($path)) {
                $size = filesize($path);
                $files[] = [$relative, $path, $size === false ? 0 : $size];
            }
        }
    }
}
