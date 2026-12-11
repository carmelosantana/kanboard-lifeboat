<?php
namespace Kanboard\Plugin\Lifeboat\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\Lifeboat\Core\Crypto\Header;
use Kanboard\Plugin\Lifeboat\Core\Crypto\Key;
use Kanboard\Plugin\Lifeboat\Core\Crypto\KeyStore;
use Kanboard\Plugin\Lifeboat\Core\Fs\PrivateFile;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use Kanboard\Plugin\Lifeboat\Model\ArchiveModel;
use Kanboard\Plugin\Lifeboat\Model\ErrorText;
use Kanboard\Plugin\Lifeboat\Model\ExposureCheck;
use Kanboard\Plugin\Lifeboat\Model\LogModel;
use Kanboard\Plugin\Lifeboat\Model\MoveService;
use Kanboard\Plugin\Lifeboat\Model\Paths;
use Kanboard\Plugin\Lifeboat\Model\PreflightReport;
use Kanboard\Plugin\Lifeboat\Model\Progress;
use Kanboard\Plugin\Lifeboat\Model\Reauth;
use Kanboard\Plugin\Lifeboat\Model\RestoreService;
use Kanboard\Plugin\Lifeboat\Model\RunLock;

/**
 * Settings → Lifeboat (spec: UI; Security rules): the Backups, Restore, Move database and Key tabs.
 *
 * Every action checks app admin itself (the access map does too), every POST checks Kanboard's CSRF token, and
 * state changes are POST only (a GET gets 405). The download is a GET with a reusable CSRF token in the query.
 * Restore and the key page also need re-auth (Reauth, Task 12) and restore a typed `RESTORE` (spec Decision 2,
 * ruling R5). No filesystem path ever comes from the request: archives are addressed by id, files in import/ by
 * an opaque token (HMAC of the name under the instance key), never by name.
 *
 * The one-time unlock code (restore run): RestoreService hands it to a callback right after it takes the lease
 * and before it stages or copies anything. The callback renders the progress page with the code, sends it, and
 * finishes the HTTP response (fastcgi_finish_request, else flush); the restore then carries on in the same PHP
 * process with no further output, and the page polls the status endpoint. The code exists only in that response
 * body: never in the progress file, the log, the session or any other file.
 *
 * The move (spec: Flows → Move; rulings R42, R45, R46) follows the restore: refused when LIFEBOAT_WEB_RESTORE is
 * false or the response cannot finish early, re-auth before the run, the unlock code (with the lease; without it,
 * the page alone once the target has checked out) sent before the copy. The target's settings live in the request
 * only: never the session, the database, the progress file or the log (which holds a hash of the identity); the
 * identity and the config lines are shown to the admin in the page and nowhere else. No file path is taken from
 * the form (the SSL files of a MySQL target are for the CLI).
 *
 * Errors are shown as ErrorText wording, never an exception's own message or context.
 */
class LifeboatController extends BaseController
{
    public const CONFIRM_PHRASE = 'RESTORE';
    public const RESTORE_STEPS = ['preflight', 'lease', 'drain', 'safety', 'stage', 'copy', 'files', 'sessions'];
    /** MoveService's phases, in order; without the lease there is no lease or drain step. */
    public const MOVE_STEPS = ['target', 'lease', 'drain', 'snapshot', 'build', 'preflight', 'copy'];
    private const MOVE_FIELDS = ['driver', 'hostname', 'port', 'database', 'username', 'filename'];
    private const IMPORT_TOKEN = '/^i([0-9a-f]{64})$/D';
    private const ARCHIVE_REF = '/^a([1-9][0-9]{0,9})$/D';

    // --- Backups ---------------------------------------------------------------------------------------------

    public function backups(): void
    {
        $this->requireAdmin();
        $this->render('Lifeboat:backups', [
            'archives' => $this->archives()->all(),
            'exposure' => $this->exposureCheck()->status(),
            'curl' => $this->exposureCheck()->curlAvailable(),
            'application_url_set' => trim((string) $this->configModel->get('application_url')) !== '',
            'skipped' => $this->container['lifeboatLog']->skippedByArchive(),
        ]);
    }

    /** "Check now": asks the web server again, whatever the cache says (ruling R31). */
    public function exposure(): void
    {
        $this->requireAdmin();
        if (!$this->postOnly()) {
            return;
        }
        $this->checkCSRFForm();
        $this->exposureCheck()->status(true);
        $this->response->redirect($this->helper->url->to('LifeboatController', 'backups', ['plugin' => 'Lifeboat']));
    }

