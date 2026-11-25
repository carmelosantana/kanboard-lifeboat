<?php
namespace Kanboard\Plugin\Lifeboat\Model;

use Kanboard\Plugin\Lifeboat\Core\Archive\ArchiveReader;
use Kanboard\Plugin\Lifeboat\Core\Fs\PrivateFile;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;

/**
 * Puts an archive's attachments into FILES_DIR (spec: Flows → Restore, step 6; Review Focus 5).
 *
 * - check(): read-only, before anything is written. Every destination must stay inside realpath(FILES_DIR): no
 *   directory on the way may be a symlink or a non-directory, and no destination may be a directory. Otherwise
 *   archive_invalid {rule: destination, path} (relative, rawurlencoded per segment; no path when FILES_DIR itself
 *   is not a directory). Names were already checked by the EntryPolicy when the archive opened
 *   (no `..`, absolute or executable names: `.php`, `.phtml`, `.phar`, `.htaccess`, … never get this far).
 * - stage(): extracts every file into the staging directory under tmp/ (ArchiveReader::extractFile checks each
 *   one's size and SHA-256 against the manifest as it streams). The restore stages before the database copy, so
 *   a bad file or a full disk stops it while the live data is untouched.
 * - swap(): after the copy committed, moves each staged file into FILES_DIR with rename(): a same-name file is
 *   replaced whole (a new inode; a hardlink or symlink at the destination is replaced itself, never written
 *   through). The file it replaces is first moved aside into "<staging>-old/", so rollback() can put it back.
 *   Missing directories are created 0755, as Kanboard's own FileStorage creates them; files keep the 0600 the
 *   extraction gave them (Kanboard reads attachments through PHP, as the same user). Files in FILES_DIR that the
 *   archive does not list are left alone.
 * - rollback(): undoes swap() in reverse: a replaced file is moved back, a new one removed. Directories swap()
 *   created stay (empty).
 *
 * When tmp/ and FILES_DIR are on different filesystems PHP's rename() copies, so a swap is no longer atomic per
 * file; it still never writes outside FILES_DIR.
 */
final class AttachmentSwap
{
    private const DIR_MODE = 0755;

    /** @var list<string> staged relative paths, in archive order */
    private array $staged = [];
    /** @var list<array{path: string, replaced: bool}> what swap() did, in order */
    private array $journal = [];

    public function __construct(private readonly ArchiveReader $reader, private readonly string $stageDir, private readonly string $filesDir)
    {
    }

    /** @param list<string> $paths relative attachment paths from the manifest */
    public function check(array $paths): void
    {
        $root = realpath($this->filesDir);
        if ($root === false) {
            if (is_link($this->filesDir) || file_exists($this->filesDir)) {
                self::refuse(null);
            }

            return; // created by stage(); nothing under it can lead out yet
        }
        if (!is_dir($root)) {
            self::refuse(null);
        }
        foreach ($paths as $path) {
            $segments = explode('/', $path);
            $file = array_pop($segments);
            $dir = $root;
            foreach ($segments as $segment) {
                $dir .= '/'.$segment;
                if (is_link($dir) || (file_exists($dir) && !is_dir($dir))) {
                    self::refuse($path);
                }
            }
            $target = $dir.'/'.$file;
            if (!is_link($target) && is_dir($target)) {
                self::refuse($path);
            }
        }
    }

    /** @param list<string> $paths */
    public function stage(array $paths): void
    {
        if ($paths === []) {
            return; // a database-only archive: FILES_DIR is left exactly as it is
        }
        $this->check($paths);
        if (!is_dir($this->filesDir) && !@mkdir($this->filesDir, self::DIR_MODE, true) && !is_dir($this->filesDir)) {
            throw new \RuntimeException('Cannot create the files directory');
        }
        PrivateFile::directory($this->stageDir);
        foreach ($paths as $path) {
            $this->reader->extractFile($path, $this->stageDir);
            $this->staged[] = $path;
        }
    }

    /** @return int files moved into FILES_DIR */
    public function swap(): int
    {
        if ($this->staged === []) {
            return 0;
        }
        $root = realpath($this->filesDir);
        if ($root === false) {
            throw new \RuntimeException('The files directory is gone');
        }
        $aside = $this->stageDir.'-old';
        foreach ($this->staged as $path) {
            // Checked again: FILES_DIR may have changed since check().
            $this->check([$path]);
            $segments = explode('/', $path);
            $file = array_pop($segments);
            $dir = $root;
            foreach ($segments as $segment) {
                $dir .= '/'.$segment;
                if (!is_dir($dir) && !@mkdir($dir, self::DIR_MODE) && !is_dir($dir)) {
                    throw new \RuntimeException('Cannot create an attachment directory');
                }
            }
            if (realpath($dir) !== $dir) {
                self::refuse($path);
            }
            $target = $dir.'/'.$file;
            $replaced = is_link($target) || file_exists($target);
            if ($replaced) {
                $old = $aside.'/'.$path;
                PrivateFile::directory($aside);
                $parent = $aside;
                foreach ($segments as $segment) {
                    $parent .= '/'.$segment;
                    PrivateFile::directory($parent);
                }
                if (!@rename($target, $old)) {
                    throw new \RuntimeException('Cannot move an existing attachment aside');
                }
            }
            if (!@rename($this->stageDir.'/'.$path, $target)) {
                if ($replaced && !@rename($aside.'/'.$path, $target)) {
                    $this->journal[] = ['path' => $path, 'replaced' => true]; // rollback() tries again
                }
                throw new \RuntimeException('Cannot move an attachment into place');
            }
            $this->journal[] = ['path' => $path, 'replaced' => $replaced];
        }

        return count($this->journal);
    }

    /** @return array{restored: int, removed: int, failed: int} */
    public function rollback(): array
    {
        $out = ['restored' => 0, 'removed' => 0, 'failed' => 0];
        $root = realpath($this->filesDir);
        foreach (array_reverse($this->journal) as $entry) {
            $target = $root.'/'.$entry['path'];
            if ($entry['replaced']) {
                $ok = $root !== false && @rename($this->stageDir.'-old/'.$entry['path'], $target);
                $out[$ok ? 'restored' : 'failed']++;
            } else {
                $ok = $root !== false && @unlink($target);
                $out[$ok ? 'removed' : 'failed']++;
            }
        }
        $this->journal = [];

        return $out;
    }

    /** @param ?string $path the attachment's relative path; null when FILES_DIR itself is the problem */
    private static function refuse(?string $path): never
    {
        $context = ['rule' => 'destination'];
        if ($path !== null) {
            // As the Exporter reports paths: relative, each segment rawurlencoded.
            $context['path'] = implode('/', array_map('rawurlencode', explode('/', $path)));
        }
        throw new LifeboatException('archive_invalid', $context);
    }
}
