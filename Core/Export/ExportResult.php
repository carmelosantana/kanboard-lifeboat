<?php
namespace Kanboard\Plugin\Lifeboat\Core\Export;

use Kanboard\Plugin\Lifeboat\Core\Archive\Manifest;

/** The archive an export wrote: `size` and `sha256` are of the encrypted file at `path`. */
final readonly class ExportResult
{
    /** @param string $archiveId 32 lowercase hex: the header's archive id and the manifest's archive_id */
    public function __construct(
        public string $archiveId,
        public string $path,
        public int $size,
        public string $sha256,
        public Manifest $manifest,
    ) {
    }
}