    /**
     * A web backup. Where the response can finish early (FPM, LiteSpeed) it answers once the run lock is held and
     * the run carries on: hosts cut a long request (nginx 60 s, Cloudflare 100 s) and the page then reloaded with
     * no word while the run went on or died unseen. The session is closed first, so the run never writes a stale
     * session over the newer page's (its CSRF tokens). lifeboat.js sees X-Lifeboat-Running and follows the progress
     * file, which carries the outcome; a form posted without the script gets a redirect and a flash saying so.
     * Elsewhere (mod_php) the backup runs inside the request as before.
     */
    public function create(): void
    {
        $this->requireAdmin();
        if (!$this->postOnly()) {
            return;
        }
        $this->checkCSRFForm();
        $passphrase = $this->rawString('passphrase');
        $backups = $this->helper->url->to('LifeboatController', 'backups', ['plugin' => 'Lifeboat']);
        $early = $this->canFinishEarly();
        // Progress only once this run holds the run lock: a run that loses it never touches the other's (R29).
        $started = false;
        $sent = false;
        try {
            $this->container['lifeboatBackup']->create(
                // As the restore's safety backup does: no files directory yet means no attachments to include.
                $this->rawString('include_files') === '1' && is_dir($this->container['lifeboatEnv']->filesDir()),
                $passphrase === '' ? null : $passphrase,
                'manual',
                $this->userId(),
                function () use (&$started, &$sent, $early, $backups): void {
                    $started = true;
                    $this->track(fn (Progress $p) => $p->start('backup', ['backup']));
                    if ($early) {
                        $this->answerBackupStarted($backups);
                        $sent = true;
                    }
                },
            );
            unset($passphrase);
            $this->track(fn (Progress $p) => $p->finish('backup', 'done'));
            if (!$sent) {
                $this->flash->success(t('Backup created.'));
            }
        } catch (\Throwable $e) {
            $message = ErrorText::of($e, 'backup');
            if ($started) {
                $this->track(fn (Progress $p) => $p->finish('backup', 'failed', $message));
            }
            if (!$sent) {
                $this->flash->failure($message);
            }
        }
        if (!$sent) {
            $this->response->redirect($backups);
        }
    }

    /** The early answer of a web backup (create()): sent, then the session closed and the response finished. */
    private function answerBackupStarted(string $backups): void
    {
        ignore_user_abort(true);
        $this->response->withHeader('Cache-Control', 'no-store')->withHeader('X-Lifeboat-Running', '1');
        if ($this->request->isAjax()) {
            $this->closeSession();
            $this->response->withHeader('Content-Length', '0')->withHeader('Connection', 'close');
            $this->response->status(202);
        } else {
            $this->flash->success(t('The backup is running. Refresh this page in a few minutes to see it in the list.'));
            $this->closeSession();
            $this->response->redirect($backups);
        }
        $this->finishResponse();
    }

    public function download(): void
    {
        $this->requireAdmin();
        $this->checkReusableGETCSRFParam();
        $id = $this->request->getIntegerParam('id');
        $row = $id > 0 ? $this->archives()->get($id) : null;
        try {
            $path = $row === null ? null : $this->archives()->pathOf($id);
        } catch (LifeboatException) {
            $path = null;
        }
        if ($path === null) {
            // A real 404 status: Kanboard's own not-found page answers 200.
            $this->response->withHeader('Cache-Control', 'no-store');
            $this->response->text(t('Not found'), 404);

            return;
        }
        clearstatcache(true, $path);
        $this->safeLog('download', 'ok', ['archive' => $id]);
        $this->response
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('Pragma', 'no-cache')
            ->withHeader('Content-Type', 'application/octet-stream')
            ->withHeader('Content-Disposition', 'attachment; filename="'.$row['filename'].'"')
            ->withHeader('Content-Length', (string) filesize($path))
            ->withHeader('X-Content-Type-Options', 'nosniff');
        $this->response->send();
        readfile($path);
    }

    public function confirmDelete(): void
    {
        $this->requireAdmin();
        $id = $this->request->getIntegerParam('id');
        $archive = $id > 0 ? $this->archives()->get($id) : null;
        if ($archive === null) {
            $this->response->text(t('That backup does not exist.'), 404);

            return;
        }

        $this->response->html($this->template->render('Lifeboat:delete_confirm', ['archive' => $archive]));
    }

