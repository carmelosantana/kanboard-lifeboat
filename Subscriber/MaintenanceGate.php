<?php
namespace Kanboard\Plugin\Lifeboat\Subscriber;

use Kanboard\Core\Base;
use Kanboard\Plugin\Lifeboat\Console\BaseCommand;
use Kanboard\Plugin\Lifeboat\Controller\LifeboatStatusController;
use Kanboard\Plugin\Lifeboat\Core\Fs\InFlight;
use Kanboard\Plugin\Lifeboat\Model\Lease;
use Pimple\Container;
use Symfony\Component\Console\Input\ArgvInput;

/**
 * Container key `lifeboatGate`: the 503 gate while the maintenance lease is held (spec: Flows → Restore, step 3).
 *
 * Plugin.php puts onBootstrap() on `app.bootstrap` at PHP_INT_MAX, so it runs before every other listener,
 * other plugins' onStartup and Kanboard's BootstrapSubscriber included. That event fires from
 * BootstrapMiddleware (index.php), the API AuthenticationMiddleware (jsonrpc.php), ./cli and the queue's
 * JobHandler, so this one listener covers every entry point except ./cli db:migrate and db:version, which
 * Kanboard starts without the event.
 *
 * - Web and API: the PHP session Kanboard opened before app.bootstrap is aborted first, so nothing writes it
 *   back at shutdown (the default database session handler would re-insert a session restore step 7 deleted,
 *   with its pre-restore role). Then every request gets HTTP 503, Retry-After: 30 and the maintenance page, and
 *   the process exits.
 *   The page is plain HTML (no script) and is built without the database: mid-restore Kanboard's tables may be
 *   empty or locked.
 * - Exempt: LifeboatStatusController's status, cancel and unlock, as Kanboard's Router resolved them from the
 *   request (controller/action/plugin parameters or the clean-URL route) — the same resolution the Runner uses
 *   to pick the method, never a substring of the URI. While the lease is held the gate serves them itself and
 *   exits, so no session check, login redirect or role lookup (all database reads) runs first. What they need
 *   from the session (admin role, user id, CSRF check) is read from $_SESSION before the session is aborted.
 *   status needs an admin session, cancel an admin session plus POST and CSRF; unlock is anonymous (R23, R24).
 * - The process running the restore that holds the lease (Lease::ownedHere()) passes: its own app.bootstrap
 *   re-dispatch (a synchronous queue job) must not stop it mid-restore.
 * - In flight (ruling R38): before anything else every request and command (the queue worker for its whole
 *   life) takes the shared in-flight lock and keeps it to its end (Core\Fs\InFlight); a request that finds a
 *   restore draining is turned away as under the lease, and one that cannot take the lock at all is turned
 *   away too (CLI exit 75), since it would run invisible to the drain.
 * - CLI: any command that does not resolve to a `lifeboat:*` command exits 75 with `error: lease_held` on stderr
 *   (ruling R22). Lifeboat's own commands make their own check (Console\BaseCommand); lifeboat:unlock is exempt.
 */
class MaintenanceGate extends Base
{
    public const RETRY_AFTER = 30;
    public const PLUGIN = 'Lifeboat';
    public const CONTROLLER = 'LifeboatStatusController';
    public const EXEMPT_ACTIONS = ['status', 'cancel', 'unlock'];
    private const CSP = "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'";

    private readonly string $sapi;
    private readonly ?array $argv;
    /** @var \Closure(int, string): void */
    private readonly \Closure $exit;
    /** @var \Closure(): void */
    private readonly \Closure $endSession;

