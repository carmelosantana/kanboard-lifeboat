<?php
namespace Kanboard\Plugin\Lifeboat\Model;

use Kanboard\Plugin\Lifeboat\Core\Fs\PrivateFile;

/**
 * Container key `lifeboatPaths`: the layout under DATA_DIR/lifeboat/ (the glue passes that root). Each directory
 * is created 0700 on first use; root() and leaseFile() create nothing, the other file paths only their parent. No path here is ever
 * built from request input.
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

    /** The directory holding the instance key file (`key`): the root itself. */
    public function keyDir(): string
    {
        PrivateFile::directory($this->root);

        return $this->root;
    }

    /** Creates nothing: the gate asks for it on every request, and the lease creates the root when it writes. */
    public function leaseFile(): string
    {
        return $this->root.'/lease.lock';
    }

    /** The flock that serialises Lifeboat runs using tmp/ (ruling R21). */
    public function runLock(): string
    {
        PrivateFile::directory($this->root);

        return $this->root.'/run.lock';
    }

    private function dir(string $name): string
    {
        PrivateFile::directory($this->root);
        $dir = $this->root.'/'.$name;
        PrivateFile::directory($dir);

        return $dir;
    }
}
