<?php
require_once __DIR__.'/support/LifeboatControllerCase.php';

use Kanboard\Plugin\Lifeboat\Model\ExposureCheck;

/**
 * ExposureCheck (spec: Security rules → Archive storage; ruling R31): an anonymous request for the newest archive
 * under <application_url>/data/lifeboat/archives/, answered as served (200), not served (any other HTTP answer)
 * or could not check (no HTTP answer: connect, DNS or TLS failure). The result is cached for an hour per newest
 * archive; a new backup or "Check now" checks again.
 *
 * The stub HTTP server (ruling R30) is a pcntl_fork child running a stream_socket_server accept loop on
 * 127.0.0.1 that writes canned responses: 200 with the file for the archive path when the file exists, a 302 to
 * the archive for any other path when the redirect marker exists, 200 with a login page for any path when the
 * catch-all marker exists (a front controller that rewrites every URL), else 404. No exec of any kind.
 */
class ExposureCheckTest extends LifeboatControllerCase
{
    private const NAME = 'lifeboat-20261124T120000Z-0123456789abcdef.zip.lbx';
    private const ARCHIVE_PATH = '/data/lifeboat/archives/'.self::NAME;

    private ?int $pid = null;
    private string $docroot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->docroot = $this->base.'/web';
        mkdir($this->docroot.'/data/lifeboat/archives', 0755, true);
    }

    protected function tearDown(): void
    {
        if ($this->pid !== null) {
            // SIGKILL: the child must never run PHPUnit's or Kanboard's shutdown code.
            posix_kill($this->pid, SIGKILL);
            pcntl_waitpid($this->pid, $status);
            $this->pid = null;
        }
        parent::tearDown();
    }

    private function server(): string
    {
        foreach (['pcntl_fork', 'pcntl_waitpid', 'posix_kill'] as $fn) {
            if (!function_exists($fn)) {
                $this->markTestSkipped("ExposureCheckTest needs ext-pcntl and ext-posix for its stub HTTP server ($fn is missing); the exposure check itself is NOT tested on this PHP.");
            }
        }
        $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertNotFalse($sock, "listen: $errstr");
        $port = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);

        $pid = pcntl_fork();
        if ($pid === 0) {
            try {
                $this->serve($sock);
            } finally {
                posix_kill(getmypid(), SIGKILL);
            }
        }
        fclose($sock);
        $this->assertGreaterThan(0, $pid, 'fork');
        $this->pid = $pid;

        return 'http://127.0.0.1:'.$port;
    }

    /** The child: answer requests until killed. */
    private function serve($sock): void
    {
        while (true) {
            $conn = @stream_socket_accept($sock, 30);
            if ($conn === false) {
                continue;
            }
            $line = (string) fgets($conn);
            while (($header = fgets($conn)) !== false && rtrim($header) !== '') {
            }
            $path = explode(' ', $line)[1] ?? '';
            $file = $this->docroot.self::ARCHIVE_PATH;
            if (is_file($this->docroot.'/catchall')) {
                $body = '<html>Login</html>';
                $response = "HTTP/1.1 200 OK\r\nContent-Type: text/html\r\nContent-Length: ".strlen($body)."\r\nConnection: close\r\n\r\n".$body;
            } elseif (is_file($this->docroot.'/redirect') && !str_starts_with($path, '/data/')) {
                $response = "HTTP/1.1 302 Found\r\nLocation: ".self::ARCHIVE_PATH."\r\nContent-Length: 0\r\nConnection: close\r\n\r\n";
            } elseif ($path === self::ARCHIVE_PATH && is_file($file)) {
                $body = (string) file_get_contents($file);
                $response = "HTTP/1.1 200 OK\r\nContent-Type: application/octet-stream\r\nContent-Length: ".strlen($body)."\r\nConnection: close\r\n\r\n".$body;
            } else {
                $response = "HTTP/1.1 404 Not Found\r\nContent-Length: 9\r\nConnection: close\r\n\r\nnot found";
            }
            @fwrite($conn, $response);
            fclose($conn);
        }
    }

    private function register(string $name = self::NAME, int $createdAt = 0): void
    {
        $this->container['db']->table('lifeboat_archives')->insert([
            'archive_id' => bin2hex(random_bytes(16)), 'filename' => $name, 'size' => 1, 'sha256' => str_repeat('b', 64),
            'created_at' => $createdAt ?: time(), 'kind' => 'manual', 'key_kind' => 'instance', 'includes_files' => 0,
            'kanboard_version' => 'test', 'engine' => 'sqlite', 'created_by' => null,
        ]);
    }

    private function check(): ExposureCheck
    {
        return new ExposureCheck($this->container);
    }

    public function testWarnsOn200(): void
    {
        file_put_contents($this->docroot.self::ARCHIVE_PATH, 'LBX1 served');
        $url = $this->server();

        $this->assertSame(ExposureCheck::SERVED, $this->check()->probe($url, self::NAME));
        $this->assertSame(ExposureCheck::SERVED, $this->check()->probe($url.'/', self::NAME), 'a trailing slash on application_url');
    }

    public function testQuietWhenNotServed(): void
    {
        $url = $this->server();

        $this->assertSame(ExposureCheck::NOT_SERVED, $this->check()->probe($url, self::NAME), '404');

        // A redirect is not followed, even to the archive itself, which is servable now.
        file_put_contents($this->docroot.self::ARCHIVE_PATH, 'LBX1 served');
        touch($this->docroot.'/redirect');
        $this->assertSame(ExposureCheck::NOT_SERVED, $this->check()->probe($url.'/sub', self::NAME), '302 to the archive');
    }

    /** M5: a catch-all rewrite answers 200 with a login page for every URL: not the archive, so not served. */
    public function testA200WithoutTheArchiveMagicIsNotServed(): void
    {
        touch($this->docroot.'/catchall');
        $url = $this->server();

        $this->assertSame(ExposureCheck::NOT_SERVED, $this->check()->probe($url, self::NAME));
    }

    public function testNoAnswerIsCouldNotCheck(): void
    {
        // A port nobody listens on: the connection is refused, so there is no HTTP answer at all.
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $this->assertSame(ExposureCheck::UNKNOWN, $this->check()->probe('http://127.0.0.1:'.$port, self::NAME));
        $this->assertSame(ExposureCheck::UNKNOWN, $this->check()->probe('http://lifeboat-no-such-host.invalid', self::NAME), 'DNS');
    }

    public function testNothingToCheck(): void
    {
        $check = $this->check();
        // No archive, no URL, or a URL that is not http(s): nothing is requested.
        $this->container['configModel']->save(['application_url' => 'http://127.0.0.1:9/']);
        $this->assertSame(ExposureCheck::NONE, $check->status()['state']);
        $this->register();
        foreach (['', 'file:///etc', 'ftp://127.0.0.1/'] as $url) {
            $this->container['configModel']->save(['application_url' => $url]);
            $this->container['memoryCache']->flush();
            $this->assertSame(ExposureCheck::NONE, $check->status()['state'], $url);
        }
        $this->assertSame(ExposureCheck::UNKNOWN, $check->probe('file:///etc', self::NAME), 'probe refuses other schemes itself');
    }

    /** Ruling R31: cached for an hour per newest archive; a new archive or force checks again. */
    public function testResultIsCachedPerNewestArchive(): void
    {
        $this->container['configModel']->save(['application_url' => 'http://kanboard.test/']);
        $this->register(self::NAME, time() - 10);
        $this->exposure->state = ExposureCheck::SERVED;
        $this->assertSame(ExposureCheck::SERVED, $this->exposure->status()['state']);
        $this->exposure->state = ExposureCheck::NOT_SERVED;
        $this->assertSame(ExposureCheck::SERVED, $this->exposure->status()['state'], 'cached');
        $this->assertCount(1, $this->exposure->probes);

        $this->assertSame(ExposureCheck::NOT_SERVED, $this->exposure->status(true)['state'], 'forced');
        $this->assertCount(2, $this->exposure->probes);

        $newer = 'lifeboat-20261124T130000Z-fedcba9876543210.zip.lbx';
        $this->register($newer);
        $this->exposure->state = ExposureCheck::UNKNOWN;
        $this->assertSame(ExposureCheck::UNKNOWN, $this->exposure->status()['state'], 'a new archive is checked again');
        $this->assertSame(['http://kanboard.test', $newer], end($this->exposure->probes));

        // An hour later the cached answer is stale.
        $row = json_decode($this->container['lifeboatSettings']->get('exposure', '{}'), true);
        $row['checked_at'] -= ExposureCheck::TTL + 1;
        $this->container['lifeboatSettings']->set('exposure', json_encode($row));
        $this->exposure->status();
        $this->assertCount(4, $this->exposure->probes);
    }

    public function testBackupsTabShowsTheThreeStates(): void
    {
        $this->container['configModel']->save(['application_url' => 'http://kanboard.test/']);
        $this->backup();

        $this->exposure->state = ExposureCheck::SERVED;
        [$status, , $out] = $this->ui('backups');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('lifeboat-exposed', $out);
        $this->assertStringContainsString('action=exposure', $out, 'a Check now form');

        // Cached: still served until Check now.
        $this->exposure->state = ExposureCheck::UNKNOWN;
        [, , $out] = $this->ui('backups');
        $this->assertStringContainsString('lifeboat-exposed', $out);

        [, $response] = $this->ui('exposure', [], ['csrf_token' => $this->csrf()]);
        $this->assertStringContainsString('action=backups', $response->headers()['Location']);
        [, , $out] = $this->ui('backups');
        $this->assertStringNotContainsString('lifeboat-exposed', $out);
        $this->assertStringContainsString('lifeboat-exposure-unknown', $out);

        $this->exposure->state = ExposureCheck::NOT_SERVED;
        $this->ui('exposure', [], ['csrf_token' => $this->csrf()]);
        [, , $out] = $this->ui('backups');
        $this->assertStringNotContainsString('lifeboat-exposed', $out);
        $this->assertStringNotContainsString('lifeboat-exposure-unknown', $out);
    }

    public function testANewBackupIsCheckedAgain(): void
    {
        $this->container['configModel']->save(['application_url' => 'http://kanboard.test/']);
        $this->backup();
        $this->ui('backups');
        $this->assertCount(1, $this->exposure->probes);
        $this->ui('create', [], ['csrf_token' => $this->csrf(), 'include_files' => '0']);
        // The backup itself asks again first, about the archive that was newest then (codex gate 2026-12-09).
        $this->assertCount(2, $this->exposure->probes);
        $this->assertSame($this->archiveRows()[0]['filename'], $this->exposure->probes[1][1]);
        $this->ui('backups');
        $this->assertCount(3, $this->exposure->probes);
        $this->assertSame($this->archiveRows()[1]['filename'], end($this->exposure->probes)[1]);
    }

    /** Ruling R4: the restore pre-flight's files_in_webroot warning uses the (cached) exposure check. */
    public function testRestorePreflightUsesTheCheck(): void
    {
        $this->container['configModel']->save(['application_url' => 'http://kanboard.test/']);
        $this->container['lifeboatEnv']->root = $this->base;
        $this->container['lifeboatEnv']->files = $this->base.'/files';
        mkdir($this->base.'/files', 0755);
        $id = $this->backup();

        $this->exposure->state = ExposureCheck::SERVED;
        $checks = array_column($this->container['lifeboatRestore']->preflight($id, null)->checks, null, 'id');
        $this->assertFalse($checks['files_in_webroot']['ok']);
        $this->assertCount(1, $this->exposure->probes);

        $this->exposure->status(true);
        $this->exposure->state = ExposureCheck::NOT_SERVED;
        $this->exposure->status(true);
        $checks = array_column($this->container['lifeboatRestore']->preflight($id, null)->checks, null, 'id');
        $this->assertTrue($checks['files_in_webroot']['ok']);
        $this->assertCount(3, $this->exposure->probes, 'the pre-flight reused the recent result');

        // Could not check: a distinct warning, not a pass (carry from Task 13).
        $this->exposure->state = ExposureCheck::UNKNOWN;
        $this->exposure->status(true);
        $checks = array_column($this->container['lifeboatRestore']->preflight($id, null)->checks, null, 'id');
        $this->assertArrayNotHasKey('files_in_webroot', $checks);
        $this->assertFalse($checks['files_in_webroot_unknown']['ok']);
        $this->assertSame('warning', $checks['files_in_webroot_unknown']['detail']['level']);
    }

    /** Without ext-curl the Backups tab says so, instead of blaming the application URL (carry from Task 13). */
    public function testBackupsTabNamesAMissingCurl(): void
    {
        $this->container['configModel']->save(['application_url' => 'http://kanboard.test/']);
        $this->backup();
        $this->exposure->curl = false;
        [, , $out] = $this->ui('backups');
        $this->assertStringContainsString('lifeboat-exposure-unknown', $out);
        $this->assertStringContainsString('curl', $out);
        $this->assertStringNotContainsString('application URL did not answer', $out);
        $this->assertSame([], $this->exposure->probes, 'nothing is requested without curl');

        $this->exposure->curl = true;
        $this->exposure->state = ExposureCheck::UNKNOWN;
        [, , $out] = $this->ui('exposure', [], ['csrf_token' => $this->csrf()]);
        [, , $out] = $this->ui('backups');
        $this->assertStringContainsString('application URL did not answer', $out);
    }

    // Kills: a cached read that probes or stores when the answer is stale or missing.
    public function testCachedNeverAsksAndNeverStores(): void
    {
        $this->container['configModel']->save(['application_url' => 'https://kb.example.test/']);
        $this->container['memoryCache']->flush();
        $this->assertSame(['state' => ExposureCheck::NONE, 'checked_at' => null], $this->exposure->cached());
        $this->backup();
        $this->container['db']->table('lifeboat_settings')->remove();
        $this->exposure->probes = [];
        $this->assertSame(['state' => ExposureCheck::UNKNOWN, 'checked_at' => null], $this->exposure->cached());
        $this->assertSame(0, $this->container['db']->table('lifeboat_settings')->count());
        $this->exposure->state = ExposureCheck::SERVED;
        $this->exposure->status(true);
        $stored = json_decode($this->container['lifeboatSettings']->get('exposure', ''), true);
        $stored['checked_at'] = 1795000000; // long stale
        $this->container['lifeboatSettings']->set('exposure', json_encode($stored));
        $this->exposure->probes = [];
        $this->assertSame(['state' => ExposureCheck::SERVED, 'checked_at' => 1795000000], $this->exposure->cached());
        $this->assertSame([], $this->exposure->probes);
    }
}
