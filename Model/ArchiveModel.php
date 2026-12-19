<?php
namespace Kanboard\Plugin\Lifeboat\Model;

use Kanboard\Core\Base;
use Kanboard\Plugin\Lifeboat\Core\Export\ExportResult;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;

/**
 * Container key `lifeboatArchives`: the lifeboat_archives list. An archive is addressed by its row id only; its
 * file is the row's `filename` (checked against NAME_REGEX) directly under archives/, never a path from request
 * input.
 *
 * Retention keeps the newest N of the manual and scheduled archives together, and the newest SAFETY_KEEP safety
 * archives and the newest AGENT_KEEP agent archives each on their own, so a run an agent starts never retires a
 * backup a person made. Imported archives are never removed by retention.
 */
class ArchiveModel extends Base
{
    public const TABLE = 'lifeboat_archives';
    public const NAME_REGEX = '/^lifeboat-\d{8}T\d{6}Z-[0-9a-f]{16}\.zip\.lbx$/D';
    public const KINDS = ['manual', 'safety', 'scheduled', 'import', 'agent'];
    public const KEY_KINDS = ['instance', 'passphrase'];
    public const SAFETY_KEEP = 3;
    public const AGENT_KEEP = 3;

    /** Records an archive already in place under archives/ and answers its row id. */
    public function register(ExportResult $r, string $kind, string $keyKind, ?int $userId): int
    {
        if (!in_array($kind, self::KINDS, true) || !in_array($keyKind, self::KEY_KINDS, true)) {
            throw new \InvalidArgumentException('Unknown archive kind');
        }
        $name = basename($r->path);
        $dir = realpath(dirname($r->path));
        if (!preg_match(self::NAME_REGEX, $name) || $dir === false || $dir !== realpath($this->paths()->archives())) {
            throw new \InvalidArgumentException('Not an archive under archives/');
        }
        $this->db->table(self::TABLE)->insert([
            'archive_id' => $r->archiveId,
            'filename' => $name,
            'size' => $r->size,
            'sha256' => $r->sha256,
            'created_at' => $r->manifest->createdAt,
            'kind' => $kind,
            'key_kind' => $keyKind,
            'includes_files' => $r->manifest->includesFiles ? 1 : 0,
            'kanboard_version' => $r->manifest->kanboardVersion,
            'engine' => $r->manifest->sourceEngine,
            'created_by' => $userId,
        ]);

        return (int) $this->db->getLastId();
    }

    /** Every archive row, newest first. */
    public function all(): array
    {
        return $this->db->table(self::TABLE)->desc('created_at')->desc('id')->findAll();
    }

    /** At most $limit archive rows after the first $offset, newest first. */
    public function page(int $limit, int $offset = 0): array
    {
        return $this->db->table(self::TABLE)->desc('created_at')->desc('id')->limit($limit)->offset($offset)->findAll();
    }

    /**
     * Totals over every archive; missing_files counts the rows whose file is not there. Writes nothing.
     *
     * @return array{count: int, bytes: int, kinds: array<string, int>, passphrase: int, with_attachments: int, missing_files: int}
     */
    public function summary(): array
    {
        $out = ['count' => 0, 'bytes' => 0, 'kinds' => [], 'passphrase' => 0, 'with_attachments' => 0, 'missing_files' => 0];
        foreach ($this->db->table(self::TABLE)->columns('filename', 'size', 'kind', 'key_kind', 'includes_files')->findAll() as $row) {
            $out['count']++;
            $out['bytes'] += (int) $row['size'];
            $out['kinds'][$row['kind']] = ($out['kinds'][$row['kind']] ?? 0) + 1;
            $out['passphrase'] += $row['key_kind'] === 'passphrase' ? 1 : 0;
            $out['with_attachments'] += (int) $row['includes_files'] === 1 ? 1 : 0;
            $out['missing_files'] += $this->present($row) ? 0 : 1;
        }

        return $out;
    }

