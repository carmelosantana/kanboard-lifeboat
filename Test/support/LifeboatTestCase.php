<?php
// Shared setup for the model tests: Kanboard's test container (in-memory SQLite) with Lifeboat's schema, the
// plugin's container keys, a private DATA_DIR/lifeboat under the system temp dir and a collecting logger.

require_once 'tests/units/Base.php';
require_once __DIR__.'/../../Schema/'.ucfirst(DB_DRIVER).'.php';

use Kanboard\Core\Log\Logger;
use Kanboard\Plugin\Lifeboat\Model\Environment;
use Kanboard\Plugin\Lifeboat\Model\Paths;
use Kanboard\Plugin\Lifeboat\Plugin;

/** Collects system log lines so tests can assert what reached Kanboard's logger. */
class LifeboatLogCollector extends \Kanboard\Core\Log\Base
{
    public array $lines = [];

    public function log($level, $message, array $context = []): void
    {
        $this->lines[] = [$level, (string) $message];
    }
}

/** An Environment with a test files directory instead of FILES_DIR and a fixed plugin list. */
class LifeboatTestEnvironment extends Environment
{
    public ?string $files = null;

    public function filesDir(): string
    {
        return $this->files ?? parent::filesDir();
    }

    public function envKey(): ?string
    {
        return null;
    }
}

abstract class LifeboatTestCase extends \KanboardTests\units\Base
{
    protected string $base;
    protected string $root;
    protected LifeboatLogCollector $log;

    protected function setUp(): void
    {
        parent::setUp();
        \Kanboard\Plugin\Lifeboat\Schema\version_1($this->container['db']->getConnection());
        (new Plugin($this->container))->initialize();

        $this->base = sys_get_temp_dir().'/lifeboat-model-'.bin2hex(random_bytes(6));
        mkdir($this->base, 0700);
        $this->root = $this->base.'/lifeboat';
        unset($this->container['lifeboatPaths'], $this->container['lifeboatEnv']);
        $this->container['lifeboatPaths'] = new Paths($this->root);
        $this->container['lifeboatEnv'] = new LifeboatTestEnvironment($this->container);

        $this->log = new LifeboatLogCollector();
        $logger = new Logger();
        $logger->setLogger($this->log);
        unset($this->container['logger']);
        $this->container['logger'] = $logger;
    }

    protected function tearDown(): void
    {
        self::rmTree($this->base);
        parent::tearDown();
        $this->dispatcher = null;
    }

    protected static function rmTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (array_diff(scandir($path), ['.', '..']) as $e) {
            self::rmTree($path.'/'.$e);
        }
        rmdir($path);
    }

    /** @return list<string> the names directly under $dir */
    protected static function names(string $dir): array
    {
        return is_dir($dir) ? array_values(array_diff(scandir($dir), ['.', '..'])) : [];
    }

    protected function archiveRows(): array
    {
        return $this->container['db']->table('lifeboat_archives')->asc('id')->findAll();
    }

    protected function logRows(): array
    {
        return $this->container['db']->table('lifeboat_log')->asc('id')->findAll();
    }
}
