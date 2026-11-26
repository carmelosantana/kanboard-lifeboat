<?php
namespace Kanboard\Plugin\Lifeboat\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use Kanboard\Plugin\Lifeboat\Model\Lease;
use Kanboard\Plugin\Lifeboat\Model\RunLock;
use Kanboard\Plugin\Lifeboat\Subscriber\MaintenanceGate;

/**
 * The actions MaintenanceGate leaves open while the lease is held (spec: Restore steps 3 and 7). They read the
 * lease file (and Lifeboat's own lease row) and $_SESSION only, never Kanboard's tables, which may be mid-restore.
 *
 * While the lease is held the gate calls these directly, without Kanboard's middleware, after captureSession()
 * and after it has aborted the PHP session (so nothing is written back). Rulings R23/R24:
 * - status: an admin session (2FA validated when the admin has it), else 403; it answers the lease state and the
 *   progress files (Progress: no secret, path or code in them) and whether a run holds run.lock (R29);
 * - cancel: an admin session, POST and a valid CSRF token, else 405/403; then 409 not_cancellable (a stub until
 *   a later task wires cancellation);
 * - unlock: anonymous and without CSRF (the session may be gone mid-restore); the one-time unlock code is the
 *   credential, throttled per client (REMOTE_ADDR).
 * Without a lease the routes go through Kanboard's middleware as admin-only routes (Plugin.php).
 */
class LifeboatStatusController extends BaseController
{
    /** @var ?array{admin: bool, user_id: ?int, csrf: bool} */
    private ?array $session = null;

    /** Reads what the actions need from $_SESSION (no database), before the gate aborts the session. */
    public function captureSession(): void
    {
        $us = $this->userSession;
        $this->session = [
            'admin' => $us->isAdmin() && (!$us->hasPostAuthentication() || $us->isPostAuthenticationValidated()),
            'user_id' => $us->isLogged() ? (int) $us->getId() : null,
            'csrf' => $this->request->isPost() && $this->token->validateCSRFToken($this->request->getRawValue('csrf_token')),
        ];
    }

    public function status(): void
    {
        if (!$this->session()['admin']) {
            $this->forbidden();

            return;
        }
        $held = $this->lease()->held();
        try {
            // The progress files (Task 13): step ids, state and worded messages only; read without creating.
            $progress = $this->container['lifeboatProgress']->all();
        } catch (\Throwable) {
            $progress = null;
        }
        $this->response->withHeader('Cache-Control', 'no-store');
        // Ruling R29: whether a run holds run.lock (a non-blocking probe), so the page can tell a dead run (FPM
        // timeout, fatal, OOM) whose progress still says running from a slow one.
        $active = RunLock::heldByARun($this->container['lifeboatPaths']->runLock());
        $this->response->json(['held' => $held] + ($held ? $this->lease()->state() ?? [] : []) + ['progress' => $progress, 'run_active' => $active]);
    }

    public function cancel(): void
    {
        if (!$this->request->isPost()) {
            $this->methodNotAllowed();

            return;
        }
        if (!$this->session()['admin'] || !$this->session()['csrf']) {
            $this->forbidden();

            return;
        }
        $this->response->withHeader('Cache-Control', 'no-store');
        $this->response->json(['error' => 'not_cancellable'], 409);
    }

    public function unlock(): void
    {
        if (!$this->request->isPost()) {
            $this->methodNotAllowed();

            return;
        }
        if (!$this->lease()->held()) {
            $this->gate()->respond(t('No maintenance lease is held.'), 200, true);

            return;
        }
        $code = $this->request->getRawValue('code');
        $client = $this->request->getServerVariable('REMOTE_ADDR');
        try {
            $unlocked = is_string($code) && $this->lease()->unlockWithCode($code, $this->session()['user_id'], is_string($client) ? $client : null);
        } catch (LifeboatException $e) {
            if ($e->code() !== 'lease_held') {
                throw $e;
            }
            // A run still holds run.lock (ruling R25): a backup, restore or move is at work; the lease stays.
            $this->gate()->respond(t('A backup, restore or move is still running. Try again when it has finished.'));

            return;
        }
        if ($unlocked) {
            $this->gate()->respond(t('The maintenance lease is cleared.'), 200, true);

            return;
        }
        $this->gate()->respond(t('That unlock code was not accepted.'));
    }

    /** @return array{admin: bool, user_id: ?int, csrf: bool} */
    private function session(): array
    {
        if ($this->session === null) {
            $this->captureSession();
        }

        return $this->session;
    }

    private function forbidden(): void
    {
        $this->response->withHeader('Cache-Control', 'no-store');
        $this->response->json(['error' => 'forbidden'], 403);
    }

    private function methodNotAllowed(): void
    {
        $this->response->withHeader('Allow', 'POST');
        $this->response->text('Method Not Allowed', 405);
    }

    private function lease(): Lease
    {
        return $this->container['lifeboatLease'];
    }

    private function gate(): MaintenanceGate
    {
        return $this->container['lifeboatGate'];
    }
}
