<?php
require_once __DIR__.'/support/LifeboatControllerCase.php';

use Kanboard\Plugin\Lifeboat\Model\ExposureCheck;

/**
 * ExposureCheck (spec: Security rules → Archive storage): an anonymous request for the newest archive under
 * <application_url>/data/lifeboat/archives/; a 200 means the web server serves Lifeboat's directory.
 *
 * The stub server is PHP's own (`php -S` on 127.0.0.1, a free port), started with pcntl_fork + pcntl_exec: the
 * plugin's forbidden-call scan covers Test/ too, so no shell or proc_open.
 */
class ExposureCheckTest extends LifeboatControllerCase
{
    private const NAME = 'lifeboat-20261124T120000Z-0123456789abcdef.zip.lbx';

    private ?int $pid = null;
    private string $docroot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->docroot = $this->base.'/web';
        mkdir($this->docroot.'/data/lifeboat/archives', 0755, true);
        // Redirects anything outside /data/ to the archive when the marker exists; otherwise the built-in server serves the file (or 404s).
        file_put_contents($this->docroot.'/router.php', '<?php if (is_file(__DIR__."/redirect") && !str_starts_with($_SERVER["REQUEST_URI"], "/data/")) { header("Location: /data/lifeboat/archives/'.self::NAME.'", true, 302); return true; } return false;');
    }

    protected function tearDown(): void
    {
        if ($this->pid !== null) {
            posix_kill($this->pid, SIGTERM);
            pcntl_waitpid($this->pid, $status);
            $this->pid = null;
        }
        parent::tearDown();
    }

    private function server(): string
    {
        if (!function_exists('pcntl_fork') || !function_exists('pcntl_exec') || !function_exists('posix_kill')) {
            $this->markTestSkipped('pcntl and posix are needed to start the stub server');
        }
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        $pid = pcntl_fork();
        if ($pid === 0) {
            // The child: become `php -S`, its stdout and stderr on /dev/null (closing them alone would let a client
            // socket take fd 2 and receive the server's log lines). open() takes the lowest free descriptors, so
            // the two fopen() calls land on 1 and 2. If exec fails, die without the parent's shutdown functions.
            fclose(STDOUT);
            fclose(STDERR);
            $null = [fopen('/dev/null', 'w'), fopen('/dev/null', 'w')];
            pcntl_exec(PHP_BINARY, ['-n', '-q', '-S', '127.0.0.1:'.$port, '-t', $this->docroot, $this->docroot.'/router.php']);
            posix_kill(getmypid(), SIGKILL);
        }
        $this->assertGreaterThan(0, $pid, 'fork');
        $this->pid = $pid;
        for ($i = 0; $i < 100; $i++) {
            $fh = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($fh !== false) {
                fclose($fh);

                return 'http://127.0.0.1:'.$port;
            }
            usleep(50000);
        }
        $this->fail('the stub server did not start');
    }

    private function register(string $name = self::NAME): void
    {
        $this->container['db']->table('lifeboat_archives')->insert([
            'archive_id' => str_repeat('a', 32), 'filename' => $name, 'size' => 1, 'sha256' => str_repeat('b', 64),
            'created_at' => time(), 'kind' => 'manual', 'key_kind' => 'instance', 'includes_files' => 0,
            'kanboard_version' => 'test', 'engine' => 'sqlite', 'created_by' => null,
        ]);
    }

    private function check(): ExposureCheck
    {
        return new ExposureCheck($this->container);
    }

    public function testWarnsOn200(): void
    {
        $this->register();
        file_put_contents($this->docroot.'/data/lifeboat/archives/'.self::NAME, 'LBX1 served');
        $url = $this->server();

        $this->assertTrue($this->check()->run($url));
        $this->assertTrue($this->check()->run($url.'/'), 'a trailing slash on application_url');
    }

    public function testQuietWhenNotServed(): void
    {
        $this->register();
        $url = $this->server();

        $this->assertFalse($this->check()->run($url), '404');

        // A redirect is not followed, even to the file itself.
        file_put_contents($this->docroot.'/data/lifeboat/archives/'.self::NAME, 'LBX1 served');
        touch($this->docroot.'/redirect');
        $this->assertFalse($this->check()->run($url.'/sub'), '302 to the archive');
    }

    public function testNothingToCheck(): void
    {
        // No archive, no URL, or a URL that is not http(s): no request, false.
        $this->assertFalse($this->check()->run('http://127.0.0.1:9'));
        $this->register();
        $this->assertFalse($this->check()->run(''));
        $this->assertFalse($this->check()->run('file:///etc'));
        $this->assertFalse($this->check()->run('ftp://127.0.0.1/'));
    }

    public function testBackupsTabWarnsInRed(): void
    {
        $this->container['configModel']->save(['application_url' => 'http://kanboard.test/']);
        $this->exposure->exposed = true;
        [$status, , $out] = $this->ui('backups');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('lifeboat-exposed', $out);
        $this->assertSame(['http://kanboard.test/'], $this->exposure->urls);

        $this->exposure->exposed = false;
        [, , $out] = $this->ui('backups');
        $this->assertStringNotContainsString('lifeboat-exposed', $out);
    }

    /** Ruling R4: the restore pre-flight's files_in_webroot warning runs the exposure check. */
    public function testRestorePreflightUsesTheCheck(): void
    {
        $this->container['configModel']->save(['application_url' => 'http://kanboard.test/']);
        $this->container['lifeboatEnv']->root = $this->base;
        $this->container['lifeboatEnv']->files = $this->base.'/files';
        mkdir($this->base.'/files', 0755);
        $id = $this->backup();

        $this->exposure->exposed = true;
        $checks = array_column($this->container['lifeboatRestore']->preflight($id, null)->checks, null, 'id');
        $this->assertFalse($checks['files_in_webroot']['ok']);
        $this->assertContains('http://kanboard.test/', $this->exposure->urls);

        $this->exposure->exposed = false;
        $checks = array_column($this->container['lifeboatRestore']->preflight($id, null)->checks, null, 'id');
        $this->assertTrue($checks['files_in_webroot']['ok']);
    }
}
