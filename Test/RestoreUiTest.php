<?php
require_once __DIR__.'/support/LifeboatControllerCase.php';

use Kanboard\Plugin\Lifeboat\Core\Crypto\KeyStore;
use Kanboard\Plugin\Lifeboat\Model\ArchiveModel;
use Kanboard\Plugin\Lifeboat\Controller\LifeboatController;
use Kanboard\Plugin\Lifeboat\Model\Lease;
use Kanboard\Plugin\Lifeboat\Model\RunLock;

/**
 * Settings → Lifeboat → Restore (spec: Flows → Restore; Decisions 2, 16, 17; rulings R5, R23, R27): upload,
 * import tokens, pre-flight, and the run, whose one-time unlock code reaches the browser before the copy and is
 * never written anywhere.
 */
class RestoreUiTest extends LifeboatControllerCase
{
    private const CODE = '/<code class="lifeboat-code"[^>]*>([0-9A-Z]{20})<\/code>/';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(1, $this->container['projectModel']->create(['name' => 'Lifeboat UI test']));
        $this->assertSame(1, $this->container['taskCreationModel']->create(['title' => 'archived title', 'project_id' => 1]));
    }

    private function title(): string
    {
        return (string) $this->container['db']->table('tasks')->eq('id', 1)->findOneColumn('title');
    }

    private function setTitle(string $title): void
    {
        $this->container['db']->table('tasks')->eq('id', 1)->update(['title' => $title]);
    }

    private function run_(array $post): array
    {
        return $this->ui('run', [], $post + ['csrf_token' => $this->csrf()]);
    }

    private function upload(string $bytes, string $name = 'mine.lbx', bool $uploaded = true): array
    {
        $tmp = $this->base.'/upload-'.bin2hex(random_bytes(4));
        file_put_contents($tmp, $bytes);
        if ($uploaded) {
            LifeboatTestController::$uploaded[$tmp] = true;
        }

        return $this->ui('upload', [], ['csrf_token' => $this->csrf()], ['archive' => [
            'name' => $name, 'type' => 'application/octet-stream', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes),
        ]]);
    }

    private function importNames(): array
    {
        return self::names($this->root.'/import');
    }

    /** The token the restore page offers for each file in import/. */
    private function importTokens(): array
    {
        [, , $out] = $this->ui('restore');
        preg_match_all('/value="i([0-9a-f]{64})"/', $out, $m);

        return $m[1];
    }

    public function testRestorePageShowsTheUploadLimitAndSources(): void
    {
        $id = $this->backup();
        [$status, , $out] = $this->ui('restore');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('enctype="multipart/form-data"', $out);
        $this->assertStringContainsString('value="a'.$id.'"', $out);
        $this->assertStringContainsString('lifeboat-upload-limit', $out);
    }

    /** M9, ruling R36: import/ cannot be listed (data/lifeboat/ unwritable): the page renders with a worded flash. */
    public function testRestorePageSurvivesAnUnwritableLifeboatDirectory(): void
    {
        $id = $this->backup();
        self::rmTree($this->root);
        file_put_contents($this->root, 'a file where data/lifeboat/ should be');

        [$status, , $out] = $this->ui('restore');

        $this->assertSame(200, $status);
        $this->assertStringContainsString('value="a'.$id.'"', $out, 'the archive list still shows');
        $failure = (string) ($this->flash()['failure'] ?? '');
        $this->assertStringContainsString('data/lifeboat/', $failure);
        $this->assertStringNotContainsString($this->base, $failure.$out);
    }

    public function testUploadRefusesAnUnencryptedFile(): void
    {
        [, $response] = $this->upload("PK\x03\x04 a plain zip");
        $this->assertSame([], $this->importNames(), 'refused before it is stored');
        $this->assertStringContainsString('unencrypted', strtolower((string) ($this->flash()['failure'] ?? '')));
        $this->assertStringContainsString('action=restore', $response->headers()['Location']);
        $rows = $this->logRows();
        $this->assertSame(['upload', 'fail', ['code' => 'unencrypted_untrusted']], [end($rows)['action'], end($rows)['outcome'], json_decode(end($rows)['detail'], true)]);
    }

    public function testUploadStoresUnderAGeneratedName(): void
    {
        $this->upload('LBX1'.random_bytes(64), '../../evil.php');
        $names = $this->importNames();
        $this->assertCount(1, $names);
        $this->assertMatchesRegularExpression(ArchiveModel::NAME_REGEX, $names[0]);
        $this->assertSame('0600', sprintf('%04o', fileperms($this->root.'/import/'.$names[0]) & 0777));
        $this->assertNotEmpty($this->flash()['success'] ?? null);

        // Not an uploaded file (is_uploaded_file false): refused, nothing stored.
        $this->upload('LBX1'.random_bytes(8), 'x.lbx', false);
        $this->assertCount(1, $this->importNames());
    }

    public function testImportIsAddressedByTokenOnly(): void
    {
        $id = $this->backup();
        $name = $this->container['lifeboatArchives']->get($id)['filename'];
        mkdir($this->root.'/import', 0700, true);
        copy($this->container['lifeboatArchives']->pathOf($id), $this->root.'/import/'.$name);
        $tokens = $this->importTokens();
        $this->assertCount(1, $tokens);
        $subkey = hash_hkdf('sha256', (new KeyStore($this->root, null))->instanceKey(), 32, 'lifeboat import token');
        $this->assertSame(hash_hmac('sha256', $name, $subkey), $tokens[0], 'HMAC of the name under an HKDF subkey of the instance key');

        [$status, , $out] = $this->ui('preflight', [], ['csrf_token' => $this->csrf(), 'source' => 'i'.$tokens[0]]);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('name="confirm"', $out, 'the pre-flight passed and offers the run form');

        foreach (['i'.$name, $name, 'i../'.$name, 'i'.str_repeat('0', 64), 'a0', 'a'.$id.'x', ''] as $bad) {
            [, , $out] = $this->ui('preflight', [], ['csrf_token' => $this->csrf(), 'source' => $bad]);
            $this->assertStringNotContainsString('name="confirm"', $out, "source '$bad'");
            $this->assertStringContainsString('Pick an archive', $out, "source '$bad'");
        }
    }

    /** Ruling R35: archive columns the target lacks are shown before the admin confirms. */
    public function testPreflightShowsDroppedColumns(): void
    {
        $pdo = $this->container['db']->getConnection();
        $pdo->exec('ALTER TABLE tasks ADD COLUMN lb_old_col TEXT');
        $id = $this->backup();
        $pdo->exec('ALTER TABLE tasks DROP COLUMN lb_old_col');

        [, , $out] = $this->ui('preflight', [], ['csrf_token' => $this->csrf(), 'source' => 'a'.$id]);

        $this->assertStringContainsString('lifeboat-dropped-columns', $out);
        $this->assertStringContainsString('tasks: lb_old_col', $out);
        $this->assertStringContainsString('name="confirm"', $out, 'shown, not blocking (ack gate is v1.0.0)');
    }

    public function testPreflightListsValueFindingsWithoutTheValue(): void
    {
        // A SQLite archive into a Postgres Kanboard: a NUL byte in a title is named by table, column and id.
        $this->container['db']->getConnection()->prepare('UPDATE tasks SET title = ? WHERE id = 1')->execute(["nul\0leaked"]);
        $id = $this->backup();
        $this->container['lifeboatEnv']->driverName = 'postgres';

        [, , $out] = $this->ui('preflight', [], ['csrf_token' => $this->csrf(), 'source' => 'a'.$id]);

        $this->assertStringContainsString('lifeboat-findings', $out);
        $this->assertStringContainsString('tasks.title, row id 1', $out);
        $this->assertStringContainsString('No text value holds a NUL byte', $out);
        $this->assertStringNotContainsString('leaked', $out);
        $this->assertStringContainsString('cannot be restored here', $out);
        $this->assertStringNotContainsString('name="confirm"', $out);
    }

    public function testPreflightListsSinglePrecisionColumns(): void
    {
        $report = new \Kanboard\Plugin\Lifeboat\Model\PreflightReport([], [], ['admin'], [], [], false, ['users' => ['is_admin']],
            ['archive_id' => str_repeat('a', 32), 'created_at' => 1795000000, 'kanboard_version' => '1.2.47', 'source_engine' => 'sqlite', 'includes_files' => false, 'files' => 0],
            ['tasks' => ['time_estimated', 'time_spent']]);

        $out = $this->container['template']->render('Lifeboat:restore', [
            'web_restore' => true, 'archives' => [], 'imports' => [], 'upload_limit' => 1, 'mode' => 'password', 'report' => $report,
            'error' => null, 'source' => 'a1', 'need_key' => false, 'key_field' => null, 'phrase' => 'RESTORE', 'can_finish_early' => true,
        ]);

        $this->assertStringContainsString('lifeboat-single-columns', $out);
        $this->assertStringContainsString('tasks: time_estimated, time_spent', $out);
        $this->assertStringContainsString('users: is_admin', $out);
    }

    public function testPreflightShowsTheChecklistAndTheWarning(): void
    {
        $id = $this->backup();
        [$status, , $out] = $this->ui('preflight', [], ['csrf_token' => $this->csrf(), 'source' => 'a'.$id]);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('lb-admin', $out, 'the archive admins are listed');
        $this->assertStringContainsString('full control', $out);
        $this->assertMatchesRegularExpression('/<input[^>]*name="confirm"[^>]*data-slot="typed-confirm"/', $out);
        $this->assertStringContainsString('name="confirm"', $out);
        $this->assertStringContainsString('name="secret"', $out);
        $this->assertStringContainsString('RESTORE', $out);
        $this->assertFalse($this->container['lifeboatLease']->held());
        $this->assertSame('archived title', $this->title());
    }

    public function testPreflightAsksForAPassphrase(): void
    {
        $id = $this->backup(false, 'portable pass');
        [, , $out] = $this->ui('preflight', [], ['csrf_token' => $this->csrf(), 'source' => 'a'.$id]);
        $this->assertStringNotContainsString('name="confirm"', $out);
        $this->assertStringContainsString('name="passphrase"', $out);
        $this->assertStringNotContainsString('key_missing', $out);

        [, , $out] = $this->ui('preflight', [], ['csrf_token' => $this->csrf(), 'source' => 'a'.$id, 'passphrase' => 'portable pass']);
        $this->assertStringContainsString('name="confirm"', $out);
        $this->assertStringNotContainsString('portable pass', $out, 'the passphrase is never echoed back');
    }

    public function testRunShowsTheUnlockCodeBeforeTheCopyAndStoresItNowhere(): void
    {
        $id = $this->backup();
        $this->setTitle('changed title');
        LifeboatTestController::$onFinish = fn () => [
            'held' => $this->container['lifeboatLease']->held(),
            'title' => $this->title(),
            'body' => $this->container['response']->body(),
        ];

        [$status, $response, $out] = $this->run_(['source' => 'a'.$id, 'confirm' => 'RESTORE', 'secret' => self::PASSWORD]);

        // The code reached the browser while the lease was held and before any row was copied.
        $this->assertCount(1, LifeboatTestController::$finished, 'the response was finished once, early');
        $early = LifeboatTestController::$finished[0];
        $this->assertTrue($early['held']);
        $this->assertSame('changed title', $early['title']);
        $this->assertMatchesRegularExpression(self::CODE, $early['body']);
        preg_match(self::CODE, $early['body'], $m);
        $code = $m[1];
        $this->assertSame(1, $response->sends, 'nothing is sent after the early response');
        $this->assertStringContainsString('Do not reload this page', $early['body']);
        $this->assertSame('no-store', $response->headers()['Cache-Control']);
        $this->assertStringContainsString('data-status-url=', $out);

        // Then the restore finished.
        $this->assertSame('archived title', $this->title());
        $this->assertFalse($this->container['lifeboatLease']->held());
        $progress = $this->container['lifeboatProgress']->read('restore');
        $this->assertSame('done', $progress['state']);

        // The code is in no file, log row or system log line.
        foreach ($this->filesUnderRoot() as $file) {
            $this->assertStringNotContainsString($code, (string) file_get_contents($file), substr($file, strlen($this->root)));
        }
        $this->assertStringNotContainsString($code, json_encode($this->logRows()).json_encode($this->log->lines));
        $this->assertStringNotContainsString($code, json_encode($_SESSION), 'not in the session either');
    }

    public function testFailureAfterTheCodeGoesToTheProgressFile(): void
    {
        $id = $this->backup();
        $this->setTitle('changed title');
        $this->container['db']->getConnection()->exec("CREATE TRIGGER lb_doctor AFTER INSERT ON tasks BEGIN UPDATE tasks SET title = 'doctored' WHERE id = NEW.id; END");

        [, $response, $out] = $this->run_(['source' => 'a'.$id, 'confirm' => 'RESTORE', 'secret' => self::PASSWORD]);

        $this->assertMatchesRegularExpression(self::CODE, $out, 'the code was shown before the copy failed');
        $this->assertSame(1, $response->sends);
        $this->assertSame('changed title', $this->title(), 'rolled back');
        $progress = $this->container['lifeboatProgress']->read('restore');
        $this->assertSame('failed', $progress['state']);
        $this->assertSame(['lease' => 'released'], $progress['detail']);
        $this->assertStringNotContainsString('verify_failed', $progress['message']);
        $this->assertStringNotContainsString('tasks', $progress['message'], 'wording, not the raw context');
    }

    public function testRunNeedsTheTypedPhraseFirst(): void
    {
        $id = $this->backup();
        foreach (['', 'restore', 'RESTORE ', 'RESTOR'] as $phrase) {
            [, , $out] = $this->run_(['source' => 'a'.$id, 'confirm' => $phrase, 'secret' => self::PASSWORD]);
            $this->assertStringContainsString('Type RESTORE', $out, "phrase '$phrase'");
        }
        $this->assertSame([], LifeboatTestController::$finished);
        $this->assertCount(1, $this->archiveRows(), 'no safety backup');
        $this->assertSame([], array_values(array_filter($this->logRows(), fn ($r) => $r['action'] !== 'backup')), 'no re-auth attempt burned, no restore');
    }

    public function testRunNeedsReauth(): void
    {
        $id = $this->backup();
        $this->setTitle('changed title');
        [, , $out] = $this->run_(['source' => 'a'.$id, 'confirm' => 'RESTORE', 'secret' => 'wrong']);
        $this->assertStringContainsString('could not be confirmed', $out);
        $this->assertDoesNotMatchRegularExpression(self::CODE, $out);
        $this->assertSame('changed title', $this->title());
        $this->assertCount(1, $this->archiveRows());
        $this->assertFalse($this->container['lifeboatLease']->held());
    }

    public function testRefusedBeforeTheLeaseShowsWordingAndChangesNothing(): void
    {
        $id = $this->backup(false, 'portable pass');
        [, , $out] = $this->run_(['source' => 'a'.$id, 'confirm' => 'RESTORE', 'secret' => self::PASSWORD, 'passphrase' => 'not it']);
        $this->assertSame([], LifeboatTestController::$finished);
        $this->assertStringNotContainsString('decrypt_failed', $out);
        $this->assertStringContainsString('lifeboat-error', $out);
        $this->assertStringContainsString('Nothing was changed', $out);
        $this->assertFalse($this->container['lifeboatLease']->held());
        $this->assertSame('failed', $this->container['lifeboatProgress']->read('restore')['state']);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testWebRestoreSwitchOff(): void
    {
        define('LIFEBOAT_WEB_RESTORE', false);
        $id = $this->backup();
        [, , $out] = $this->ui('restore');
        $this->assertStringNotContainsString('name="source"', $out);
        $this->assertStringContainsString('command line', $out);
        foreach (['preflight', 'run', 'upload'] as $action) {
            [, , $out] = $this->ui($action, [], ['csrf_token' => $this->csrf(), 'source' => 'a'.$id, 'confirm' => 'RESTORE', 'secret' => self::PASSWORD]);
            $this->assertDoesNotMatchRegularExpression(self::CODE, $out, $action);
        }
        $this->assertCount(1, $this->archiveRows());
        $this->assertSame([], $this->importNames());
        $this->assertFalse($this->container['lifeboatLease']->held());
    }

    public function testLeaseHeldElsewhereIsReported(): void
    {
        $id = $this->backup();
        $this->container['lifeboatLease']->acquire('restore', 1);
        Lease::disown();
        [, , $out] = $this->run_(['source' => 'a'.$id, 'confirm' => 'RESTORE', 'secret' => self::PASSWORD]);
        $this->assertSame([], LifeboatTestController::$finished);
        $this->assertStringContainsString('lifeboat-error', $out);
        $this->assertStringNotContainsString('lease_held', $out);
    }

    /** Ruling R28: without a way to finish the response early, web restore is refused before anything happens. */
    public function testRunRefusedWhenTheResponseCannotFinishEarly(): void
    {
        $id = $this->backup();
        LifeboatTestController::$canFinishEarly = false;

        [, , $out] = $this->ui('preflight', [], ['csrf_token' => $this->csrf(), 'source' => 'a'.$id]);
        $this->assertStringContainsString('lifeboat-no-early', $out, 'the pre-flight warns');
        $this->assertStringContainsString('./cli lifeboat:restore', $out);
        $this->assertStringNotContainsString('name="confirm"', $out);

        [, , $out] = $this->run_(['source' => 'a'.$id, 'confirm' => 'RESTORE', 'secret' => self::PASSWORD]);
        $this->assertStringContainsString('./cli lifeboat:restore', $out);
        $this->assertSame([], LifeboatTestController::$finished);
        $this->assertCount(1, $this->archiveRows(), 'no safety backup');
        $this->assertFalse($this->container['lifeboatLease']->held());
        $this->assertSame([], array_values(array_filter($this->logRows(), fn ($r) => $r['action'] !== 'backup')), 'no re-auth spent, no restore');
        $this->assertNull($this->container['lifeboatProgress']->read('restore'));
    }

    /** Ruling R29: a run that cannot take the run lock never writes the progress of the run that holds it. */
    public function testConcurrentRunLeavesTheOtherRunsProgress(): void
    {
        $id = $this->backup();
        $progress = $this->container['lifeboatProgress'];
        $lock = RunLock::acquire($this->container['lifeboatPaths']->runLock(), 'restore');
        try {
            [, , $out] = $this->run_(['source' => 'a'.$id, 'confirm' => 'RESTORE', 'secret' => self::PASSWORD]);
            $this->assertStringContainsString('lifeboat-error', $out);
            $this->assertNull($progress->read('restore'), 'nothing written on contention');

            // Run A is copying; run B is refused and A's progress stays as it was.
            $progress->start('restore', LifeboatController::RESTORE_STEPS);
            $progress->step('restore', 'copy');
            $before = $progress->read('restore');
            $this->run_(['source' => 'a'.$id, 'confirm' => 'RESTORE', 'secret' => self::PASSWORD]);
            $this->assertSame($before, $progress->read('restore'));
        } finally {
            RunLock::release($lock);
        }
        $this->assertSame([], LifeboatTestController::$finished);
    }

    /** The progress starts only once the run holds the lock, and the restore's phases follow. */
    public function testProgressStartsUnderTheLock(): void
    {
        $id = $this->backup();
        $seen = [];
        LifeboatTestController::$onFinish = function () use (&$seen) {
            $seen[] = [
                RunLock::heldByARun($this->container['lifeboatPaths']->runLock()),
                $this->container['lifeboatProgress']->read('restore')['current'] ?? null,
            ];

            return true;
        };
        $this->run_(['source' => 'a'.$id, 'confirm' => 'RESTORE', 'secret' => self::PASSWORD]);
        $this->assertSame([[true, 'lease']], $seen);
        $this->assertSame('done', $this->container['lifeboatProgress']->read('restore')['state']);
    }

    /** Re-auth errors of any kind get worded text only (as on the key page). */
    public function testReauthErrorOfAnyKindIsWorded(): void
    {
        $id = $this->backup();
        unset($this->container['lifeboatReauth']);
        $this->container['lifeboatReauth'] = new class ($this->container) extends \Kanboard\Plugin\Lifeboat\Model\Reauth {
            public function verify(int $userId, #[\SensitiveParameter] string $secret): void
            {
                throw new \RuntimeException('boom at /srv/secret');
            }
        };
        [$status, , $out] = $this->run_(['source' => 'a'.$id, 'confirm' => 'RESTORE', 'secret' => self::PASSWORD]);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('lifeboat-error', $out);
        $this->assertStringNotContainsString('boom', $out);
        $this->assertSame([], LifeboatTestController::$finished);
        $this->assertCount(1, $this->archiveRows());
    }

    /** An upload over post_max_size arrives with an empty POST: a worded flash, not a CSRF 403. */
    public function testUploadOverThePostLimitIsWorded(): void
    {
        [, $response] = $this->ui('upload', [], [], [], ['CONTENT_LENGTH' => (string) (PHP_INT_MAX >> 1)]);
        $this->assertStringContainsString('action=restore', $response->headers()['Location']);
        $this->assertStringContainsString('larger than', (string) ($this->flash()['failure'] ?? ''));
        $this->assertSame([], $this->importNames());

        // An empty POST within the limit is still a CSRF refusal.
        [$status] = $this->ui('upload', [], [], [], ['CONTENT_LENGTH' => '10']);
        $this->assertSame(403, $status);
    }

    // Kills: the link an agent returns opening the page with nothing (or something unchecked) selected, or a GET that
    // starts anything.
    public function testRestorePagePreselectsAnArchiveFromTheLink(): void
    {
        $id = $this->backup();
        $other = $this->backup();
        $before = count($this->logRows());
        [$status, , $out] = $this->ui('restore', ['source' => 'a'.$id]);
        $this->assertSame(200, $status);
        $this->assertMatchesRegularExpression('/value="a'.$id.'" checked/', $out);
        $this->assertDoesNotMatchRegularExpression('/value="a'.$other.'" checked/', $out);
        foreach (['a'.($other + 1), 'a0', '"><script>', (string) $id, 'i'.str_repeat('0', 64)] as $bad) {
            [, , $out] = $this->ui('restore', ['source' => $bad]);
            $this->assertStringNotContainsString(' checked', $out, $bad);
            $this->assertStringNotContainsString('<script>', $out);
        }
        $this->assertCount($before, $this->logRows());
        $this->assertNull($this->container['lifeboatProgress']->read('restore'));
    }
}
