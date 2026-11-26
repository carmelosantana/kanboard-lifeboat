<?php
require_once __DIR__.'/support/LifeboatTestCase.php';

use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Lifeboat\Console\BaseCommand;
use Kanboard\Plugin\Lifeboat\Console\UnlockCommand;
use Kanboard\Plugin\Lifeboat\Core\Fs\InFlight;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use Kanboard\Plugin\Lifeboat\Model\Lease;
use Kanboard\Plugin\Lifeboat\Plugin;
use Kanboard\Plugin\Lifeboat\Subscriber\MaintenanceGate;
use Kanboard\ServiceProvider\ApiProvider;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Contracts\EventDispatcher\Event;

/** Stands in for exit(): an \Error, so neither the JSON-RPC server nor the dispatcher swallows it. */
final class LeaseTestExit extends \Error
{
}

/** Kanboard's Response without header(): PHPUnit has already written output, so header() would warn. */
final class LeaseTestResponse extends Response
{
    public function send()
    {
        (new \ReflectionProperty(Response::class, 'responseSent'))->setValue($this, true);
        echo (string) (new \ReflectionProperty(Response::class, 'httpBody'))->getValue($this);
    }
}

/** A Lifeboat command that honours the lease (Task 14's commands extend the same base). */
final class LeaseTestStubCommand extends BaseCommand
{
    public bool $ran = false;

    protected function configure(): void
    {
        $this->setName('lifeboat:stub');
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $this->ran = true;

        return 0;
    }
}

/**
 * The maintenance lease (spec: Flows → Restore, steps 3 and 7): one file plus one row, a one-time unlock code
 * whose hash only is stored, the 503 gate on app.bootstrap for the web and JSON-RPC entry points, the exempt
 * status/cancel/unlock actions, and the CLI's exit 75.
 */
class LeaseTest extends LifeboatTestCase
{
    private const CROCKFORD = '/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{20}$/D';

