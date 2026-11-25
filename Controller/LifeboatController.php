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
use Kanboard\Plugin\Lifeboat\Model\Paths;
use Kanboard\Plugin\Lifeboat\Model\Progress;
use Kanboard\Plugin\Lifeboat\Model\Reauth;
use Kanboard\Plugin\Lifeboat\Model\RestoreService;
use Kanboard\Plugin\Lifeboat\Model\RunLock;

/**
 * Settings → Lifeboat (spec: UI; Security rules): the Backups, Restore and Key tabs.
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
 * Errors are shown as ErrorText wording, never an exception's own message or context.
 */
class LifeboatController extends BaseController
{
    public const CONFIRM_PHRASE = 'RESTORE';
    public const RESTORE_STEPS = ['preflight', 'safety', 'lease', 'stage', 'copy', 'files', 'sessions'];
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

    public function create(): void
    {
        $this->requireAdmin();
        if (!$this->postOnly()) {
            return;
        }
        $this->checkCSRFForm();
        $passphrase = $this->rawString('passphrase');
        // Progress only once this run holds the run lock: a run that loses it never touches the other's (R29).
        $started = false;
        try {
            $this->container['lifeboatBackup']->create(
                // As the restore's safety backup does: no files directory yet means no attachments to include.
                $this->rawString('include_files') === '1' && is_dir($this->container['lifeboatEnv']->filesDir()),
                $passphrase === '' ? null : $passphrase,
                'manual',
                $this->userId(),
                function () use (&$started): void {
                    $started = true;
                    $this->track(fn (Progress $p) => $p->start('backup', ['backup']));
                },
            );
            unset($passphrase);
            $this->track(fn (Progress $p) => $p->finish('backup', 'done'));
            $this->flash->success(t('Backup created.'));
        } catch (\Throwable $e) {
            $message = ErrorText::of($e);
            if ($started) {
                $this->track(fn (Progress $p) => $p->finish('backup', 'failed', $message));
            }
            $this->flash->failure($message);
        }
        $this->response->redirect($this->helper->url->to('LifeboatController', 'backups', ['plugin' => 'Lifeboat']));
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

    public function delete(): void
    {
        $this->requireAdmin();
        if (!$this->postOnly()) {
            return;
        }
        $this->checkCSRFForm();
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
                $this->safeLog('delete', 'fail', ['archive' => $id, 'code' => $e instanceof LifeboatException ? $e->code() : 'error']);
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
                    $this->sendProgressPage($code);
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

    /** The CLI notice for a server that cannot finish a response early (ruling R28). */
    public static function noEarlyResponse(): string
    {
        return e('This web server cannot send the one-time unlock code before the restore starts copying, so restore from the web is not available here. Restore from the command line: ./cli lifeboat:restore');
    }

    protected function isUploadedFile(string $path): bool
    {
        return is_uploaded_file($path);
    }

    // --- Helpers ---------------------------------------------------------------------------------------------

    private function sendProgressPage(#[\SensitiveParameter] string $code): void
    {
        $html = $this->helper->layout->config('Lifeboat:progress', [
            'title' => t('Settings').' &gt; Lifeboat &gt; '.t('Restore'),
            'code' => $code,
            'steps' => self::RESTORE_STEPS,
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
        try {
            $this->container['lifeboatLog']->add($action, $outcome, $detail, $this->userId());
        } catch (\Throwable) {
            try {
                $this->logger->error('Lifeboat: cannot write the log row for '.$action.' '.$outcome);
            } catch (\Throwable) {
            }
        }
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

    private function restoreService(): RestoreService
    {
        return $this->container['lifeboatRestore'];
    }
}