    public function delete(): void
    {
        $this->requireAdmin();
        if (!$this->postOnly()) {
            return;
        }
        $this->checkCSRFForm();
        if ($this->rawString('confirmed') !== '1') {
            $this->response->text(t('Confirm that you want to delete this backup.'), 400);

            return;
        }

        $id = $this->postId('id');
        if ($id === null || $this->archives()->get($id) === null) {
            $this->flash->failure(t('That backup does not exist.'));
        } else {
            $lock = null;
            try {
                // Not while a backup or restore is using archives/ (retention and restore hold the same lock).
                $lock = RunLock::acquire($this->paths()->runLock(), 'delete');
                $this->archives()->delete($id);
                $this->safeLog('delete', 'ok', ['archive' => $id]);
                $this->flash->success(t('Backup deleted.'));
            } catch (\Throwable $e) {
                $this->safeLog('delete', 'fail', ['archive' => $id, 'code' => LogModel::errorCode($e)]);
                $this->flash->failure($e instanceof LifeboatException ? ErrorText::of($e) : t('The backup could not be deleted.'));
            } finally {
                if ($lock !== null) {
                    RunLock::release($lock);
                }
            }
        }
        $this->response->redirect($this->helper->url->to('LifeboatController', 'backups', ['plugin' => 'Lifeboat']));
    }

    // --- Restore ---------------------------------------------------------------------------------------------

    public function restore(): void
    {
        $this->requireAdmin();
        $this->renderRestore();
    }

    /** Stores an uploaded archive in import/ under a generated name; only an encrypted (LBX1) file is kept. */
    public function upload(): void
    {
        $this->requireAdmin();
        if (!$this->postOnly()) {
            return;
        }
        $back = $this->helper->url->to('LifeboatController', 'restore', ['plugin' => 'Lifeboat']);
        // Over post_max_size PHP drops the whole body, CSRF token included: say so instead of a bare 403. Nothing
        // is changed on this path, so it needs no token.
        $length = (int) $this->request->getServerVariable('CONTENT_LENGTH');
        $postMax = self::iniBytes((string) ini_get('post_max_size'));
        if ($this->request->getRawFormValues() === [] && $postMax > 0 && $length > $postMax) {
            $this->flash->failure(e('That file is larger than this server accepts (%s). Copy it into data/lifeboat/import/ on the server instead.', $this->helper->text->bytes($postMax)));
            $this->response->redirect($back);

            return;
        }
        $this->checkCSRFForm();
        if (!$this->reauth()->webRestoreAllowed()) {
            $this->flash->failure(ErrorText::code('web_restore_disabled'));
            $this->response->redirect($back);

            return;
        }
        $file = $this->request->getFileInfo('archive');
        $tmp = is_string($file['tmp_name'] ?? null) ? $file['tmp_name'] : '';
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || $tmp === '' || !$this->isUploadedFile($tmp)) {
            $this->flash->failure(t('The upload did not arrive. A file over the upload limit can be copied into data/lifeboat/import/ on the server instead.'));
            $this->response->redirect($back);

            return;
        }

        $in = @fopen($tmp, 'rb');
        $magic = $in === false ? '' : (string) fread($in, strlen(Header::MAGIC));
        if ($magic !== Header::MAGIC) {
            // Decision 17: the web accepts encrypted archives only; refused before anything is stored.
            if ($in !== false) {
                fclose($in);
            }
            @unlink($tmp);
            $this->safeLog('upload', 'fail', ['code' => 'unencrypted_untrusted']);
            $this->flash->failure(ErrorText::code('unencrypted_untrusted'));
            $this->response->redirect($back);

            return;
        }

