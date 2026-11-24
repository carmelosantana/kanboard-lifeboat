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
     */
    public function __construct(
        public string $kanboardVersion,
        public array $plugins,
        public ?string $filesDir,
        public string $outPath,
        public Key $key,
    ) {
    }
}
