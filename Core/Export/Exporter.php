<?php
namespace Kanboard\Plugin\Lifeboat\Core\Export;

use InvalidArgumentException;
use Kanboard\Plugin\Lifeboat\Core\Archive\ArchiveWriter;
use Kanboard\Plugin\Lifeboat\Core\Archive\EntryPolicy;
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
 * ExportRequest::onStep hears each phase (database, files, encrypt) as it starts.
 *
 * The plaintext zip and the SQLite snapshot copy are released in a `finally`; on any failure nothing is left
 * at outPath (ArchiveCipher writes a part file and renames only once the last chunk is out).
 *
 * Attachment names are checked against the EntryPolicy right after the walk, before the pre-flight and the
 * snapshot (ruling R19): an executable name (.htaccess, x.php …) is skipped and reported in
 * ExportResult::skipped; any other refusal (non-ASCII, a bad segment, a case-insensitive collision) fails at
 * once with archive_invalid {rule, path}, path rawurlencoded per segment. ExportRequest::excludeDirs, the tmp
 * dir and its parent (Lifeboat's own directory) are never walked.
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
        [$files, $skipped] = $r->filesDir === null ? [[], []] : $this->files($r);
        $this->preflight($files, $r->outPath);

        $id = random_bytes(16);
        $zipPath = $this->tmp->create('.zip');
        try {
            $writer = ArchiveWriter::open($zipPath);
            try {
                self::step($r, 'database');
                $this->addTables($writer);
                if ($r->filesDir !== null) {
                    self::step($r, 'files');
                }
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
            self::step($r, 'encrypt');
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

        return new ExportResult(bin2hex($id), $r->outPath, $size, $sha256, $manifest, $skipped);
    }

    private static function step(ExportRequest $r, string $step): void
    {
        if ($r->onStep !== null) {
            ($r->onStep)($step);
        }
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
     * The walked files that go into the archive, and those skipped as executable (see the class comment).
     *
     * @return array{0: list<array{0: string, 1: string, 2: int}>, 1: list<array{path: string, rule: string}>}
     */
    private function files(ExportRequest $r): array
    {
        $excluded = [$this->tmp->dir(), dirname($this->tmp->dir())];
        foreach ($r->excludeDirs as $dir) {
            $real = realpath($dir);
            if ($real !== false) {
                $excluded[] = $real;
            }
        }
        $policy = new EntryPolicy();
        $keep = [];
        $skipped = [];
        $folded = [];
        $parents = [];
        foreach (self::walk($r->filesDir, array_fill_keys($excluded, true)) as $file) {
            $relative = $file[0];
            $path = implode('/', array_map('rawurlencode', explode('/', $relative)));
            try {
                $policy->check('files/'.$relative);
            } catch (LifeboatException $e) {
                $rule = (string) ($e->context()['rule'] ?? 'unknown');
                if ($rule === 'executable') {
                    $skipped[] = ['path' => $path, 'rule' => $rule];
                    continue;
                }
                throw new LifeboatException('archive_invalid', ['rule' => $rule, 'path' => $path]);
            }
            // As EntryPolicy::checkZip: no two names equal once lower-cased, and no file also a parent dir.
            $key = strtolower($relative);
            $collides = isset($folded[$key]) || isset($parents[$key]);
            for ($at = strrpos($key, '/'); $at !== false; $at = strrpos($key, '/', $at - strlen($key) - 1)) {
                $parent = substr($key, 0, $at);
                $collides = $collides || isset($folded[$parent]);
                $parents[$parent] = true;
            }
            if ($collides) {
                throw new LifeboatException('archive_invalid', ['rule' => 'collision', 'path' => $path]);
            }
            $folded[$key] = true;
            $keep[] = $file;
        }

        return [$keep, $skipped];
    }

    /**
     * Free disk under tmp/ must be at least twice the estimate (table bytes plus the files tree): room for the
     * plaintext zip (and on SQLite the snapshot copy) plus the encrypted archive. When outPath's directory is on
     * another device, that device needs the estimate itself as well.
     *
     * @param list<array{0: string, 1: string, 2: int}> $files
     */
    private function preflight(array $files, string $outPath): void
    {
        $estimate = self::tableBytes($this->pdo) + array_sum(array_column($files, 2));
        $tmpDir = $this->tmp->dir();
        $free = ($this->freeBytes)($tmpDir);
        if ($free !== false && $free < 2 * $estimate) {
            throw new LifeboatException('disk_space', ['need' => 2 * $estimate, 'free' => (int) $free, 'where' => 'tmp']);
        }
        $outDir = dirname($outPath);
        $tmpStat = @stat($tmpDir);
        $outStat = @stat($outDir);
        if ($tmpStat === false || $outStat === false || $tmpStat['dev'] === $outStat['dev']) {
            return;
        }
        $free = ($this->freeBytes)(realpath($outDir) ?: $outDir);
        if ($free !== false && $free < $estimate) {
            throw new LifeboatException('disk_space', ['need' => $estimate, 'free' => (int) $free, 'where' => 'out']);
        }
    }

    /** The engine's own size of the data: SQLite's page count × page size, MySQL data_length, Postgres relation sizes. */
    public static function tableBytes(PDO $pdo): int
    {
        return match (Connection::driver($pdo)) {
            'sqlite' => (int) $pdo->query('PRAGMA page_count')->fetchColumn() * (int) $pdo->query('PRAGMA page_size')->fetchColumn(),
            'mysql' => (int) $pdo->query("SELECT COALESCE(SUM(data_length), 0) FROM information_schema.tables
                WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'")->fetchColumn(),
            'postgres' => (int) $pdo->query("SELECT COALESCE(SUM(pg_total_relation_size(c.oid)), 0) FROM pg_class c
                JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p')")->fetchColumn(),
        };
    }

    /**
     * The regular files under $root as [relative path with '/', absolute path, size], sorted by relative path
     * (byte order). Symlinks, to files or directories, are skipped and never followed; so is anything that is
     * neither a file nor a directory, and every directory in $excluded (realpath => true) with its subtree.
     *
     * @param array<string, true> $excluded
     * @return list<array{0: string, 1: string, 2: int}>
     */
    private static function walk(string $root, array $excluded): array
    {
        $real = realpath($root);
        if ($real === false || !is_dir($real)) {
            throw new InvalidArgumentException('The files directory is not a directory');
        }
        $files = [];
        self::walkDir($real, '', $files, $excluded);
        usort($files, fn (array $a, array $b) => strcmp($a[0], $b[0]));

        return $files;
    }

    /** $dir is a real path (no link is ever entered), so it compares with the excluded realpaths as is. */
    private static function walkDir(string $dir, string $prefix, array &$files, array $excluded): void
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
                if (!isset($excluded[$path])) {
                    self::walkDir($path, $relative, $files, $excluded);
                }
            } elseif (is_file($path)) {
                $size = filesize($path);
                $files[] = [$relative, $path, $size === false ? 0 : $size];
            }
        }
    }
}