    /** @var list<array{int, string}> */
    private array $exits = [];
    /** @var list<bool> one entry per session end: was a response already sent at that moment? */
    private array $sessionEnds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        parent::tearDown();
    }

    /** A logged-in admin's session, as Kanboard keeps it in $_SESSION. */
    private function admin(bool $pending2fa = false): void
    {
        $_SESSION = [];
        $this->container['userSession']->initialize(['id' => 1, 'username' => 'admin', 'role' => Role::APP_ADMIN, 'twofactor_activated' => $pending2fa]);
    }

    private function lease(): Lease
    {
        return $this->container['lifeboatLease'];
    }

    /** Swaps the container's gate for one with a web or CLI SAPI and a recording exit. */
    private function gate(string $sapi = 'fpm-fcgi', ?array $argv = null): MaintenanceGate
    {
        $gate = new MaintenanceGate($this->container, $sapi, $argv, function (int $status, string $stderr): never {
            $this->exits[] = [$status, $stderr];
            throw new LeaseTestExit();
        }, function (): void {
            // session_abort() discards the session; wiping $_SESSION proves nothing reads it afterwards.
            $this->sessionEnds[] = $this->container['response']->isResponseAlreadySent();
            $_SESSION = [];
        });
        unset($this->container['lifeboatGate']);
        $this->container['lifeboatGate'] = $gate;

        return $gate;
    }

    /** A fresh request and response, routed the way index.php does before the Runner. */
    private function request(array $get, array $post = [], array $server = []): void
    {
        unset($this->container['request'], $this->container['response']);
        $this->container['request'] = new Request($this->container, $server + [
            'REQUEST_METHOD' => $post === [] ? 'GET' : 'POST',
            'REQUEST_URI' => '/index.php',
            'PHP_SELF' => '/index.php',
            'SERVER_PROTOCOL' => 'HTTP/1.1',
        ], $get ?: ['_' => ''], $post);
        $this->container['response'] = new LeaseTestResponse($this->container);
        $this->container['router']->dispatch();
    }

    /** Dispatches app.bootstrap and answers the page the gate printed. */
    private function bootstrap(): string
    {
        ob_start();
        try {
            $this->dispatcher->dispatch(new Event(), 'app.bootstrap');
        } catch (LeaseTestExit) {
        } finally {
            $out = (string) ob_get_clean();
        }

        return $out;
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function sent(): array
    {
        $get = fn (string $p) => (new \ReflectionProperty(Response::class, $p))->getValue($this->container['response']);

        return ['status' => $get('httpStatusCode'), 'headers' => $get('httpHeaders'), 'body' => (string) $get('httpBody')];
    }

    private function actions(): array
    {
        return array_map(fn ($r) => $r['action'].' '.$r['outcome'], $this->logRows());
    }

    public function testAcquireWritesAPrivateFileAndTheRowWithTheHashOnly(): void
    {
        $code = $this->lease()->acquire('restore', 7);

        $this->assertMatchesRegularExpression(self::CROCKFORD, $code);
        $file = $this->root.'/lease.lock';
        $this->assertSame(0600, fileperms($file) & 0777);
        $json = json_decode((string) file_get_contents($file), true);
        $this->assertSame(['operation', 'holder_user_id', 'started_at', 'unlock_hash'], array_keys($json));
        $this->assertSame('restore', $json['operation']);
        $this->assertTrue(password_verify($code, $json['unlock_hash']));
        $this->assertStringNotContainsString($code, (string) file_get_contents($file));
        $row = $this->container['db']->table('lifeboat_lease')->findOne();
        $this->assertSame(1, (int) $row['id']);
        $this->assertSame(7, (int) $row['holder_user_id']);
        $this->assertTrue(password_verify($code, $row['unlock_hash']));
        $this->assertTrue($this->lease()->held());
        $this->assertSame(['operation' => 'restore', 'started_at' => $json['started_at']], $this->lease()->state());
    }

    public function testCodesAreFreshEachTime(): void
    {
        $a = $this->lease()->acquire('restore', null);
        $this->lease()->release();
        $b = $this->lease()->acquire('restore', null);
        $this->assertNotSame($a, $b);
        $this->assertFalse(password_verify($a, $this->container['db']->table('lifeboat_lease')->findOneColumn('unlock_hash')));
    }

    public function testSecondAcquireThrows(): void
    {
        $this->lease()->acquire('restore', 1);
        foreach (['both' => fn () => null, 'row only' => fn () => unlink($this->root.'/lease.lock')] as $case => $setup) {
            $setup();
            try {
                $this->lease()->acquire('migrate', 2);
                $this->fail("second acquire accepted ($case)");
            } catch (LifeboatException $e) {
                $this->assertSame('lease_held', $e->code());
            }
        }
        // File only: the database may be mid-restore, the file alone still holds the lease.
        $this->container['db']->table('lifeboat_lease')->remove();
        file_put_contents($this->root.'/lease.lock', '{}');
        $this->assertTrue($this->lease()->held());
        try {
            $this->lease()->acquire('migrate', 2);
            $this->fail('acquire over a lone lease file accepted');
        } catch (LifeboatException $e) {
            $this->assertSame('lease_held', $e->code());
        }
        $this->assertSame([], $this->container['db']->table('lifeboat_lease')->findAll(), 'the losing acquire wrote no row');
    }

    public function testAcquireRaceOnTheRowRemovesItsFile(): void
    {
        // Another process inserted the row between held() and the insert: the loser's file must not linger.
        $lease = new class ($this->container) extends Lease {
            public function held(): bool
            {
                return false;
            }
        };
        $this->container['db']->table('lifeboat_lease')->insert(['id' => 1, 'operation' => 'restore', 'holder_user_id' => null, 'started_at' => 1, 'unlock_hash' => 'x']);
        try {
            $lease->acquire('restore', null);
            $this->fail('acquire beside an existing row accepted');
        } catch (LifeboatException $e) {
            $this->assertSame('lease_held', $e->code());
        }
        $this->assertFileDoesNotExist($this->root.'/lease.lock');
    }

    public function testHeldFailsClosedWhenTheRowCannotBeRead(): void
    {
        $this->assertFalse($this->lease()->held());
        $this->container['db']->getConnection()->exec('DROP TABLE lifeboat_lease');
        $this->assertTrue($this->lease()->held());
    }

    public function testUnlockCodeAfterAbandonedRequest(): void
    {
        // The request that took the lease died (time limit): nothing in memory survives, the code still works.
        $lease = new Lease($this->container);
        $code = $lease->acquire('restore', 1);
        unset($lease);
        gc_collect_cycles();

        $fresh = new Lease($this->container);
        $this->assertTrue($fresh->held());
        $this->assertTrue($fresh->unlockWithCode(strtolower(substr($code, 0, 10)).' - '.substr($code, 10), 3));

        $this->assertFalse($fresh->held());
        $this->assertFileDoesNotExist($this->root.'/lease.lock');
        $this->assertSame([], $this->container['db']->table('lifeboat_lease')->findAll());
        $this->assertSame(['unlock attempt', 'unlock ok'], $this->actions());
        $this->assertSame(3, (int) $this->logRows()[1]['user_id']);
        $this->assertContains(['info', 'Lifeboat: unlock ok'], $this->log->lines);
        foreach ($this->logRows() as $row) {
            $this->assertStringNotContainsString($code, json_encode($row));
        }
        foreach ($this->log->lines as [, $line]) {
            $this->assertStringNotContainsString($code, $line);
        }
    }

    public function testUnlockFallsBackToTheRowHashWhenTheFileIsGone(): void
    {
        $code = $this->lease()->acquire('restore', 1);
        unlink($this->root.'/lease.lock');
        $this->assertTrue($this->lease()->unlockWithCode($code, null));
        $this->assertFalse($this->lease()->held());
    }

    public function testWrongCodeKeepsLease(): void
    {
        $code = $this->lease()->acquire('restore', 1);
        $wrong = $code === str_repeat('0', 20) ? str_repeat('1', 20) : str_repeat('0', 20);

        $this->assertFalse($this->lease()->unlockWithCode($wrong, 4));
        $this->assertFalse($this->lease()->unlockWithCode('', 4));
        $this->assertTrue($this->lease()->held());
        $this->assertSame(['unlock attempt', 'unlock fail', 'unlock attempt', 'unlock fail'], $this->actions());
        $this->assertContains(['info', 'Lifeboat: unlock fail'], $this->log->lines);
    }

    public function testUnlockIsThrottledPerLease(): void
    {
        $code = $this->lease()->acquire('restore', 1);
        for ($i = 0; $i < Lease::THROTTLE_MAX; $i++) {
            $this->assertFalse($this->lease()->unlockWithCode(str_repeat('Z', 20), null, '203.0.113.7'));
        }
        $this->assertFalse($this->lease()->unlockWithCode($code, null, '203.0.113.7'), 'the right code is refused while throttled');
        $this->assertTrue($this->lease()->held());
        $this->assertSame('unlock throttled', array_slice($this->actions(), -1)[0]);

        // Attempts older than the window no longer count.
        $this->container['db']->table('lifeboat_log')->eq('outcome', 'attempt')->update(['created_at' => time() - Lease::THROTTLE_WINDOW - 1]);
        $this->assertTrue($this->lease()->unlockWithCode($code, null, '203.0.113.7'));
    }

    public function testUnlockThrottleIsPerClient(): void
    {
        $code = $this->lease()->acquire('restore', 1);
        $wrong = str_repeat('Z', 20);
        for ($i = 0; $i < Lease::THROTTLE_MAX; $i++) {
            $this->assertFalse($this->lease()->unlockWithCode($wrong, null, '203.0.113.7'));
            $this->assertFalse($this->lease()->unlockWithCode($wrong, null, '2001:db8:1:2::1'));
        }
        $rows = count($this->logRows());
        foreach (['203.0.113.7', '::ffff:203.0.113.7', '2001:db8:1:2::ffff', '2001:db8:1:2:aaaa:bbbb:cccc:dddd'] as $sameClient) {
            $this->assertFalse($this->lease()->unlockWithCode($code, null, $sameClient), $sameClient);
        }
        $this->assertTrue($this->lease()->held());
        $this->assertSame($rows + 2, count($this->logRows()), 'throttled logged once per client per window, nothing else written');
        $this->assertSame(2, count(array_keys($this->actions(), 'unlock throttled')));

        // Another client (another /64 too) is not blocked by them.
        $this->assertFalse($this->lease()->unlockWithCode($wrong, null, '2001:db8:1:3::1'));
        $this->assertTrue($this->lease()->unlockWithCode($code, null, '198.51.100.9'));
        $this->assertFalse($this->lease()->held());

        $all = json_encode($this->logRows());
        foreach (['203.0.113', '2001:db8', '198.51.100', 'ffff'] as $raw) {
            $this->assertStringNotContainsString($raw, $all, 'no raw address in the log');
        }
        foreach ($this->logRows() as $row) {
            if ($row['outcome'] === 'attempt') {
                $this->assertMatchesRegularExpression('/^\{"client":"[0-9a-f]{16}"\}$/D', $row['detail']);
            }
        }
    }

    public function testGateThrottlesByRemoteAddrNotForwardedFor(): void
    {
        $code = $this->lease()->acquire('restore', 1);
        $this->gate();
        $post = fn (string $c, int $i) => $this->request(
            ['controller' => 'LifeboatStatusController', 'action' => 'unlock', 'plugin' => 'Lifeboat'],
            ['code' => $c],
            ['REMOTE_ADDR' => '203.0.113.7', 'HTTP_X_FORWARDED_FOR' => '192.0.2.'.$i, 'HTTP_X_REAL_IP' => '192.0.2.'.$i]
        );
        for ($i = 0; $i < Lease::THROTTLE_MAX; $i++) {
            $post(str_repeat('Z', 20), $i);
            $this->bootstrap();
        }
        $post($code, 99);
        $this->bootstrap();
        $this->assertTrue($this->lease()->held(), 'a forwarded-for header bought a fresh throttle bucket');
        $this->assertSame(503, $this->sent()['status']);
    }

    public function testUnlockFailsClosedWhenTheAttemptCannotBeLogged(): void
    {
        // Mid-restore the database may refuse writes; an attempt that cannot be counted is never verified.
        $code = $this->lease()->acquire('restore', 1);
        $this->container['db']->getConnection()->exec(
            "CREATE TRIGGER lb_no_log BEFORE INSERT ON lifeboat_log BEGIN SELECT RAISE(ABORT, 'read only'); END"
        );
        $this->assertFalse($this->lease()->unlockWithCode($code, null));
        $this->assertTrue($this->lease()->held());
    }

    public function testForceUnlockReleasesAndLogs(): void
    {
        $this->lease()->acquire('migrate', 1);
        $this->assertSame(['row' => true, 'file' => true], $this->lease()->forceUnlock(null));
        $this->assertFalse($this->lease()->held());
        $this->assertSame(['unlock ok'], $this->actions());
        $this->assertSame('{"via":"cli","row":true,"file":true}', $this->logRows()[0]['detail']);
    }

    public function testUnlockRefusedWhileARunHoldsTheRunLock(): void
    {
        // Ruling R25: a restore still running holds run.lock; unlocking under it would open a half-copied database.
        $code = $this->lease()->acquire('restore', 1);
        $run = fopen($this->container['lifeboatPaths']->runLock(), 'c');
        $this->assertTrue(flock($run, LOCK_EX | LOCK_NB));
        try {
            foreach ([fn () => $this->lease()->unlockWithCode($code, null, '203.0.113.9'), fn () => $this->lease()->forceUnlock(null)] as $unlock) {
                try {
                    $unlock();
                    $this->fail('unlock while a run holds run.lock');
                } catch (LifeboatException $e) {
                    $this->assertSame('lease_held', $e->code());
                    $this->assertSame(['operation' => 'restore', 'reason' => 'running'], $e->context());
                }
            }
            $this->assertTrue($this->lease()->held());
            $this->assertSame([], $this->actions(), 'no attempt is counted or logged');

            $app = new Application();
            $app->setAutoExit(false);
            $app->add(new UnlockCommand($this->container));
            $tester = new CommandTester($app->find('lifeboat:unlock'));
            $this->assertSame(75, $tester->execute([], ['capture_stderr_separately' => true]));
            $this->assertSame("error: lease_held\n", $tester->getErrorOutput());
            $this->assertTrue($this->lease()->held());

            // The web unlock form: the code is right, but a run is still copying.
            $this->gate();
            $this->request(['controller' => 'LifeboatStatusController', 'action' => 'unlock', 'plugin' => 'Lifeboat'], ['code' => $code], ['REMOTE_ADDR' => '203.0.113.9']);
            $page = $this->bootstrap();
            $this->assertSame(503, $this->sent()['status']);
            // Task 19 review M4: run.lock may be a backup's, a restore's or a move's.
            $this->assertStringContainsString('A backup, restore or move is still running', $page);
            $this->assertTrue($this->lease()->held());
        } finally {
            flock($run, LOCK_UN);
            fclose($run);
        }

        $this->assertTrue($this->lease()->unlockWithCode($code, null, '203.0.113.9'), 'the run ended: the code works');
    }

    public function testGateLetsTheRestoringProcessThrough(): void
    {
        // Ruling R25: the process holding the lease (a synchronous job dispatching app.bootstrap) is not 503'd.
        $this->gate();
        $this->request(['controller' => 'DashboardController', 'action' => 'show']);
        $this->lease()->acquire('restore', 1);
        Lease::own();
        try {
            $this->assertSame('', $this->bootstrap());
            $this->assertSame([], $this->exits);
        } finally {
            Lease::disown();
        }
        $this->bootstrap();
        $this->assertSame([[0, '']], $this->exits, 'any other process still gets 503');
    }

    public function testForceUnlockRemovesTheFileWhenTheRowCannotBeDeleted(): void
    {
        $this->lease()->acquire('restore', 1);
        $this->container['db']->getConnection()->exec('DROP TABLE lifeboat_lease');

        $this->assertSame(['row' => false, 'file' => true], $this->lease()->forceUnlock(null));
        $this->assertFileDoesNotExist($this->root.'/lease.lock');
        $this->assertSame(['unlock fail'], $this->actions());
        $this->assertSame('{"via":"cli","row":false,"file":true}', $this->logRows()[0]['detail']);

        $app = new Application();
        $app->add(new UnlockCommand($this->container));
        $tester = new CommandTester($app->find('lifeboat:unlock'));
        $this->assertSame(1, $tester->execute([]));
        $this->assertStringContainsString('lease row: not cleared', $tester->getDisplay());
        $this->assertStringContainsString('lease file: cleared', $tester->getDisplay());
    }

    /** A lease known only from its row (data/lifeboat gone): lifeboat:unlock clears it and creates no directory. */
    public function testUnlockCreatesNoLifeboatDirectory(): void
    {
        $this->lease()->acquire('restore', 1);
        self::rmTree($this->root);
        $this->assertTrue($this->lease()->held());

        $app = new Application();
        $app->add(new UnlockCommand($this->container));
        $tester = new CommandTester($app->find('lifeboat:unlock'));
        $this->assertSame(0, $tester->execute([]), $tester->getDisplay());
        $this->assertStringContainsString('Maintenance lease cleared.', $tester->getDisplay());
        $this->assertFalse($this->lease()->held());
        $this->assertDirectoryDoesNotExist($this->root);
    }

    public function testAcquireReportsAnUnreadableRowAsTheDatabaseError(): void
    {
        // held() fails closed, but acquire() must not blame a lease that does not exist.
        $this->container['db']->getConnection()->exec('DROP TABLE lifeboat_lease');
        try {
            $this->lease()->acquire('restore', 1);
            $this->fail('acquire succeeded without a lease table');
        } catch (LifeboatException $e) {
            $this->fail('reported as '.$e->code());
        } catch (\Exception $e) {
            $this->assertInstanceOf(\PicoDb\SQLException::class, $e);
        }
        $this->assertFileDoesNotExist($this->root.'/lease.lock');
    }

    public function testWebRequestGets503WhileHeld(): void
    {
        $ran = [];
        // Other plugins' onStartup listeners (priority 0) and an eager one must never run while the lease is held.
        $this->dispatcher->addListener('app.bootstrap', function () use (&$ran) { $ran[] = 'startup'; });
        $this->dispatcher->addListener('app.bootstrap', function () use (&$ran) { $ran[] = 'eager'; }, PHP_INT_MAX - 1);
        $this->gate();
        $this->request(['controller' => 'DashboardController', 'action' => 'show']);

        $this->assertSame('', $this->bootstrap(), 'not held: the gate lets the request through');
        $this->assertSame(['eager', 'startup'], $ran);
        $this->assertSame([], $this->exits);
        $this->assertSame([], $this->sessionEnds, 'not held: the session is left alone');

        $ran = [];
        $this->lease()->acquire('restore', 1);
        $page = $this->bootstrap();

        $this->assertSame([[0, '']], $this->exits);
        $this->assertSame([false], $this->sessionEnds, 'the session is ended, before the response, so it is never written back');
        $this->assertSame([], $ran);
        $sent = $this->sent();
        $this->assertSame(503, $sent['status']);
        $this->assertSame('30', $sent['headers']['Retry-After']);
        $this->assertSame('no-store', $sent['headers']['Cache-Control']);
        $this->assertStringContainsString("default-src 'none'", $sent['headers']['Content-Security-Policy']);
        $this->assertSame($sent['body'], $page);
        $this->assertStringContainsString('<form method="post"', $page);
        $this->assertStringContainsString('name="code"', $page);
        // Task 19 review M4: a move holds the same lease, so the page speaks of both.
        $this->assertStringContainsString('If the restore or move stopped part-way', $page);
        $this->assertStringNotContainsString('<script', $page);
        $this->assertDoesNotMatchRegularExpression('/\son[a-z]+=/i', $page);
    }

    /** Ruling R38: the gate takes the in-flight lock first; while a restore drains, every new request is turned away. */
    public function testGateHoldsTheInFlightLockAndTurnsAwayDuringADrain(): void
    {
        $path = $this->container['lifeboatPaths']->inFlight();
        $this->assertSame(dirname($this->container['lifeboatPaths']->root()).'/lifeboat-inflight.lock', $path, 'in DATA_DIR, reachable without the 0700 Lifeboat directory');
        $this->gate();
        $this->request(['controller' => 'DashboardController', 'action' => 'show']);

        try {
            $this->assertSame('', $this->bootstrap(), 'no lease, no drain: through');
            $probe = fopen($path, 'c');
            $this->assertFalse(flock($probe, LOCK_EX | LOCK_NB), 'the request holds the shared lock');
            fclose($probe);
            InFlight::leave();

            $drain = InFlight::drain($path, 0.2);
            $this->bootstrap();
            $this->assertSame([[0, '']], $this->exits, 'a drain alone (its lease row unreadable or not yet visible) turns requests away');
            $this->assertSame(503, $this->sent()['status']);
            InFlight::end($drain);
        } finally {
            InFlight::leave();
        }
    }

    /**
     * Codex re-review: the queue worker holds the lock from its start to its exit (each job's app.bootstrap
     * re-dispatch included), so a restore refuses while a worker runs instead of copying under a running job.
     */
    public function testQueueWorkerHoldsTheInFlightLock(): void
    {
        $path = $this->container['lifeboatPaths']->inFlight();
        try {
            $this->gate('cli', ['./cli', 'worker'])->onBootstrap();

            $probe = fopen($path, 'c');
            $this->assertFalse(flock($probe, LOCK_EX | LOCK_NB));
            fclose($probe);
            $this->assertSame([], $this->exits);
        } finally {
            InFlight::leave();
        }
    }

    /** Codex re-review: a process that cannot take the lock is never invisible to the drain: it is turned away. */
    public function testALockThatCannotBeTakenTurnsTheProcessAway(): void
    {
        $path = $this->container['lifeboatPaths']->inFlight();
        @unlink($path);
        symlink('/nonexistent', $path);
        try {
            $this->gate('cli', ['./cli', 'cronjob'])->onBootstrap();
        } catch (LeaseTestExit) {
        } finally {
            unlink($path);
        }
        $this->assertSame(BaseCommand::EXIT_LEASE_HELD, $this->exits[0][0]);
        $this->assertStringContainsString('lifeboat-inflight.lock', $this->exits[0][1]);
    }

    public function testListenerIsOnAppBootstrapAtTheTopPriority(): void
    {
        $found = false;
        foreach ($this->dispatcher->getListeners('app.bootstrap') as $listener) {
            if ($listener instanceof \Closure && (new \ReflectionFunction($listener))->getClosureScopeClass()?->getName() === Plugin::class) {
                $this->assertSame(PHP_INT_MAX, $this->dispatcher->getListenerPriority('app.bootstrap', $listener));
                $found = true;
            }
        }
        $this->assertTrue($found, 'no Lifeboat listener on app.bootstrap');
    }

    public function testJsonRpcGets503(): void
    {
        $this->container->register(new ApiProvider());
        $api = $this->container['api'];
        (new \ReflectionProperty($api, 'payload'))->setValue($api, ['jsonrpc' => '2.0', 'method' => 'getVersion', 'id' => 1]);
        $this->gate();
        unset($this->container['response']);
        $this->container['response'] = new LeaseTestResponse($this->container);
        $this->lease()->acquire('restore', 1);

        ob_start();
        try {
            $out = $api->execute();
            $this->fail('the API answered while the lease was held: '.$out);
        } catch (LeaseTestExit) {
        } finally {
            $page = (string) ob_get_clean();
        }

        $this->assertSame([[0, '']], $this->exits);
        $this->assertSame([false], $this->sessionEnds);
        $this->assertSame(503, $this->sent()['status']);
        $this->assertSame('30', $this->sent()['headers']['Retry-After']);
        $this->assertStringContainsString('name="code"', $page);
    }

    public function testStatusAndUnlockExempt(): void
    {
        $code = $this->lease()->acquire('restore', 1);
        $this->gate();

        $status = ['controller' => 'LifeboatStatusController', 'action' => 'status', 'plugin' => 'Lifeboat'];
        $cancel = ['controller' => 'LifeboatStatusController', 'action' => 'cancel', 'plugin' => 'Lifeboat'];

        // Status needs an admin session (R24): anonymous and 2FA-pending sessions get 403.
        foreach (['anonymous' => fn () => $_SESSION = [], '2fa pending' => fn () => $this->admin(true)] as $who => $session) {
            $session();
            $this->request($status);
            $this->assertSame(['error' => 'forbidden'], json_decode($this->bootstrap(), true), $who);
            $this->assertSame(403, $this->sent()['status'], $who);
        }
        $this->admin();
        $this->request($status);
        $body = $this->bootstrap();
        $this->assertSame(200, $this->sent()['status']);
        $decoded = json_decode($body, true);
        $this->assertTrue($decoded['held']);
        $this->assertSame('restore', $decoded['operation']);
        $this->assertStringNotContainsString('$2y$', $body);
        $this->assertStringNotContainsString('hash', $body);

        // Cancel: admin, POST and a valid CSRF token, else 405/403; then the 409 stub.
        $this->admin();
        $this->request($cancel);
        $this->bootstrap();
        $this->assertSame(405, $this->sent()['status']);
        $this->admin();
        $this->request($cancel, ['csrf_token' => 'x']);
        $this->bootstrap();
        $this->assertSame(403, $this->sent()['status'], 'bad token');
        $this->admin();
        $token = $this->container['token']->getCSRFToken();
        $keep = $_SESSION;
        unset($_SESSION['user']);
        $this->request($cancel, ['csrf_token' => $token]);
        $this->bootstrap();
        $this->assertSame(403, $this->sent()['status'], 'valid token, no admin');
        $_SESSION = $keep;
        $this->request($cancel, ['csrf_token' => $token]);
        $this->assertSame(['error' => 'not_cancellable'], json_decode($this->bootstrap(), true));
        $this->assertSame(409, $this->sent()['status']);
        $this->assertTrue($this->lease()->held());

        // Anything else, including look-alikes, gets the 503 page.
        $blocked = [
            ['controller' => 'LifeboatStatusController', 'action' => 'statuses', 'plugin' => 'Lifeboat'],
            ['controller' => 'LifeboatStatusController', 'action' => 'status'],
            ['controller' => 'LifeboatStatusController', 'action' => 'status', 'plugin' => 'Other'],
            ['controller' => 'ConfigController', 'action' => 'index', 'next' => 'lifeboat/status'],
            ['controller' => 'DashboardController', 'action' => 'show', 'plugin' => 'Lifeboat'],
        ];
        foreach ($blocked as $get) {
            $this->request($get);
            $this->bootstrap();
            $this->assertSame(503, $this->sent()['status'], json_encode($get));
        }
        $this->request([], [], ['REQUEST_URI' => '/index.php/x/lifeboat/status']);
        $this->bootstrap();
        $this->assertSame(503, $this->sent()['status'], 'a URI that merely contains the route');

        // A GET to unlock changes nothing.
        $this->request(['controller' => 'LifeboatStatusController', 'action' => 'unlock', 'plugin' => 'Lifeboat']);
        $this->bootstrap();
        $this->assertSame(405, $this->sent()['status']);
        $this->assertTrue($this->lease()->held());

        // A wrong code: still held, the maintenance page again with a notice.
        $this->request(['controller' => 'LifeboatStatusController', 'action' => 'unlock', 'plugin' => 'Lifeboat'], ['code' => str_repeat('Z', 20)]);
        $page = $this->bootstrap();
        $this->assertSame(503, $this->sent()['status']);
        $this->assertStringContainsString('name="code"', $page);
        $this->assertTrue($this->lease()->held());

        // The right code, without a session or CSRF token: the one-time code is the credential.
        $this->request(['controller' => 'LifeboatStatusController', 'action' => 'unlock', 'plugin' => 'Lifeboat'], ['code' => $code]);
        $this->bootstrap();
        $this->assertSame(200, $this->sent()['status']);
        $this->assertFalse($this->lease()->held());
        $this->assertCount(16, $this->exits, 'every request, exempt or not, ended the process');
        $this->assertSame([[0, '']], array_unique($this->exits, SORT_REGULAR));
        $this->assertSame(array_fill(0, 16, false), $this->sessionEnds, 'every one ended its session before responding');
    }

    public function testCleanUrlRoutesAreExempt(): void
    {
        $this->container['route']->enable();
        $paths = $this->container['lifeboatPaths'];
        $env = $this->container['lifeboatEnv'];
        (new Plugin($this->container))->initialize();
        // initialize() registered the real DATA_DIR layout again: keep this test's private one.
        unset($this->container['lifeboatPaths'], $this->container['lifeboatEnv']);
        $this->container['lifeboatPaths'] = $paths;
        $this->container['lifeboatEnv'] = $env;
        $this->lease()->acquire('restore', 1);
        $this->gate();

        $this->admin();
        $this->request([], [], ['REQUEST_URI' => '/lifeboat/status']);
        $this->assertTrue(json_decode($this->bootstrap(), true)['held']);
        $this->assertSame(200, $this->sent()['status']);

        $this->request([], [], ['REQUEST_URI' => '/lifeboat/statusx']);
        $this->bootstrap();
        $this->assertSame(503, $this->sent()['status']);
    }

    public function testMaintenancePageNeedsNoDatabase(): void
    {
        $this->lease()->acquire('restore', 1);
        $this->gate();
        $this->request(['controller' => 'DashboardController', 'action' => 'show']);
        // Mid-restore Kanboard's own tables may be empty or locked; the page must not touch them.
        $pdo = $this->container['db']->getConnection();
        foreach (['settings', 'users', 'sessions'] as $table) {
            $pdo->exec('DROP TABLE IF EXISTS '.$table);
        }
        $page = $this->bootstrap();
        $this->assertSame(503, $this->sent()['status']);
        $this->assertStringContainsString('name="code"', $page);
    }

    public function testCliCommandsHonourLease(): void
    {
        $app = new Application();
        $app->setAutoExit(false);
        $stub = new LeaseTestStubCommand($this->container);
        $app->add($stub);
        $app->add(new UnlockCommand($this->container));

        $tester = new CommandTester($app->find('lifeboat:stub'));
        $this->assertSame(0, $tester->execute([]));
        $this->assertTrue($stub->ran);

        $stub->ran = false;
        $this->lease()->acquire('restore', 1);
        $this->assertSame(75, $tester->execute([], ['capture_stderr_separately' => true]));
        $this->assertSame("error: lease_held\n", $tester->getErrorOutput());
        $this->assertFalse($stub->ran);

        // lifeboat:unlock is the exception: it runs while held and clears the lease.
        $unlock = new CommandTester($app->find('lifeboat:unlock'));
        $this->assertSame(0, $unlock->execute([]));
        $this->assertFalse($this->lease()->held());
        $this->assertSame(['unlock ok'], $this->actions());
        $this->assertSame(0, $unlock->execute([]), 'unlocking with no lease is a no-op');
        $this->assertSame(['unlock ok'], $this->actions());
    }

    public function testCliGateStopsKanboardCommandsButNotLifeboatOnes(): void
    {
        // Kanboard's cronjob and worker write to the database; app.bootstrap fires before them on ./cli and in
        // the queue's JobHandler (ruling R22).
        unset($this->container['cli']);
        $this->container['cli'] = $app = new Application('Kanboard', 'test');
        foreach (['cronjob', 'worker', 'lifeboat:backup'] as $name) {
            $app->add(new Command($name));
        }
        $app->add(new UnlockCommand($this->container));
        $this->lease()->acquire('restore', 1);

        $cases = [
            ['cronjob', true], ['cron', true], ['worker', true], ['nope', true], [null, true], ['-v', true],
            ['lifeboat:unlock', false], ['lifeboat:unl', false], ['lifeboat:backup', false],
        ];
        foreach ($cases as [$arg, $blocked]) {
            $this->exits = [];
            $argv = $arg === null ? ['cli'] : ($arg === '-v' ? ['cli', '-v', 'cronjob'] : ['cli', $arg]);
            $this->gate('cli', $argv);
            $this->bootstrap();
            $this->assertSame($blocked ? [[75, "error: lease_held\n"]] : [], $this->exits, (string) $arg);
        }

        $this->lease()->release();
        $this->exits = [];
        $this->gate('cli', ['cli', 'cronjob']);
        $this->bootstrap();
        $this->assertSame([], $this->exits, 'no lease: cron runs');
    }
}
