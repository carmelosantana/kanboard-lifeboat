<?php
namespace Kanboard\Plugin\Lifeboat\Core\Archive;

use Kanboard\Plugin\Lifeboat\Core\LifeboatException;

/**
 * manifest.json, the archive's last entry. fromArray() is strict: an unknown or missing key at any level, or a
 * value of the wrong type, is archive_invalid (context names the field, never a value). Table, column and
 * plugin names are identifiers ([A-Za-z0-9_]{1,64}; tables lowercase); versions are short printable ASCII.
 *
 * archive_id is the 16-byte id from the .lbx header as 32 lowercase hex (lifeboat_archives keeps it in a
 * CHAR(32) column). This class can't see the header: restore must check archive_id equals the decrypted
 * header's id (Task 11 enforces it).
 */
final readonly class Manifest
{
    public const FORMAT = 1;
    public const ENGINES = ['sqlite', 'mysql', 'postgres'];
    private const KEYS = ['format', 'archive_id', 'created_at', 'kanboard_version', 'source_engine', 'plugins', 'tables', 'files', 'includes_files'];
    private const PLUGIN_KEYS = ['name', 'version', 'has_tables'];
    private const TABLE_KEYS = ['name', 'rows', 'sha256', 'columns', 'float_precision'];
    private const FILE_KEYS = ['path', 'size', 'sha256'];
    private const IDENTIFIER = '/^[A-Za-z0-9_]{1,64}$/D';
    private const VERSION = '/^[\x21-\x7e]{1,32}$/D';

    /** @var array<string, int> table name => index in $tables */
    private array $tableIndex;
    /** @var array<string, int> file path => index in $files */
    private array $fileIndex;

    /**
     * @param list<array{name: string, version: string, has_tables: bool}> $plugins
     * @param list<array{name: string, rows: int, sha256: string, columns: list<string>, float_precision: array<string, string>}> $tables
     * @param list<array{path: string, size: int, sha256: string}> $files paths relative to files/
     */
    public function __construct(
        public string $archiveId,
        public int $createdAt,
        public string $kanboardVersion,
        public string $sourceEngine,
        public array $plugins,
        public array $tables,
        public array $files,
        public bool $includesFiles,
    ) {
        self::validate($this->toArray());
        $this->tableIndex = array_flip(array_column($tables, 'name'));
        $this->fileIndex = array_flip(array_column($files, 'path'));
    }

    public static function fromArray(array $a): self
    {
        self::validate($a);

        return new self($a['archive_id'], $a['created_at'], $a['kanboard_version'], $a['source_engine'], $a['plugins'], $a['tables'], $a['files'], $a['includes_files']);
    }

    public function toArray(): array
    {
        return [
            'format' => self::FORMAT,
            'archive_id' => $this->archiveId,
            'created_at' => $this->createdAt,
            'kanboard_version' => $this->kanboardVersion,
            'source_engine' => $this->sourceEngine,
            'plugins' => $this->plugins,
            'tables' => $this->tables,
            'files' => $this->files,
            'includes_files' => $this->includesFiles,
        ];
    }

    /** @return ?array{name: string, rows: int, sha256: string, columns: list<string>, float_precision: array<string, string>} */
    public function table(string $name): ?array
    {
        return isset($this->tableIndex[$name]) ? $this->tables[$this->tableIndex[$name]] : null;
    }

    /** @return ?array{path: string, size: int, sha256: string} */
    public function file(string $path): ?array
    {
        return isset($this->fileIndex[$path]) ? $this->files[$this->fileIndex[$path]] : null;
    }

    private static function validate(array $a): void
    {
        self::keys($a, self::KEYS, 'manifest');
        self::that($a['format'] === self::FORMAT, 'format');
        self::that(is_string($a['archive_id']) && preg_match('/^[0-9a-f]{32}$/D', $a['archive_id']) === 1, 'archive_id');
        self::that(is_int($a['created_at']) && $a['created_at'] >= 0, 'created_at');
        self::that(is_string($a['kanboard_version']) && preg_match(self::VERSION, $a['kanboard_version']) === 1, 'kanboard_version');
        self::that(in_array($a['source_engine'], self::ENGINES, true), 'source_engine');
        self::that(is_bool($a['includes_files']), 'includes_files');

        self::that(is_array($a['plugins']) && array_is_list($a['plugins']), 'plugins');
        $seen = [];
        foreach ($a['plugins'] as $p) {
            self::keys($p, self::PLUGIN_KEYS, 'plugins');
            self::that(is_string($p['name']) && preg_match(self::IDENTIFIER, $p['name']) === 1 && !isset($seen[$p['name']]), 'plugins.name');
            $seen[$p['name']] = true;
            self::that(is_string($p['version']) && preg_match(self::VERSION, $p['version']) === 1, 'plugins.version');
            self::that(is_bool($p['has_tables']), 'plugins.has_tables');
        }

        self::that(is_array($a['tables']) && array_is_list($a['tables']), 'tables');
        $seen = [];
        foreach ($a['tables'] as $t) {
            self::keys($t, self::TABLE_KEYS, 'tables');
            self::that(is_string($t['name']) && preg_match('/^[a-z0-9_]{1,64}$/D', $t['name']) === 1 && !isset($seen[$t['name']]), 'tables.name');
            $seen[$t['name']] = true;
            self::that(is_int($t['rows']) && $t['rows'] >= 0, 'tables.rows');
            self::that(self::isSha256($t['sha256']), 'tables.sha256');
            $columns = $t['columns'];
            self::that(is_array($columns) && $columns !== [] && array_is_list($columns)
                && count(array_filter($columns, fn ($c) => is_string($c) && preg_match(self::IDENTIFIER, $c) === 1)) === count($columns)
                && count(array_unique($columns)) === count($columns), 'tables.columns');
            self::that(is_array($t['float_precision']), 'tables.float_precision');
            foreach ($t['float_precision'] as $column => $precision) {
                self::that(in_array($column, $columns, true) && in_array($precision, ['single', 'double'], true), 'tables.float_precision');
            }
        }

        self::that(is_array($a['files']) && array_is_list($a['files']), 'files');
        self::that($a['includes_files'] || $a['files'] === [], 'files');
        $seen = [];
        foreach ($a['files'] as $f) {
            self::keys($f, self::FILE_KEYS, 'files');
            self::that(is_string($f['path']) && $f['path'] !== '' && !isset($seen[$f['path']]), 'files.path');
            $seen[$f['path']] = true;
            self::that(is_int($f['size']) && $f['size'] >= 0, 'files.size');
            self::that(self::isSha256($f['sha256']), 'files.sha256');
        }
    }

    private static function keys(mixed $a, array $expected, string $field): void
    {
        self::that(is_array($a), $field);
        $have = array_map('strval', array_keys($a));
        sort($have, SORT_STRING);
        sort($expected, SORT_STRING);
        self::that($have === $expected, $field);
    }

    private static function isSha256(mixed $v): bool
    {
        return is_string($v) && preg_match('/^[0-9a-f]{64}$/D', $v) === 1;
    }

    private static function that(bool $ok, string $field): void
    {
        if (!$ok) {
            throw new LifeboatException('archive_invalid', ['rule' => 'manifest', 'field' => $field]);
        }
    }
}
