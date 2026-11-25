<?php
namespace Kanboard\Plugin\Lifeboat\Core\Archive;

use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use ZipArchive;

/**
 * What an imported archive may contain, and how much of it: the spec's Archive section allow-list and caps.
 * A refusal is archive_invalid with context ['rule' => …, 'entry' => index when known]; the entry name itself
 * is never put in the context (it is untrusted bytes).
 *
 * Names are ASCII only. Kanboard's own attachment paths are "<prefix>/<id>/<sha1>" (plus "thumbnails/…"),
 * and ext-intl (Normalizer) is absent from the Kanboard image, so instead of NFC-folding names this refuses
 * every byte above 0x7F: on ASCII, NFC is the identity and the collision check reduces to strtolower.
 */
final class EntryPolicy
{
    /**
     * Extensions refused on any dot-separated segment of a files/ name after the first (so "x.php.jpg" too: a
     * handler mapped by extension can match any of them), plus whole names PHP or Apache read as config.
     */
    public const EXECUTABLE_EXTENSIONS = [
        'php', 'phtml', 'phar', 'phps', 'cgi', 'pl', 'sh', 'htaccess',
        'php3', 'php4', 'php5', 'php7', 'php8', 'pht', 'phpt', 'shtml',
        // Other server handlers, for an attachments directory served directly (attachment names carry no extension).
        'fcgi', 'py', 'jsp', 'jspx', 'asp', 'aspx', 'asa', 'ashx', 'cfm', 'shtm', 'stm',
    ];
    public const EXECUTABLE_NAMES = ['.htaccess', '.htpasswd', '.user.ini', 'web.config'];

    private const S_IFMT = 0170000;
    private const S_IFREG = 0100000;
    private const S_IFDIR = 0040000;

    /** @var \Closure(string): (int|float|false) free bytes on the filesystem holding a directory */
    public readonly \Closure $freeBytes;

    /**
     * @param ?\Closure(string): (int|float|false) $freeBytes defaults to disk_free_space(); tests inject a stub
     */
    public function __construct(
        public readonly int $maxEntries = 200000,
        public readonly int $maxPathBytes = 255,
        public readonly int $maxTotalBytes = 50 * 1024 ** 3,
        public readonly int $maxTableBytes = 10 * 1024 ** 3,
        public readonly int $maxLineBytes = 16 * 1024 ** 2,
        public readonly int $maxManifestBytes = 64 * 1024 ** 2,
        ?\Closure $freeBytes = null,
    ) {
        $this->freeBytes = $freeBytes ?? static fn (string $dir): float|false => @disk_free_space($dir);
    }

    /**
     * Allows only "manifest.json", "tables/<[a-z0-9_]{1,64}>.jsonl.gz", "files/<normalised path>" and the
     * directory entries "tables/", "files/" and "files/<normalised path>/".
     */
    public function check(string $name): void
    {
        $len = strlen($name);
        if ($len === 0 || $len > $this->maxPathBytes) {
            self::refuse('length');
        }
        if (preg_match('/[\x00-\x1f\x7f]/', $name)) {
            self::refuse('control');
        }
        if (preg_match('/[\x80-\xff]/', $name)) {
            self::refuse('non_ascii');
        }
        if (str_contains($name, '\\')) {
            self::refuse('backslash');
        }
        if ($name[0] === '/') {
            self::refuse('absolute');
        }
        $isDir = str_ends_with($name, '/');
        $segments = explode('/', $isDir ? substr($name, 0, -1) : $name);
        foreach ($segments as $segment) {
            // Also a trailing dot or space: Windows and some servers strip them ("x.php." becomes x.php).
            if ($segment === '' || str_ends_with($segment, '.') || str_ends_with($segment, ' ')) {
                self::refuse('segment');
            }
        }

        if ($name === 'manifest.json' || $name === 'tables/' || $name === 'files/'
            || preg_match('#^tables/[a-z0-9_]{1,64}\.jsonl\.gz$#D', $name)) {
            return;
        }
        if ($segments[0] !== 'files' || count($segments) < 2) {
            self::refuse('not_allowed');
        }
        if (!$isDir && self::executable(end($segments))) {
            self::refuse('executable');
        }
    }

