<?php
namespace Kanboard\Plugin\Lifeboat\Test\Engine;

use Kanboard\Plugin\Lifeboat\Core\Archive\ArchiveReader;
use Kanboard\Plugin\Lifeboat\Core\Archive\EntryPolicy;
use Kanboard\Plugin\Lifeboat\Core\Archive\TempFiles;
use Kanboard\Plugin\Lifeboat\Core\Crypto\ArchiveCipher;
use Kanboard\Plugin\Lifeboat\Core\Crypto\Key;
use Kanboard\Plugin\Lifeboat\Core\Data\Normaliser;
use Kanboard\Plugin\Lifeboat\Core\Data\RowReader;
use Kanboard\Plugin\Lifeboat\Core\Db\Introspector;
use Kanboard\Plugin\Lifeboat\Core\Export\Exporter;
use Kanboard\Plugin\Lifeboat\Core\Export\ExportRequest;
use PDO;

/** Restore tests' shared steps: export a database to an archive and open it, and dump a database to compare. */
final class RestoreFixture
{
    /** Exports $source (database only) into $dir and opens the decrypted archive. $dir must hold a tmp/ dir. */
    public static function archive(PDO $source, string $dir): ArchiveReader
    {
        $raw = random_bytes(32);
        $result = (new Exporter($source, new TempFiles($dir.'/tmp')))->export(new ExportRequest(
            kanboardVersion: '1.2.47',
            plugins: [],
            filesDir: null,
            outPath: $dir.'/a.lbx',
            key: Key::instance($raw),
        ));
        ArchiveCipher::decrypt($result->path, $dir.'/plain.zip', fn () => Key::instance($raw));

        return ArchiveReader::open($dir.'/plain.zip', new EntryPolicy());
    }

    /**
     * Every table's rows as normalised JSON lines in canonical order.
     *
     * @return array<string, list<string>>
     */
    public static function dump(PDO $pdo): array
    {
        $introspector = new Introspector($pdo);
        $dump = [];
        foreach ($introspector->tables() as $table) {
            $info = $introspector->table($table);
            foreach ((new RowReader($pdo, $info))->rows() as $row) {
                $dump[$table][] = Normaliser::line(Normaliser::row($row, $info));
            }
            $dump[$table] ??= [];
        }

        return $dump;
    }

    /** Removes $path and everything under it. */
    public static function rmTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (array_diff(scandir($path), ['.', '..']) as $e) {
            self::rmTree($path.'/'.$e);
        }
        rmdir($path);
    }
}
