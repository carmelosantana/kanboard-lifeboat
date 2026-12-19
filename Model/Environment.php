<?php
namespace Kanboard\Plugin\Lifeboat\Model;

use Kanboard\Core\Base;
use Kanboard\Core\Plugin\SchemaHandler;
use PDO;

/**
 * Container key `lifeboatEnv`: the one place the glue reads Kanboard's constants and container for Core.
 * Everything else asks this class, so Core gets plain values.
 */
class Environment extends Base
{
    public function kanboardVersion(): string
    {
        return APP_VERSION;
    }

    public function driver(): string
    {
        return DB_DRIVER;
    }

    public function filesDir(): string
    {
        return FILES_DIR;
    }

    public function dataDir(): string
    {
        return DATA_DIR;
    }

    /** DB_FILENAME: the running Kanboard's SQLite file (a move's source identity on SQLite, ruling R42). */
    public function dbFilename(): string
    {
        return DB_FILENAME;
    }

    /** PLUGINS_DIR: where each installed plugin's directory (and its Schema/) lives. */
    public function pluginsDir(): string
    {
        return PLUGINS_DIR;
    }

    /** Kanboard's install directory (the web root's parent on a stock install). */
    public function rootDir(): string
    {
        return ROOT_DIR;
    }

    public function pdo(): PDO
    {
        return $this->db->getConnection();
    }

    /**
     * True when this SAPI can end the HTTP response while PHP carries on (PHP-FPM, LiteSpeed). Elsewhere
     * (mod_php with mod_deflate, zlib.output_compression, a buffering proxy) no flush is sure to reach the client
     * before a long run ends, so web restore (ruling R28) and runs an agent starts are refused.
     */
    public function canFinishEarly(): bool
    {
        return function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request');
    }

    /** Ends the HTTP response the client is waiting for; the PHP process carries on. A second call does nothing. */
    public function finishResponse(): void
    {
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        }
    }

    /**
     * LIFEBOAT_KEY from the environment; unset and the empty string both mean "no env key" (null), so the key
     * file is used. Any other value goes to KeyStore as is, which refuses a malformed one (key_missing).
     */
    public function envKey(): ?string
    {
        $value = getenv('LIFEBOAT_KEY');

        return $value === false || $value === '' ? null : $value;
    }

    /**
     * The loaded plugins for the manifest, sorted by name (byte order). has_tables is true when the plugin ships
     * a schema file for this engine (Kanboard's own SchemaHandler::hasSchema) or Kanboard has recorded a schema
     * version for it in plugin_schema_versions (where SchemaHandler stores the name lower-cased).
     *
     * @return list<array{name: string, version: string, has_tables: bool}>
     */
    public function plugins(): array
    {
        if (!isset($this->container['pluginLoader'])) {
            return [];
        }
        // SchemaHandler records plugin names lower-cased.
        $recorded = array_fill_keys(
            array_map(fn ($p) => strtolower((string) $p), $this->db->table(SchemaHandler::TABLE_SCHEMA)->findAllByColumn('plugin')),
            true,
        );
        $plugins = $this->container['pluginLoader']->getPlugins();
        $names = array_map('strval', array_keys($plugins));
        sort($names, SORT_STRING);
        $out = [];
        foreach ($names as $name) {
            $out[] = [
                'name' => $name,
                'version' => (string) $plugins[$name]->getPluginVersion(),
                'has_tables' => SchemaHandler::hasSchema($name) || isset($recorded[strtolower($name)]),
            ];
        }

        return $out;
    }
}
