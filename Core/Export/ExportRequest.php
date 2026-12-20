<?php
namespace Kanboard\Plugin\Lifeboat\Core\Export;

use Kanboard\Plugin\Lifeboat\Core\Crypto\Key;

/**
 * What to back up and where the .lbx goes. The glue fills it in: Core never reads Kanboard's version, plugin
 * list or directories itself.
 */
final readonly class ExportRequest
{
    /**
     * @param list<array{name: string, version: string, has_tables: bool}> $plugins the manifest's `plugins`
     * @param ?string $filesDir Kanboard's files directory; null exports the database only
     * @param string $outPath where the encrypted archive is written (ArchiveCipher publishes it by rename)
     * @param list<string> $excludeDirs absolute directories never walked, whole subtree, compared by realpath
     *     (the glue passes Lifeboat's own data directory, so the key and the archives never enter an archive)
     * @param ?\Closure(string): void $onStep called as each phase starts: database, files (only with a
     *     files directory), encrypt
     */
    public function __construct(
        public string $kanboardVersion,
        public array $plugins,
        public ?string $filesDir,
        public string $outPath,
        public Key $key,
        public array $excludeDirs = [],
        public ?\Closure $onStep = null,
    ) {
    }
}