    /**
     * Checks every entry of an open zip before anything is read from it: the count, each name, its type from
     * the external attributes, zip-level encryption and the compression method (store or deflate; a table
     * entry must be stored, as the writer writes it, so a tiny zip can't feed an unbounded gzip stream to
     * inflate), names that collide once lower-cased, and a file name that another entry uses as a directory.
     * Returns the names, list index = zip index.
     *
     * A unix symlink, device, fifo or socket is refused by its S_IFMT bits. A hardlink has no representation in
     * the zip central directory (Info-ZIP stores the linked file's content as a plain regular entry, and its
     * extra fields are not read here), so there is nothing to detect: such an entry is an ordinary file whose
     * bytes are written into a fresh inode by ArchiveReader::extractFile, which renames into place and so never
     * writes through an existing link at the destination.
     *
     * @return list<string>
     */
    public function checkZip(ZipArchive $zip): array
    {
        if ($zip->numFiles > $this->maxEntries) {
            self::refuse('count');
        }
        $names = [];
        $folded = [];
        $files = [];
        $parents = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i, ZipArchive::FL_ENC_RAW);
            $stat = $zip->statIndex($i, ZipArchive::FL_ENC_RAW);
            if ($name === false || $stat === false || !$zip->getExternalAttributesIndex($i, $opsys, $attr)) {
                self::refuse('unreadable', $i);
            }
            try {
                $this->check($name);
            } catch (LifeboatException $e) {
                self::refuse($e->context()['rule'], $i);
            }
            if ($stat['encryption_method'] !== ZipArchive::EM_NONE) {
                self::refuse('encrypted', $i);
            }
            $allowed = str_starts_with($name, 'tables/') && $name !== 'tables/' ? [ZipArchive::CM_STORE] : [ZipArchive::CM_STORE, ZipArchive::CM_DEFLATE];
            if (!in_array($stat['comp_method'], $allowed, true)) {
                self::refuse('compression', $i);
            }
            if ($opsys === ZipArchive::OPSYS_UNIX) {
                $type = ($attr >> 16) & self::S_IFMT;
                $isDir = str_ends_with($name, '/');
                if (!($type === 0 || ($type === self::S_IFREG && !$isDir) || ($type === self::S_IFDIR && $isDir))) {
                    self::refuse('type', $i);
                }
            }
            $key = strtolower(rtrim($name, '/'));
            if (isset($folded[$key])) {
                self::refuse('collision', $i);
            }
            $folded[$key] = true;
            if (!str_ends_with($name, '/')) {
                $files[$key] = $i;
            }
            // Every parent of this entry must be a directory, so none may also be a file entry.
            for ($at = strrpos($key, '/'); $at !== false; $at = strrpos($key, '/', $at - strlen($key) - 1)) {
                $parents[substr($key, 0, $at)] = true;
            }
            $names[] = $name;
        }
        foreach (array_intersect_key($files, $parents) as $i) {
            self::refuse('collision', $i);
        }

        return $names;
    }

    private static function executable(string $basename): bool
    {
        $lower = strtolower($basename);
        if (in_array($lower, self::EXECUTABLE_NAMES, true)) {
            return true;
        }
        $parts = explode('.', $lower);
        array_shift($parts);
        // ".htaccess" splits to ['', 'htaccess']: the shift drops the empty stem, leaving the extension.
        return array_intersect($parts, self::EXECUTABLE_EXTENSIONS) !== [];
    }

    private static function refuse(string $rule, ?int $index = null): never
    {
        throw new LifeboatException('archive_invalid', $index === null ? ['rule' => $rule] : ['rule' => $rule, 'entry' => $index]);
    }
}
