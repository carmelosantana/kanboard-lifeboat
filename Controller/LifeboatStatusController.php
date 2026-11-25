<?php
namespace Kanboard\Plugin\Lifeboat\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Plugin\Lifeboat\Model\Lease;
use Kanboard\Plugin\Lifeboat\Subscriber\MaintenanceGate;

/**
 * The actions MaintenanceGate leaves open while the lease is held (spec: Restore steps 3 and 7). They read the
 * lease file (and Lifeboat's own lease row) only, never Kanboard's tables, which may be mid-restore.
 *
 * While the lease is held the gate calls these directly, without Kanboard's authentication middleware: the
 * restoring admin's session may be gone. The unlock form therefore carries no CSRF token; the one-time unlock
 * code (96 random bits, throttled, shown only to the admin who started the run) is the credential. Without a
 * lease the routes go through Kanboard's middleware as admin-only routes (Plugin.php).
 *
 * Task 13 extends status with progress; cancel answers 409 not_cancellable until a later task wires it.
 */
class LifeboatStatusController extends BaseController
{
    public function status(): void
    {
        $held = $this->lease()->held();
        $this->response->withHeader('Cache-Control', 'no-store');
        $this->response->json(['held' => $held] + ($held ? $this->lease()->state() ?? [] : []));
    }

    public function cancel(): void
    {
        $this->response->withHeader('Cache-Control', 'no-store');
        $this->response->json(['error' => 'not_cancellable'], 409);
    }

    public function unlock(): void
    {
        if (!$this->request->isPost()) {
            $this->response->withHeader('Allow', 'POST');
            $this->response->text('Method Not Allowed', 405);

            return;
        }
        if (!$this->lease()->held()) {
            $this->gate()->respond(t('No maintenance lease is held.'), 200, true);

            return;
        }
        $code = $this->request->getRawValue('code');
        $userId = $this->userSession->isLogged() ? (int) $this->userSession->getId() : null;
        if (is_string($code) && $this->lease()->unlockWithCode($code, $userId)) {
            $this->gate()->respond(t('The maintenance lease is cleared.'), 200, true);

            return;
        }
        $this->gate()->respond(t('That unlock code was not accepted.'));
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