        $dest = $this->paths()->import().'/lifeboat-'.gmdate('Ymd\THis\Z').'-'.bin2hex(random_bytes(8)).'.zip.lbx';
        $out = null;
        try {
            $out = PrivateFile::create($dest);
            rewind($in);
            if (stream_copy_to_stream($in, $out) === false || !fflush($out)) {
                throw new \RuntimeException('Cannot store the upload');
            }
            fclose($out);
            $out = null;
            $this->safeLog('upload', 'ok', ['size' => (int) filesize($dest)]);
            $this->flash->success(t('Archive uploaded. Pick it below to check it.'));
        } catch (\Throwable) {
            if ($out !== null) {
                fclose($out);
            }
            @unlink($dest);
            $this->safeLog('upload', 'fail', ['code' => 'disk_space']);
            $this->flash->failure(t('The archive could not be stored. Check the free disk space.'));
        } finally {
            fclose($in);
            @unlink($tmp);
        }
        $this->response->redirect($back);
    }

    /** Pre-flight (read-only): the checklist, the archive's admins and token users, and the run form. */
    public function preflight(): void
    {
        $this->requireAdmin();
        if (!$this->postOnly()) {
            return;
        }
        $this->checkCSRFForm();
        if (!$this->reauth()->webRestoreAllowed()) {
            $this->renderRestore(['error' => ErrorText::code('web_restore_disabled')]);

            return;
        }
        $source = $this->rawString('source');
        $ref = $this->resolveSource($source);
        if ($ref === null) {
            $this->renderRestore(['error' => t('Pick an archive from the list.')]);

            return;
        }
        try {
            $report = $this->restoreService()->preflight($ref, $this->keyFromForm($ref, $this->rawString('passphrase'), $this->rawString('key')));
        } catch (\Throwable $e) {
            $code = $e instanceof LifeboatException ? $e->code() : null;
            $this->renderRestore([
                'error' => ErrorText::of($e),
                'source' => $source,
                'need_key' => in_array($code, ['key_missing', 'decrypt_failed'], true),
            ]);

            return;
        }
        $this->renderRestore([
            'report' => $report,
            'can_finish_early' => $this->canFinishEarly(),
            'source' => $source,
            'key_field' => $this->rawString('passphrase') !== '' ? 'passphrase' : ($this->rawString('key') !== '' ? 'key' : null),
        ]);
    }

    /**
     * The restore itself. Refuses (nothing changed) without the switch, the typed phrase, re-auth, or a valid
     * archive; then runs RestoreService::restore. The unlock code goes to the browser before the copy (class doc).
     */
    public function run(): void
    {
        $this->requireAdmin();
        if (!$this->postOnly()) {
            return;
        }
        $this->checkCSRFForm();
        $userId = $this->userId();
        if (!$this->reauth()->webRestoreAllowed()) {
            $this->renderRestore(['error' => ErrorText::code('web_restore_disabled')]);

            return;
        }
        // Ruling R28: the unlock code must reach the browser before the copy; without a way to finish the response
        // early (FPM, LiteSpeed) it could arrive only afterwards, or never. Refused before anything happens.
        if (!$this->canFinishEarly()) {
            $this->renderRestore(['error' => self::noEarlyResponse()]);

            return;
        }
        // The phrase first, so a typo never spends a re-auth attempt.
        if ($this->rawString('confirm') !== self::CONFIRM_PHRASE) {
            $this->renderRestore(['error' => t('Type RESTORE, in capitals, to confirm. Nothing was changed.')]);

            return;
        }
        if ($this->reauth()->mode($userId) === 'none') {
            $this->renderRestore(['error' => ErrorText::cliOnly()]);

            return;
        }
        try {
            $this->reauth()->verify($userId, $this->rawString('secret'));
        } catch (\Throwable $e) {
            $this->renderRestore(['error' => ErrorText::of($e)]);

            return;
        }
        $ref = $this->resolveSource($this->rawString('source'));
        if ($ref === null) {
            $this->renderRestore(['error' => t('Pick an archive from the list.')]);

            return;
        }
        $ack = array_values(array_filter((array) $this->request->getRawValue('skip'), 'is_string'));

        $sent = false;
        $failure = [];
        // Progress starts at the first phase, which RestoreService reports only once it holds the run lock (R29).
        $started = false;
        try {
            $this->restoreService()->restore(
                $ref,
                $this->keyFromForm($ref, $this->rawString('passphrase'), $this->rawString('key')),
                $ack,
                $userId,
                function (#[\SensitiveParameter] string $code) use (&$sent): void {
                    $this->sendProgressPage('restore', $code, self::RESTORE_STEPS);
                    $sent = true;
                },
                function (string $phase) use (&$started): void {
                    if (!$started) {
                        $started = true;
                        $this->track(fn (Progress $p) => $p->start('restore', self::RESTORE_STEPS));
                    }
                    $this->track(fn (Progress $p) => $p->step('restore', $phase));
                },
                false,
                function (array $detail) use (&$failure): void {
                    $failure = $detail;
                },
            );
            $this->track(fn (Progress $p) => $p->finish('restore', 'done'));
        } catch (\Throwable $e) {
            $message = ErrorText::of($e);
            // After the lease: whether the database was put back and whether the lease is still held, as this run's
            // RestoreService reported it (never the log's latest row, which may be another run's).
            $detail = $sent ? $failure : [];
            if ($started) {
                $this->track(fn (Progress $p) => $p->finish('restore', 'failed', $message, $detail));
            }
            if (!$sent) {
                $this->renderRestore(['error' => $message.' '.t('Nothing was changed.')]);
            }
        }
    }

    // --- Move database ---------------------------------------------------------------------------------------

    /** Step 1: the target's settings (the password field is write-only: never filled in again). */
    public function move(): void
    {
        $this->requireAdmin();
        $this->renderMove();
    }

    /**
     * Step 2: connects, resolves the target's identity (MoveService::check) and shows it to confirm, with the
     * re-auth and lease fields. Writes nothing; the settings stay in this request (hidden fields carry them on, all
     * but the password, which the admin types again).
     */
    public function moveCheck(): void
    {
        $this->requireAdmin();
        if (!$this->postOnly()) {
            return;
        }
        $this->checkCSRFForm();
        if ($this->moveRefusedUpFront()) {
            return;
        }
        $form = $this->moveForm();
        try {
            $target = $this->moveService()->check(MoveService::settingsFrom($this->moveRaw($form)));
        } catch (\InvalidArgumentException) {
            $this->renderMove(['error' => ErrorText::moveSettings(), 'form' => $form]);

            return;
        } catch (\Throwable $e) {
            $this->renderMove(['error' => ErrorText::of($e, 'move'), 'details' => ErrorText::details($e), 'form' => $form]);

            return;
        }
        $this->renderMove(['form' => $form, 'target' => $target]);
    }

    /**
     * The move. Refuses (nothing changed) when the web move is off or the response cannot finish early, without
     * the confirmed identity or re-auth; then runs MoveService::run. The unlock code (with the lease) or the page
     * (without it) goes to the browser before the copy; the config lines are in that page, shown once the progress
     * says done. Failures show ErrorText wording and the target's state, never an exception's message.
     */
    public function moveRun(): void
    {
        $this->requireAdmin();
        if (!$this->postOnly()) {
            return;
        }
        $this->checkCSRFForm();
        if ($this->moveRefusedUpFront()) {
            return;
        }
        $userId = $this->userId();
        $form = $this->moveForm();
        $identity = $this->rawString('identity');
        try {
            $settings = MoveService::settingsFrom($this->moveRaw($form));
            $lines = $this->moveService()->configLines($settings);
        } catch (\InvalidArgumentException) {
            $this->renderMove(['error' => ErrorText::moveSettings(), 'form' => $form]);

            return;
        }
        if ($identity === '') {
            $this->renderMove(['error' => t('Check the target first, then confirm it.'), 'form' => $form]);

            return;
        }
        if ($this->reauth()->mode($userId) === 'none') {
            $this->renderMove(['error' => ErrorText::cliOnly(), 'form' => $form]);

            return;
        }
        try {
            $this->reauth()->verify($userId, $this->rawString('secret'));
        } catch (\Throwable $e) {
            $this->renderMove(['error' => ErrorText::of($e), 'form' => $form]);

            return;
        }

        $lease = $this->rawString('lease') === '1';
        $steps = $lease ? self::MOVE_STEPS : array_values(array_diff(self::MOVE_STEPS, ['lease', 'drain']));
        $sent = false;
        $started = false;
        $failure = [];
        $send = function (?string $code) use (&$sent, $steps, $lines): void {
            $this->sendProgressPage('move', $code, $steps, $lines);
            $sent = true;
        };
        try {
            $report = $this->moveService()->run(
                $settings,
                $identity,
                $lease,
                $userId,
                function (#[\SensitiveParameter] string $code) use ($send): void {
                    $send($code);
                },
                function (string $phase) use (&$started, &$sent, $lease, $steps, $send): void {
                    if (!$started) {
                        $started = true;
                        $this->track(fn (Progress $p) => $p->start('move', $steps));
                    }
                    $this->track(fn (Progress $p) => $p->step('move', $phase));
                    // Without the lease there is no code: the page goes once the target has checked out.
                    if (!$lease && !$sent && $phase === 'snapshot') {
                        $send(null);
                    }
                },
                function (array $detail) use (&$failure): void {
                    $failure = $detail;
                },
            );
            unset($settings);
            $held = in_array('lease_not_released', $report->warnings, true);
            // Spec: Flows → Move step 3 (how long it took), Decision 13 (the single-precision columns) and ruling
            // R35 (the columns not copied).
            $this->track(fn (Progress $p) => $p->finish('move', 'done', null, $held ? ['lease' => 'held'] : [], PreflightReport::columnLines($report->preflight->singleColumns), (int) round($report->elapsedSeconds), PreflightReport::columnLines($report->preflight->droppedColumns)));
        } catch (\Throwable $e) {
            unset($settings);
            $message = $e instanceof \InvalidArgumentException ? ErrorText::moveSettings() : ErrorText::of($e, 'move');
            // Ruling R50: the rows a refusal is about (allow-listed identifiers, never a value).
            $details = ErrorText::details($e);
            $state = is_string($failure['target_state'] ?? null) ? $failure['target_state'] : 'untouched';
            // The lease could not be released: the page says Kanboard is still in maintenance, and how to clear it.
            $held = ($failure['lease'] ?? null) === 'held';
            if ($started) {
                $this->track(fn (Progress $p) => $p->finish('move', 'failed', $message, ['target' => $state] + ($held ? ['lease' => 'held'] : []), $details));
            }
            if (!$sent) {
                $this->renderMove(['error' => $message.' '.ErrorText::targetState($state).($held ? ' '.ErrorText::leaseHeld() : ''), 'details' => $details, 'form' => $form]);
            }
        }
    }

    // --- Key -------------------------------------------------------------------------------------------------

    /** GET: the re-auth form. POST (CSRF + re-auth): the instance key, once, with the warning; logged as `key`. */
    public function key(): void
    {
        $this->requireAdmin();
        $userId = $this->userId();
        $mode = $this->reauth()->mode($userId);
        if (!$this->request->isPost()) {
            $this->renderKey($mode);

            return;
        }
        $this->checkCSRFForm();
        if ($mode === 'none') {
            $this->renderKey($mode, ErrorText::cliOnly());

            return;
        }
        try {
            $this->reauth()->verify($userId, $this->rawString('secret'));
            $key = (new KeyStore($this->paths()->root(), $this->container['lifeboatEnv']->envKey()))->display();
        } catch (\Throwable $e) {
            $this->renderKey($mode, ErrorText::of($e));

            return;
        }
        $this->safeLog('key', 'ok', ['event' => 'display']);
        $this->response->withHeader('Cache-Control', 'no-store');
        $this->renderKey($mode, null, $key);
    }

    // --- Seams (tests replace them) --------------------------------------------------------------------------

    /**
     * True when this SAPI can end the HTTP response while PHP carries on (PHP-FPM, LiteSpeed). Elsewhere
     * (mod_php with mod_deflate, zlib.output_compression, a buffering proxy) no flush is sure to reach the browser
     * before the restore ends, so web restore is refused (ruling R28).
     */
    protected function canFinishEarly(): bool
    {
        return function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request');
    }

    /** Ends the HTTP response the client is waiting for; the PHP process carries on. */
    protected function finishResponse(): void
    {
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        }
    }

    /** Writes the PHP session now and ends it: a run that carries on after the response never writes it again. */
    protected function closeSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    /** The CLI notice for a server that cannot finish a response early (ruling R28). */
    public static function noEarlyResponse(): string
    {
        return e('This web server cannot send the one-time unlock code before the restore starts copying, so restore from the web is not available here. Restore from the command line: ./cli lifeboat:restore');
    }

    /** The move's notice for a server that cannot finish a response early (rulings R28, R46). */
    public static function moveNoEarlyResponse(): string
    {
        return e('This web server cannot send the one-time unlock code before the move starts copying, so moving the database from the web is not available here. Use the command line: ./cli lifeboat:migrate');
    }

    protected function isUploadedFile(string $path): bool
    {
        return is_uploaded_file($path);
    }

    // --- Helpers ---------------------------------------------------------------------------------------------

    /**
     * Sends the progress page of $op (restore or move) and ends the response; the run carries on. $code is the
     * one-time unlock code (null: a move without the lease). $lines are a move's config lines, shown once it is done.
     *
     * @param list<string> $steps
     * @param ?array{config: list<string>, env: list<string>} $lines
     */
    private function sendProgressPage(string $op, #[\SensitiveParameter] ?string $code, array $steps, ?array $lines = null): void
    {
        $html = $this->helper->layout->config('Lifeboat:progress', [
            'title' => t('Settings').' &gt; Lifeboat &gt; '.($op === 'move' ? t('Move database') : t('Restore')),
            'op' => $op,
            'code' => $code,
            'steps' => $steps,
            'config_lines' => $lines,
        ]);
        $this->response
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('Content-Length', (string) strlen($html))
            ->withHeader('Connection', 'close');
        $this->response->html($html);
        unset($html);
        $this->finishResponse();
    }

    private function requireAdmin(): void
    {
        if (!$this->userSession->isAdmin()) {
            throw new AccessForbiddenException();
        }
    }

    private function postOnly(): bool
    {
        if ($this->request->isPost()) {
            return true;
        }
        $this->response->withHeader('Allow', 'POST');
        $this->response->text('Method Not Allowed', 405);

        return false;
    }

    private function render(string $template, array $params): void
    {
        $this->response->html($this->helper->layout->config($template, $params + ['title' => t('Settings').' &gt; Lifeboat']));
    }

    private function renderRestore(array $params = []): void
    {
        $userId = $this->userId();
        try {
            $imports = $this->importFiles();
        } catch (LifeboatException $e) {
            // M9, ruling R36: import/ cannot be made or listed (data/lifeboat/ not writable): say so, list the rest.
            $imports = [];
            $this->flash->failure(ErrorText::of($e));
        }
        $this->render('Lifeboat:restore', $params + [
            'web_restore' => $this->reauth()->webRestoreAllowed(),
            'archives' => $this->archives()->all(),
            'imports' => $imports,
            'upload_limit' => self::uploadLimit(),
            'mode' => $this->reauth()->mode($userId),
            'report' => null,
            'error' => null,
            'source' => '',
            'need_key' => false,
            'key_field' => null,
            'phrase' => self::CONFIRM_PHRASE,
            'can_finish_early' => $this->canFinishEarly(),
        ]);
    }

    /** @param array<string, mixed> $params error, details (ErrorText::details), form (MOVE_FIELDS), target (?{identity, engine}) */
    private function renderMove(array $params = []): void
    {
        $this->render('Lifeboat:move', $params + [
            'web_move' => $this->reauth()->webRestoreAllowed(),
            'can_finish_early' => $this->canFinishEarly(),
            'mode' => $this->reauth()->mode($this->userId()),
            'form' => [],
            'target' => null,
            'error' => null,
            'details' => [],
        ]);
    }

    /**
     * Ruling R46: the web move honours LIFEBOAT_WEB_RESTORE=false and needs a response that can finish early (R28).
     * True when it rendered the refusal (nothing was tried).
     */
    private function moveRefusedUpFront(): bool
    {
        if (!$this->reauth()->webRestoreAllowed()) {
            $this->renderMove(['error' => ErrorText::code('web_restore_disabled', ['op' => 'move'])]);

            return true;
        }
        if (!$this->canFinishEarly()) {
            $this->renderMove(['error' => self::moveNoEarlyResponse()]);

            return true;
        }

        return false;
    }

    /** @return array<string, string> the form's settings but the password (which is never sent back to the page) */
    private function moveForm(): array
    {
        $form = [];
        foreach (self::MOVE_FIELDS as $name) {
            $form[$name] = trim($this->rawString($name));
        }

        return $form;
    }

    /** The settings for MoveService: a SQLite target's name, or a server's connection with the password. */
    private function moveRaw(array $form): array
    {
        $raw = $form['driver'] === 'sqlite'
            ? ['driver' => 'sqlite', 'filename' => $form['filename']]
            : array_diff_key($form, ['filename' => true]) + ['password' => $this->rawString('password')];

        return array_filter($raw, fn (string $v) => $v !== '');
    }

    private function renderKey(string $mode, ?string $error = null, #[\SensitiveParameter] ?string $key = null): void
    {
        $this->render('Lifeboat:key', ['mode' => $mode, 'error' => $error, 'key' => $key]);
    }

    /** An archive id ("a<id>") or an import token ("i<64 hex>"); anything else, a name included, is null. */
    private function resolveSource(string $source): int|string|null
    {
        if (preg_match(self::ARCHIVE_REF, $source, $m)) {
            $id = (int) $m[1];

            return $this->archives()->get($id) !== null ? $id : null;
        }
        if (preg_match(self::IMPORT_TOKEN, $source, $m)) {
            try {
                $imports = $this->importFiles();
            } catch (LifeboatException) {
                return null;
            }
            foreach ($imports as $token => $file) {
                if (hash_equals($token, $m[1])) {
                    return $file['name'];
                }
            }
        }

        return null;
    }

    /**
     * The archive files in import/ (archive-name pattern, regular files, no symlinks), keyed by their token:
     * hash_hmac('sha256', name, HKDF(instance key, 'lifeboat import token')). Without an instance key yet (a fresh
     * install), a random secret kept in the session stands in, so the restore page never creates a key that
     * would open nothing.
     *
     * @return array<string, array{name: string, size: int, mtime: int}>
     * @throws LifeboatException archive_invalid {reason: io, where: lifeboat} when import/ cannot be made
     */
    private function importFiles(): array
    {
        $dir = realpath($this->paths()->import());
        if ($dir === false) {
            return [];
        }
        $secret = $this->tokenSecret();
        $out = [];
        foreach (scandir($dir) ?: [] as $name) {
            $path = $dir.'/'.$name;
            if (!preg_match(ArchiveModel::NAME_REGEX, $name) || is_link($path) || !is_file($path)) {
                continue;
            }
            $out[hash_hmac('sha256', $name, $secret)] = ['name' => $name, 'size' => (int) filesize($path), 'mtime' => (int) filemtime($path)];
        }
        uasort($out, fn ($a, $b) => $b['mtime'] <=> $a['mtime']);

        return $out;
    }

    private function tokenSecret(): string
    {
        $store = new KeyStore($this->paths()->root(), $this->container['lifeboatEnv']->envKey());
        if ($store->exists()) {
            try {
                return hash_hkdf('sha256', $store->instanceKey(), 32, 'lifeboat import token');
            } catch (LifeboatException) {
            }
        }
        if (!session_exists('lifeboat_import_secret')) {
            session_set('lifeboat_import_secret', bin2hex(random_bytes(32)));
        }

        return (string) session_get('lifeboat_import_secret');
    }

    /** The key the admin typed for this archive: a passphrase, or an instance key as 64 hex; null for neither. */
    private function keyFromForm(int|string $ref, #[\SensitiveParameter] string $passphrase, #[\SensitiveParameter] string $hex): ?Key
    {
        return $this->restoreService()->keyFrom($ref, $passphrase, $hex);
    }

    /** min(upload_max_filesize, post_max_size) in bytes; 0 means no limit is set. */
    public static function uploadLimit(): int
    {
        $limits = array_filter([self::iniBytes((string) ini_get('upload_max_filesize')), self::iniBytes((string) ini_get('post_max_size'))], fn ($v) => $v > 0);

        return $limits === [] ? 0 : min($limits);
    }

    private static function iniBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '') {
            return 0;
        }
        $n = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $n * 1024 ** 3,
            'm' => $n * 1024 ** 2,
            'k' => $n * 1024,
            default => $n,
        };
    }

    private function rawString(string $name): string
    {
        $value = $this->request->getRawValue($name);

        return is_string($value) ? $value : '';
    }

    private function postId(string $name): ?int
    {
        $value = $this->rawString($name);

        return preg_match('/^[1-9][0-9]{0,9}$/D', $value) ? (int) $value : null;
    }

    private function userId(): int
    {
        return (int) $this->userSession->getId();
    }

    /** Progress writes never fail the action they describe. */
    private function track(callable $write): void
    {
        try {
            $write($this->container['lifeboatProgress']);
        } catch (\Throwable) {
        }
    }

    private function safeLog(string $action, string $outcome, array $detail): void
    {
        $this->container['lifeboatLog']->addSafely($action, $outcome, $detail, $this->userId());
    }

    private function archives(): ArchiveModel
    {
        return $this->container['lifeboatArchives'];
    }

    private function paths(): Paths
    {
        return $this->container['lifeboatPaths'];
    }

    private function exposureCheck(): ExposureCheck
    {
        return $this->container['lifeboatExposure'];
    }

    private function reauth(): Reauth
    {
        return $this->container['lifeboatReauth'];
    }

    private function moveService(): MoveService
    {
        return $this->container['lifeboatMove'];
    }

    private function restoreService(): RestoreService
    {
        return $this->container['lifeboatRestore'];
    }
}