    /** True when the row's file is there, by pathOf()'s rules; creates nothing. */
    public function present(array $row): bool
    {
        return self::fileIn($this->paths()->archivesPath(), (string) $row['filename']) !== null;
    }

    public function get(int $id): ?array
    {
        return $this->db->table(self::TABLE)->eq('id', $id)->findOne() ?: null;
    }

    /**
     * The canonical path of archive $id: the row's filename must match NAME_REGEX, the entry must not be a
     * symlink (lstat), and the resolved file must be a regular file directly inside realpath(archives/).
     * Anything else is archive_invalid {archive: id}.
     */
    public function pathOf(int $id): string
    {
        $row = $this->get($id);
        $path = self::fileIn($this->paths()->archives(), (string) ($row['filename'] ?? ''));
        if ($path === null) {
            throw new LifeboatException('archive_invalid', ['archive' => $id]);
        }

        return $path;
    }

    private static function fileIn(string $archives, string $filename): ?string
    {
        $dir = realpath($archives);
        if ($dir === false || !preg_match(self::NAME_REGEX, $filename)) {
            return null;
        }
        $path = $dir.'/'.$filename;
        clearstatcache(true, $path);
        $real = realpath($path);

        return is_link($path) || $real === false || $real !== $path || dirname($real) !== $dir || !is_file($real) ? null : $real;
    }

    /**
     * Deletes the archive's file (a symlink itself, never its target), then its row. A missing file is fine; a
     * file that is still there after the unlink (permissions) throws and keeps the row, so the list never hides
     * a full archive. A row whose filename is malformed names no file of ours and is dropped.
     */
    public function delete(int $id): void
    {
        $row = $this->get($id);
        if ($row === null) {
            return;
        }
        $dir = realpath($this->paths()->archives());
        if ($dir !== false && preg_match(self::NAME_REGEX, (string) $row['filename'])) {
            $path = $dir.'/'.$row['filename'];
            if (is_link($path) || is_file($path)) {
                @unlink($path);
                clearstatcache(true, $path);
                if (is_link($path) || file_exists($path)) {
                    throw new \RuntimeException('Cannot remove the archive file');
                }
            }
        }
        $this->db->table(self::TABLE)->eq('id', $id)->remove();
    }

    /**
     * Keeps the newest max(1, $keep) manual and scheduled archives (one pool), the newest SAFETY_KEEP safety
     * archives and the newest AGENT_KEEP agent archives; deletes the rest, file and row, and answers their ids. $except (the archive a run just created,
     * and during a restore the archive being restored) is never deleted and counts towards its pool's limit.
     *
     * Every candidate is tried: one that cannot be deleted is skipped, and after the pass RetentionIncomplete
     * carries the ids deleted and the ids left behind.
     *
     * @param int|list<int>|null $except
     * @return int[]
     * @throws RetentionIncomplete
     */
    public function applyRetention(int $keep, int|array|null $except = null): array
    {
        $except = array_values(array_unique(array_map('intval', (array) $except)));
        $deleted = [];
        $failed = [];
        $first = null;
        foreach ([[['manual', 'scheduled'], max(1, $keep)], [['safety'], self::SAFETY_KEEP], [['agent'], self::AGENT_KEEP]] as [$kinds, $limit]) {
            $ids = array_map('intval', $this->db->table(self::TABLE)
                ->in('kind', $kinds)->desc('created_at')->desc('id')->findAllByColumn('id'));
            $kept = array_intersect($ids, $except);
            if ($kept !== []) {
                $ids = array_values(array_diff($ids, $except));
                $limit -= count($kept);
            }
            foreach (array_slice($ids, max(0, $limit)) as $id) {
                try {
                    $this->delete($id);
                    $deleted[] = $id;
                } catch (\Throwable $e) {
                    $failed[] = $id;
                    $first ??= $e;
                }
            }
        }
        if ($failed !== []) {
            throw new RetentionIncomplete($deleted, $failed, $first);
        }

        return $deleted;
    }

    private function paths(): Paths
    {
        return $this->container['lifeboatPaths'];
    }
}
