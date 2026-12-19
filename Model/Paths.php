<?php
namespace Kanboard\Plugin\Lifeboat\Model;

use Kanboard\Plugin\Lifeboat\Core\Fs\PrivateFile;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;

/**
 * Container key `lifeboatPaths`: the layout under DATA_DIR/lifeboat/ (the glue passes that root). Each directory
 * is created 0700 on first use; root() and leaseFile() create nothing, the other file paths only their parent. No path here is ever
 * built from request input. A directory that cannot be created is archive_invalid {reason: io, where: lifeboat}
 * (ruling R36): worded as a setup problem with data/lifeboat/, never Kanboard's bare internal error.
 */
final class Paths
{
    public function __construct(private readonly string $root)
    {
    }

    public function root(): string
    {
        return $this->root;
    }

    public function archives(): string
    {
        return $this->dir('archives');
    }

    public function import(): string
    {
        return $this->dir('import');
    }

    public function tmp(): string
    {
        return $this->dir('tmp');
    }

    public function schemaCache(): string
    {
        return $this->dir('schema-cache');
    }

    public function progress(): string
    {
        return $this->dir('progress');
    }

    /** The archives/, progress/ and run.lock paths alone, for a reader: nothing is created and no mode is changed. */
    public function archivesPath(): string
    {
        return $this->root.'/archives';
    }

    public function progressPath(): string
    {
        return $this->root.'/progress';
    }

    public function runLockPath(): string
    {
        return $this->root.'/run.lock';
    }

    /** The directory holding the instance key file (`key`): the root itself. */
    public function keyDir(): string
    {
        self::directory($this->root, true);

        return $this->root;
    }

    /**
     * The in-flight lock (ruling R38), beside the Lifeboat directory in DATA_DIR so that every user who runs
     * Kanboard can lock it. Creates nothing: the gate asks for it on every request.
     */
    public function inFlight(): string
    {
        return dirname($this->root).'/lifeboat-inflight.lock';
    }

    /** Creates nothing: the gate asks for it on every request, and the lease creates the root when it writes. */
    public function leaseFile(): string
    {
        return $this->root.'/lease.lock';
    }

    /** The flock that serialises Lifeboat runs using tmp/ (ruling R21). */
    public function runLock(): string
    {
        self::directory($this->root, true);

        return $this->runLockPath();
    }

    /** The flock that makes Reauth's failure count and its pending row one step (codex gate 2026-12-09). */
    public function reauthLock(): string
    {
        self::directory($this->root, true);

        return $this->root.'/reauth.lock';
    }

    private function dir(string $name): string
    {
        self::directory($this->root, true);
        $dir = $this->root.'/'.$name;
        self::directory($dir);

        return $dir;
    }

    /** @throws LifeboatException archive_invalid {reason: io, where: lifeboat} */
    private static function directory(string $dir, bool $linkAllowed = false): void
    {
        try {
            PrivateFile::directory($dir, $linkAllowed);
        } catch (LifeboatException $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            throw new LifeboatException('archive_invalid', ['reason' => 'io', 'where' => 'lifeboat'], $e);
        }
    }
}
