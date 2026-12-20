<?php
require_once __DIR__.'/support/LifeboatControllerCase.php';

use Kanboard\Plugin\Lifeboat\Controller\LifeboatStatusController;
use Kanboard\Plugin\Lifeboat\Core\Crypto\KeyStore;
use Kanboard\Plugin\Lifeboat\Model\Progress;
use Kanboard\Plugin\Lifeboat\Model\BackupService;
use Kanboard\Plugin\Lifeboat\Model\RunLock;

/** Settings → Lifeboat → Backups and Key (spec: UI; Encryption layer → instance key). */
class BackupsUiTest extends LifeboatControllerCase
{
    private const AJAX = ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];
    public function testSidebarLinksToLifeboat(): void
    {
        $html = $this->container['template']->render('Lifeboat:config/sidebar', []);
        $this->assertStringContainsString('Lifeboat', $html);
        $this->assertStringContainsString('controller=LifeboatController', $html);
        foreach (['backups', 'restore', 'move', 'key'] as $action) {
            $this->assertStringContainsString('action='.$action.'&amp;plugin=Lifeboat', $html);
        }
        $this->assertSame([['template' => 'Lifeboat:config/sidebar']], $this->container['hook']->getListeners('template:config:sidebar'));
    }

    public function testBackupsTabListsArchivesWithTheWarning(): void
    {
        $id = $this->backup();
        $row = $this->container['lifeboatArchives']->get($id);

        [$status, , $out] = $this->ui('backups');

        $this->assertSame(200, $status);
        $this->assertStringContainsString($row['filename'], $out);
        $this->assertStringContainsString('contains password hashes, 2FA secrets and API tokens', $out);
        // The download link carries the id and a token, never a path.
        $this->assertMatchesRegularExpression('/action=download&amp;plugin=Lifeboat&amp;id='.$id.'&amp;csrf_token=[0-9a-f]+/', $out);
        $this->assertStringNotContainsString($this->root, $out, 'no filesystem path on the page');
        $this->assertStringContainsString('plugins/Lifeboat/Assets/js/lifeboat.js', $out);
        foreach (['waiting', 'stopped', 'gone'] as $key) {
            $this->assertStringContainsString('data-msg-'.$key.'="', $out, 'the page words every way a backup can end');
        }
        // lifeboat.js polls the URL on the step list itself. On the form it polled "null" and every backup ended with
        // "lost contact".
        $this->assertMatchesRegularExpression('/<ol class="lifeboat-steps"[^>]*\sdata-status-url="[^"]*(lifeboat\/status|LifeboatStatusController[^"]*action=status)[^"]*"/', $out);
        $this->assertStringNotContainsString('<script>', $out, 'no inline script (CSP)');
        $this->assertDoesNotMatchRegularExpression('/\son[a-z]+="/i', $out, 'no inline handlers (CSP)');
        // Form helpers pair labels with controls.
        preg_match_all('/<label for="([^"]+)"/', $out, $labels);
        foreach ($labels[1] as $for) {
            $this->assertStringContainsString('id="'.$for.'"', $out, "label for=$for has its control");
        }
    }

    /**
     * 0.3.4: a running backup shows a spinner and its current step beside the button (a live region), not a one-item
     * step list under the form. The list stays hidden: lifeboat.js reads its status URL, wording and step labels.
     */
    public function testCreateShowsTheRunBesideTheButton(): void
    {
        [, , $out] = $this->ui('backups');

        $this->assertMatchesRegularExpression(
            '#<div class="form-actions">\s*<button type="submit" class="btn btn-blue">[^<]*</button>\s*'
            .'<span class="lifeboat-status" role="status" aria-live="polite" hidden>\s*'
            .'<i class="fa fa-spinner fa-pulse" aria-hidden="true"></i>\s*<span class="lifeboat-status-text"></span>\s*</span>\s*</div>#',
            $out,
        );
        $this->assertMatchesRegularExpression('/<ol class="lifeboat-steps" hidden/', $out);
        // A label for every step a backup can report, in its order: the status line shows the current one.
        preg_match_all('/<li data-step="([a-z_]+)">[^<]+<\/li>/', $out, $steps);
        $this->assertSame(BackupService::steps(true), $steps[1]);
        $this->assertStringContainsString('lifeboat-status', file_get_contents(__DIR__.'/../Assets/js/lifeboat.js'));
    }

    public function testCreateMakesABackupAndRedirects(): void
    {
        // A server that cannot finish a response early (mod_php) runs the backup inside the request, as before.
        LifeboatTestController::$canFinishEarly = false;
        [$status, $response] = $this->ui('create', [], ['csrf_token' => $this->csrf(), 'include_files' => '0']);

        $this->assertSame(1, count($this->archiveRows()));
        $this->assertSame('manual', $this->archiveRows()[0]['kind']);
        $this->assertSame($this->adminId, (int) $this->archiveRows()[0]['created_by']);
        $this->assertStringContainsString('action=backups', $response->headers()['Location']);
        $this->assertNotEmpty($this->flash()['success'] ?? null);
        $progress = $this->container['lifeboatProgress']->read('backup');
        $this->assertSame('done', $progress['state']);
        $this->assertSame(['prepare', 'database', 'encrypt', 'store'], $progress['steps'], 'no attachments: no files step');
        $this->assertSame('store', $progress['current']);
    }

    /**
     * 0.3.2: a host cuts a long request (nginx 60 s, Cloudflare 100 s) and the page used to reload with no word. The
     * web backup now answers once it holds the run lock, with the session already closed (a stale session written
     * at the end would drop the newer page's CSRF tokens), and carries on; the page follows the progress.
     */
    public function testCreateAnswersEarlyAndCarriesOn(): void
    {
        LifeboatTestController::$onFinish = fn () => [
            'state' => $this->container['lifeboatProgress']->read('backup')['state'] ?? null,
            'rows' => count($this->archiveRows()),
            'closed' => LifeboatTestController::$closedSessions,
        ];
        [$status, $response] = $this->ui('create', [], ['csrf_token' => $this->csrf(), 'include_files' => '0'], [], self::AJAX);

        $this->assertSame([['state' => 'running', 'rows' => 0, 'closed' => 1]], LifeboatTestController::$finished);
        $this->assertSame(202, $status);
        $this->assertSame('1', $response->headers()['X-Lifeboat-Running'] ?? null);
        $this->assertSame(1, $response->sends, 'nothing is sent after the early response');
        $this->assertCount(1, $this->archiveRows());
        $this->assertSame('done', $this->container['lifeboatProgress']->read('backup')['state']);
        $this->assertSame([], $this->flash(), 'no flash once the session is closed');
    }

    /** After the early answer a failure has only the progress file to go to: the page shows its worded message. */
    public function testFailureAfterTheEarlyAnswerIsInTheProgress(): void
    {
        unset($this->container['lifeboatBackup']);
        $this->container['lifeboatBackup'] = new BackupService(
            $this->container,
            static fn () => static fn () => throw new \RuntimeException('write failed'),
            static fn () => 0,
        );
        [$status] = $this->ui('create', [], ['csrf_token' => $this->csrf(), 'include_files' => '0'], [], self::AJAX);

        $this->assertSame(202, $status);
        $this->assertCount(1, LifeboatTestController::$finished);
        $progress = $this->container['lifeboatProgress']->read('backup');
        $this->assertSame('failed', $progress['state']);
        $this->assertNotSame('', (string) ($progress['message'] ?? ''));
        $this->assertSame([], $this->archiveRows());
        $this->assertSame([], $this->flash());
    }

    /** A form posted without the script: a redirect to the Backups tab saying the backup runs on. */
    public function testCreateWithoutScriptRedirectsWhileTheBackupRuns(): void
    {
        LifeboatTestController::$onFinish = fn () => $this->flash();
        [, $response] = $this->ui('create', [], ['csrf_token' => $this->csrf(), 'include_files' => '0']);

        $this->assertStringContainsString('action=backups', $response->headers()['Location']);
        $this->assertStringContainsString('Refresh this page', (string) (LifeboatTestController::$finished[0]['success'] ?? ''));
        $this->assertSame(1, $response->sends);
        $this->assertCount(1, $this->archiveRows());
    }

    /** A refusal before the run lock (another run holds it) still answers at once with its flash. */
    public function testRefusalBeforeTheLockIsNotAnsweredEarly(): void
    {
        $lock = RunLock::acquire($this->container['lifeboatPaths']->runLock(), 'test');
        try {
            [$status, $response] = $this->ui('create', [], ['csrf_token' => $this->csrf(), 'include_files' => '0'], [], self::AJAX);
        } finally {
            RunLock::release($lock);
        }
        $this->assertSame([], LifeboatTestController::$finished);
        $this->assertSame(0, LifeboatTestController::$closedSessions);
        $this->assertNotEmpty($this->flash()['failure'] ?? null);
        $this->assertNotEmpty($response->headers()['X-Ajax-Redirect'] ?? null);
        $this->assertNull($response->headers()['X-Lifeboat-Running'] ?? null);
    }

    public function testCreateWithoutAFilesDirectoryBacksUpTheDatabase(): void
    {
        $this->container['lifeboatEnv']->files = $this->base.'/missing';
        $this->ui('create', [], ['csrf_token' => $this->csrf(), 'include_files' => '1']);
        $this->assertCount(1, $this->archiveRows());
        $this->assertSame(0, (int) $this->archiveRows()[0]['includes_files']);
    }

    public function testCreateWithAPassphraseMakesAPortableArchive(): void
    {
        $this->ui('create', [], ['csrf_token' => $this->csrf(), 'include_files' => '0', 'passphrase' => 'portable pass']);
        $this->assertSame('passphrase', $this->archiveRows()[0]['key_kind']);
        $this->assertStringNotContainsString('portable pass', json_encode($this->logRows()).json_encode($this->filesUnderRoot()));
    }

    public function testCreateFailureShowsTheCodeWordingOnly(): void
    {
        // Another run holds the run lock: lease_held.
        $lock = RunLock::acquire($this->container['lifeboatPaths']->runLock(), 'test');
        try {
            [, $response] = $this->ui('create', [], ['csrf_token' => $this->csrf(), 'include_files' => '1']);
        } finally {
            RunLock::release($lock);
        }

        $this->assertSame([], $this->archiveRows());
        $failure = (string) ($this->flash()['failure'] ?? '');
        $this->assertNotSame('', $failure);
        $this->assertStringNotContainsString('lease_held', $failure);
        $this->assertStringNotContainsString($this->base, $failure);
        $this->assertStringContainsString('action=backups', $response->headers()['Location']);
        $this->assertNull($this->container['lifeboatProgress']->read('backup'), 'a run that lost the lock writes no progress (R29)');
    }

    /** Ruling R36: data/lifeboat/ cannot be created: a worded flash naming it, never Kanboard's internal error. */
    public function testUnwritableLifeboatDirectoryIsWorded(): void
    {
        self::rmTree($this->root);
        file_put_contents($this->root, 'a file where data/lifeboat/ should be');

        $this->ui('create', [], ['csrf_token' => $this->csrf(), 'include_files' => '0']);

        $failure = (string) ($this->flash()['failure'] ?? '');
        $this->assertStringContainsString('data/lifeboat/', $failure);
        $this->assertStringNotContainsString($this->base, $failure);
        $this->assertSame([], $this->archiveRows());
    }

    /** Ruling R19: files the export skipped (executable names) are shown, not lost silently. */
    public function testSkippedFilesAreShown(): void
    {
        $files = $this->base.'/files';
        mkdir($files.'/tasks', 0755, true);
        file_put_contents($files.'/.htaccess', 'Deny from all');
        file_put_contents($files.'/tasks/aaaa', 'attachment');
        $this->container['lifeboatEnv']->files = $files;
        $this->backup(true);

        [, , $out] = $this->ui('backups');
        $this->assertStringContainsString('lifeboat-skipped', $out);
        $this->assertStringContainsString('.htaccess', $out);
    }

    public function testDeleteRefusesWithoutConfirmation(): void
    {
        $id = $this->backup();
        $path = $this->container['lifeboatArchives']->pathOf($id);

        [$status] = $this->ui('delete', ['id' => $id, 'confirmed' => '1']);
        $this->assertSame(405, $status);
        [$status] = $this->ui('delete', [], ['csrf_token' => $this->csrf(), 'id' => (string) $id]);
        $this->assertSame(400, $status);
        $this->assertCount(1, $this->archiveRows());
        $this->assertFileExists($path);
    }

    public function testDeleteOpensAnArchiveConfirmationForm(): void
    {
        $id = $this->backup();
        [, , $backups] = $this->ui('backups');
        $this->assertMatchesRegularExpression('/<a href="[^"]*action=confirmDelete[^"]*id='.$id.'" class="js-modal-confirm"/', $backups);

        [$status, , $out] = $this->ui('confirmDelete', ['id' => $id]);
        $this->assertSame(200, $status);
        $this->assertStringContainsString($this->archiveRows()[0]['filename'], $out);
        $this->assertStringContainsString('action=delete&amp;plugin=Lifeboat', $out);
        $this->assertStringContainsString('method="post"', $out);
        $this->assertStringContainsString('name="csrf_token"', $out);
        $this->assertStringContainsString('name="id" value="'.$id.'"', $out);
        $this->assertStringContainsString('name="confirmed" value="1"', $out);
        $this->assertCount(1, $this->archiveRows());
        $this->assertSame(404, $this->ui('confirmDelete', ['id' => 999])[0]);
        $this->loginAs($this->userId);
        $this->assertSame(403, $this->ui('confirmDelete', ['id' => $id])[0]);
    }

    public function testNoClientSideConfirm(): void
    {
        $templates = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../Template'));
        foreach ($templates as $template) {
            if ($template->getExtension() === 'php') {
                $this->assertStringNotContainsString('data-lifeboat-confirm', file_get_contents($template->getPathname()));
            }
        }
        $this->assertStringNotContainsString('window.confirm', file_get_contents(__DIR__.'/../Assets/js/lifeboat.js'));
    }

    public function testDeleteRemovesTheArchive(): void
    {
        $id = $this->backup();
        $path = $this->container['lifeboatArchives']->pathOf($id);

        [, $response] = $this->ui('delete', [], ['csrf_token' => $this->csrf(), 'id' => (string) $id, 'confirmed' => '1']);

        $this->assertSame([], $this->archiveRows());
        $this->assertFileDoesNotExist($path);
        $this->assertStringContainsString('action=backups', $response->headers()['Location']);
        $rows = $this->logRows();
        $this->assertSame(['delete', 'ok'], [end($rows)['action'], end($rows)['outcome']]);

        // An unknown id deletes nothing and says so.
        $this->ui('delete', [], ['csrf_token' => $this->csrf(), 'id' => '999', 'confirmed' => '1']);
        $this->assertNotEmpty($this->flash()['failure'] ?? null);
    }

    public function testStatusCarriesTheProgress(): void
    {
        $this->container['lifeboatProgress']->start('backup', ['backup']);
        [$status, , $out] = $this->call(LifeboatStatusController::class, 'status');
        $this->assertSame(200, $status);
        $body = json_decode($out, true);
        $this->assertFalse($body['held']);
        $this->assertSame('running', $body['progress']['backup']['state']);
        $this->assertNull($body['progress']['restore']);
    }

    public function testProgressFilesArePrivateAndHoldNoPaths(): void
    {
        $p = $this->container['lifeboatProgress'];
        $p->start('restore', ['preflight', 'safety']);
        $p->step('restore', 'safety');
        $p->finish('restore', 'failed', 'Nope.', ['lease' => 'held', 'database' => 'restored', 'path' => '/etc/passwd']);

        $file = $this->root.'/progress/restore.json';
        $this->assertSame('0600', sprintf('%04o', fileperms($file) & 0777));
        $this->assertSame('0700', sprintf('%04o', fileperms(dirname($file)) & 0777));
        $data = $p->read('restore');
        $this->assertSame('safety', $data['current']);
        $this->assertSame(['lease' => 'held', 'database' => 'restored'], $data['detail'], 'only the known detail keys');
        $this->assertSame([], glob($this->root.'/progress/*.tmp') ?: []);

        $this->expectException(\InvalidArgumentException::class);
        $p->start('../../config', ['x']);
    }

    public function testKeyPageNeedsReauth(): void
    {
        // GET: the re-auth form only.
        [$status, , $out] = $this->ui('key');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('name="secret"', $out);
        $this->assertStringNotContainsString($this->instanceKeyHex(), $out);

        // A wrong password: one message, no key.
        [, , $out] = $this->ui('key', [], ['csrf_token' => $this->csrf(), 'secret' => 'wrong']);
        $this->assertStringNotContainsString($this->instanceKeyHex(), $out);
        $this->assertStringContainsString('could not be confirmed', $out);
        $this->assertStringNotContainsString('wrong', strip_tags(preg_replace('/<input[^>]*>/', '', $out)), 'never the raw reason');

        // The right password: the key, once, with the warning; logged without the key.
        [$status, $response, $out] = $this->ui('key', [], ['csrf_token' => $this->csrf(), 'secret' => self::PASSWORD]);
        $key = (new KeyStore($this->root, null))->display();
        $this->assertSame(200, $status);
        $this->assertStringContainsString($key, $out);
        $this->assertStringContainsString('save this or your backups cannot be restored anywhere else', $out);
        $this->assertSame('no-store', $response->headers()['Cache-Control']);
        $rows = array_values(array_filter($this->logRows(), fn ($r) => $r['action'] === 'key'));
        $this->assertCount(1, $rows);
        $this->assertSame('ok', $rows[0]['outcome']);
        $this->assertStringNotContainsString($key, json_encode($this->logRows()).json_encode($this->log->lines));
        $this->assertContains([\Psr\Log\LogLevel::INFO, 'Lifeboat: key ok'], $this->log->lines);
    }

    public function testKeyPageIsCliOnlyWithoutAReauthMethod(): void
    {
        $this->container['db']->table('users')->eq('id', $this->adminId)->update(['is_ldap_user' => 1, 'password' => '']);
        [, , $out] = $this->ui('key');
        $this->assertStringNotContainsString('name="secret"', $out);
        $this->assertStringContainsString('command line', $out);
        [, , $out] = $this->ui('key', [], ['csrf_token' => $this->csrf(), 'secret' => self::PASSWORD]);
        $this->assertStringNotContainsString($this->instanceKeyHex(), $out);
    }

    public function testThrottledReauthSaysTryLater(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->ui('key', [], ['csrf_token' => $this->csrf(), 'secret' => 'wrong '.$i]);
        }
        [, , $out] = $this->ui('key', [], ['csrf_token' => $this->csrf(), 'secret' => self::PASSWORD]);
        $this->assertStringNotContainsString($this->instanceKeyHex(), $out);
        $this->assertStringContainsString('15 minutes', $out);
    }

    public function testProgressOpsAreFixed(): void
    {
        $this->assertSame(['backup', 'restore', 'move', 'check'], Progress::OPS);
        // A move's failure keeps its target state (Task 19), and nothing but the known keys and plain tokens.
        $progress = $this->container['lifeboatProgress'];
        $progress->start('move', ['target']);
        $progress->finish('move', 'failed', 'worded', ['target' => 'left_as_is', 'host' => 'db.example.test', 'lease' => 'db.example.test']);
        $this->assertSame(['target' => 'left_as_is'], $progress->read('move')['detail']);
    }

    /** Ruling R29: status says whether a run holds run.lock, so the page can tell a dead run from a slow one. */
    public function testStatusReportsWhetherARunIsAlive(): void
    {
        [, , $out] = $this->call(LifeboatStatusController::class, 'status');
        $this->assertFalse(json_decode($out, true)['run_active']);
        $lock = RunLock::acquire($this->container['lifeboatPaths']->runLock(), 'restore');
        try {
            [, , $out] = $this->call(LifeboatStatusController::class, 'status');
            $this->assertTrue(json_decode($out, true)['run_active']);
        } finally {
            RunLock::release($lock);
        }
    }

    /** Ruling R29: a create that cannot take the run lock leaves the running backup's progress alone. */
    public function testConcurrentCreateLeavesTheOtherRunsProgress(): void
    {
        $progress = $this->container['lifeboatProgress'];
        $lock = RunLock::acquire($this->container['lifeboatPaths']->runLock(), 'backup');
        try {
            $this->ui('create', [], ['csrf_token' => $this->csrf(), 'include_files' => '0']);
            $this->assertNull($progress->read('backup'), 'nothing written on contention');
            $this->assertNotEmpty($this->flash()['failure'] ?? null);

            $progress->start('backup', ['backup']);
            $before = $progress->read('backup');
            $this->ui('create', [], ['csrf_token' => $this->csrf(), 'include_files' => '0']);
            $this->assertSame($before, $progress->read('backup'));
        } finally {
            RunLock::release($lock);
        }
    }

    /** Progress text is plain text for textContent: no HTML entities (Kanboard's t() escapes). */
    public function testProgressMessageHasNoEntities(): void
    {
        unset($this->container['lifeboatBackup']);
        $this->container['lifeboatBackup'] = new BackupService(
            $this->container,
            static fn () => static fn () => throw new \RuntimeException('write failed'),
            static fn () => 0,
        );
        $this->ui('create', [], ['csrf_token' => $this->csrf(), 'include_files' => '0']);
        $progress = $this->container['lifeboatProgress']->read('backup');
        $this->assertSame('failed', $progress['state']);
        $this->assertStringContainsString("Lifeboat's", $progress['message']);
        [, , $out] = $this->call(LifeboatStatusController::class, 'status');
        $this->assertStringNotContainsString('&#039;', $out);
        $this->assertStringNotContainsString('&amp;', $out);
    }

    // Plan refactor 8. Kills: the web quietly making a database-only backup while the database names attachments whose
    // directory is gone.
    public function testCreateRefusesWhenReferencedAttachmentsAreGone(): void
    {
        $this->container['lifeboatEnv']->files = $this->base.'/gone';
        $this->container['projectModel']->create(['name' => 'P']);
        $this->container['taskCreationModel']->create(['title' => 'T', 'project_id' => 1]);
        $this->assertTrue($this->container['db']->table('task_has_files')->insert(['name' => 'a.txt', 'path' => 'tasks/1/x', 'task_id' => 1]));
        $this->ui('create', [], ['csrf_token' => $this->csrf(), 'include_files' => '1']);
        $this->assertSame([], $this->archiveRows());
        $this->assertStringContainsString('attachments directory', json_encode($this->flash()));
        $this->ui('create', [], ['csrf_token' => $this->csrf()]);
        $this->assertCount(1, $this->archiveRows(), 'a database-only backup is still there for the asking');
    }

    // Kills: a progress read that creates or chmods directories (the MCP reads must write nothing).
    public function testReadingProgressCreatesNothing(): void
    {
        $this->assertSame(array_fill_keys(Progress::OPS, null), $this->container['lifeboatProgress']->all());
        $this->assertFileDoesNotExist($this->root);
    }

    // Kills: a result field written without its allow-list (a worded code, a path) or lost on the way to disk.
    public function testProgressKeepsTheRunIdAndItsResult(): void
    {
        $progress = $this->container['lifeboatProgress'];
        $progress->start('check', ['check'], '0123456789abcdef');
        $this->assertSame('0123456789abcdef', $progress->read('check')['run_id']);
        $progress->finish('check', 'failed', result: ['code' => 'disk_space', 'backup_id' => 7, 'report' => ['restorable' => false], 'path' => '/srv/secret']);
        $data = $progress->read('check');
        $this->assertSame(['disk_space', 7, ['restorable' => false]], [$data['code'], $data['backup_id'], $data['report']]);
        $this->assertArrayNotHasKey('path', $data);
        $progress->finish('check', 'failed', result: ['code' => 'No such file: /srv/x']);
        $this->assertStringNotContainsString('/srv/x', (string) file_get_contents($this->root.'/progress/check.json'));
        $this->expectException(\InvalidArgumentException::class);
        $progress->start('check', ['check'], '../../etc');
    }
}