    /**
     * @param ?string $sapi PHP_SAPI unless a test says otherwise
     * @param ?array $argv the CLI arguments; $_SERVER['argv'] by default
     * @param ?\Closure(int, string): void $exit writes the string to stderr and exits with the status
     * @param ?\Closure(): void $endSession aborts the active PHP session (discarding it, no write-back)
     */
    public function __construct(Container $container, ?string $sapi = null, ?array $argv = null, ?\Closure $exit = null, ?\Closure $endSession = null)
    {
        parent::__construct($container);
        $this->sapi = $sapi ?? PHP_SAPI;
        $this->argv = $argv;
        $this->exit = $exit ?? static function (int $status, string $stderr): never {
            if ($stderr !== '') {
                file_put_contents('php://stderr', $stderr);
            }
            exit($status);
        };
        $this->endSession = $endSession ?? static function (): void {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_abort();
            }
        };
    }

    public function onBootstrap(): void
    {
        // Ruling R38: hold the in-flight lock to this process's end, so a restore drains this request before its
        // safety snapshot; while a drain holds it, the request is turned away like under the lease.
        $path = $this->container['lifeboatPaths']->inFlight();
        $inFlight = InFlight::enter($path);
        // The restoring process itself (ruling R25): a synchronous job it dispatches must not 503 the restore.
        if (Lease::ownedHere()) {
            return;
        }
        if ($inFlight === InFlight::UNAVAILABLE) {
            // Running without the lock would be invisible to a restore's drain.
            $this->turnAway(sprintf('Lifeboat cannot lock %s: run ./cli as the web server\'s user, and keep the data directory writable for it.', basename($path)));

            return;
        }
        if ($inFlight === InFlight::HELD && !$this->lease()->held()) {
            return;
        }
        if ($this->sapi === 'cli') {
            if (!$this->cliExempt()) {
                ($this->exit)(BaseCommand::EXIT_LEASE_HELD, BaseCommand::LEASE_HELD_MESSAGE."\n");
            }
            return;
        }
        $action = $this->exemptAction();
        $controller = null;
        if ($action !== null) {
            $controller = new LifeboatStatusController($this->container);
            $controller->captureSession();
        }
        ($this->endSession)();
        if ($controller !== null) {
            $controller->{$action}();
        } else {
            $this->respond();
        }
        ($this->exit)(0, '');
    }

    /** The exempt action this request was routed to, or null. Case-insensitive, as PHP's method lookup is. */
    public function exemptAction(): ?string
    {
        if (strcasecmp($this->router->getPlugin(), self::PLUGIN) !== 0 || strcasecmp($this->router->getController(), self::CONTROLLER) !== 0) {
            return null;
        }
        foreach (self::EXEMPT_ACTIONS as $action) {
            if (strcasecmp($this->router->getAction(), $action) === 0) {
                return $action;
            }
        }

        return null;
    }

    /** Sends the maintenance page with $status (503 while held), optionally with a notice. */
    public function respond(?string $notice = null, int $status = 503, bool $unlocked = false): void
    {
        $body = $this->template->render('lifeboat:maintenance', [
            'notice' => $notice,
            'unlocked' => $unlocked,
            'unlock_url' => $this->helper->url->to(self::CONTROLLER, 'unlock', ['plugin' => self::PLUGIN]),
            'home_url' => $this->helper->url->dir() ?: '/',
        ]);
        if ($status === 503) {
            $this->response->withHeader('Retry-After', (string) self::RETRY_AFTER);
        }
        $this->response
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('Content-Security-Policy', self::CSP)
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->html($body, $status);
    }

    /** True when argv names a command that resolves (abbreviations included) to a lifeboat:* command. */
    /** A process that cannot take the in-flight lock: CLI exit 75 with $why, web 503 with it as the notice. */
    private function turnAway(string $why): void
    {
        if ($this->sapi === 'cli') {
            ($this->exit)(BaseCommand::EXIT_LEASE_HELD, BaseCommand::LEASE_HELD_MESSAGE.' ('.$why.")\n");

            return;
        }
        ($this->endSession)();
        $this->respond($why);
        ($this->exit)(0, '');
    }

    private function cliExempt(): bool
    {
        $first = (new ArgvInput($this->argv ?? ($_SERVER['argv'] ?? [])))->getFirstArgument();
        if (!is_string($first) || $first === '') {
            return false;
        }
        try {
            return str_starts_with((string) $this->container['cli']->find($first)->getName(), 'lifeboat:');
        } catch (\Throwable) {
            return false;
        }
    }

    private function lease(): Lease
    {
        return $this->container['lifeboatLease'];
    }
}
