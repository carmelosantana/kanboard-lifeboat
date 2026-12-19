<?php
require_once __DIR__.'/support/LifeboatMcpCase.php';

use Kanboard\Plugin\Lifeboat\Core\Archive\Manifest;
use Kanboard\Plugin\Lifeboat\Core\Export\ExportResult;
use Kanboard\Plugin\Lifeboat\Model\ExposureCheck;
use Kanboard\Plugin\Lifeboat\Model\Reauth;

/**
 * The handlers behind lifeboat_backups and lifeboat_run: who may call them, what they answer and what they never
 * say. RunStarterTest and RunStatusTest cover the runs.
 */
class McpBackupsTest extends LifeboatMcpCase
{
    // Kills: the admin check missing from any one handler, weakened to "logged in" or "manager", or made after the
    // handler has already done something.
    public function testEveryHandlerIsForAppAdminsOnly(): void
    {
        $manager = (int) $this->container['userModel']->create(['username' => 'lb-manager', 'password' => self::PASSWORD, 'role' => 'app-manager']);
        $this->backup();
        $this->assertSame(array_keys(self::HANDLERS), array_keys((new Kanboard\Plugin\Lifeboat\Plugin($this->container))->getMcpHandlers()));
        $before = $this->snapshot();
        foreach (['app manager' => $manager, 'app user' => $this->userId, 'nobody' => null] as $who => $id) {
            $id === null ? $_SESSION = [] : $this->loginAs($id);
            foreach (self::HANDLERS as $handler => $args) {
                $this->assertDenied($handler, $args, $who);
            }
        }
        $this->assertSame($before, $this->snapshot());
        $this->assertSame([], $this->queue);
        $this->loginAs($this->adminId);
        foreach (self::HANDLERS as $handler => $args) {
            $this->assertNotSame([], $this->mcp($handler, $args), $handler);
            $this->finishRequest();
        }
    }

    // Kills: an unknown id passed on to the service, or a run started for it.
    public function testUnknownBackupIdsAreRefused(): void
    {
        $id = $this->backup();
        foreach (['restoreLink', 'checkRestore'] as $handler) {
            foreach ([$id + 1, 0, -1] as $bad) {
                $this->assertStringContainsString('No backup has that id', $this->refusal($handler, ['backup_id' => $bad]));
            }
        }
        $this->assertSame([], $this->queue);
        $this->assertNull($this->container['lifeboatProgress']->read('check'));
    }

    // Kills: a limit that is not capped, an offset that skips a row, or a next_offset on the last page.
    public function testListIsPagedAndBounded(): void
    {
        $this->container['lifeboatSettings']->set('retention_local', '9');
        $ids = [$this->backup(), $this->backup(), $this->backup()];
        $page = $this->mcp('listBackups', ['limit' => 1]);
        $this->assertSame([[$ids[2]], 1], [array_column($page['backups'], 'id'), $page['next_offset']]);
        $page = $this->mcp('listBackups', ['limit' => 2, 'offset' => 1]);
        $this->assertSame([$ids[1], $ids[0]], array_column($page['backups'], 'id'));
        $this->assertArrayNotHasKey('next_offset', $page);
        $this->assertCount(3, $this->mcp('listBackups', ['limit' => 50])['backups']);
        $this->assertSame(['backups' => []], $this->mcp('listBackups', ['offset' => 3]));
        foreach ([['limit' => 51], ['limit' => 0], ['offset' => -1]] as $bad) {
            $this->assertNotSame('', $this->refusal('listBackups', $bad));
        }
    }

    // Kills: a field renamed, a raw database string for a number or flag, or a field added without a decision.
    public function testListItemFields(): void
    {
        mkdir($this->base.'/files');
        file_put_contents($this->base.'/files/evil.php', 'x');
        $id = $this->backup(true);
        $item = $this->mcp('listBackups')['backups'][0];
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D', $item['created_at']);
        $row = $this->container['lifeboatArchives']->get($id);
        unset($item['created_at']);
        $this->assertSame([
            'id' => $id, 'kind' => 'manual', 'size' => (int) $row['size'], 'key_kind' => 'instance', 'includes_files' => true,
            'kanboard_version' => $row['kanboard_version'], 'engine' => $row['engine'], 'file_present' => true, 'skipped_count' => 1,
        ], $item);
    }

    // Kills: a failure hidden by a later success, a missing file or a running run not reported, or a wrong pool size.
    public function testStats(): void
    {
        $empty = $this->mcp('backupStats');
        $this->assertSame([0, null, null, false], [$empty['count'], $empty['newest'], $empty['last_failure'], $empty['busy']]);
        $id = $this->backup();
        $this->container['lifeboatLog']->add('backup', 'fail', ['code' => 'disk_space'], 1);
        $this->backup(false, 'a long passphrase');
        unlink($this->container['lifeboatArchives']->pathOf($id));
        $stats = $this->mcp('backupStats');
        $this->assertSame([2, ['manual' => 2], 1, 1], [$stats['count'], $stats['kinds'], $stats['passphrase'], $stats['missing_files']]);
        $this->assertSame($id + 1, $stats['newest']['id']);
        $this->assertLessThan(60, $stats['newest']['age_seconds']);
        $this->assertSame('disk_space', $stats['last_failure']['code']);
        $this->assertSame(['manual' => 5, 'agent' => 3, 'safety' => 3], $stats['retention']);
        $lock = Kanboard\Plugin\Lifeboat\Model\RunLock::acquire($this->root.'/run.lock', 'backup');
        $this->assertTrue($this->mcp('backupStats')['busy']);
        Kanboard\Plugin\Lifeboat\Model\RunLock::release($lock);
    }

    // Kills: a link that starts anything or points at the wrong backup, and an answer that leaves out the token warning.
    public function testRestoreLink(): void
    {
        $this->container['configModel']->save(['application_url' => 'https://kb.example.test/']);
        $this->container['memoryCache']->flush();
        $id = $this->backup();
        $link = $this->mcp('restoreLink', ['backup_id' => $id]);
        $this->assertStringStartsWith('https://kb.example.test/', $link['url']);
        parse_str((string) parse_url($link['url'], PHP_URL_QUERY), $query);
        $this->assertSame('a'.$id, $query['source']);
        $this->assertTrue($link['web_restore']);
        $this->assertStringContainsString('MCP tokens', $link['warning']);
        $this->assertStringNotContainsString('passphrase', json_encode($link['person_needs']));
        $locked = $this->backup(false, 'a long passphrase');
        $this->assertStringContainsString('passphrase', json_encode($this->mcp('restoreLink', ['backup_id' => $locked])['person_needs']));
        $this->assertSame([], $this->queue);

        $this->container['lifeboatEnv']->finishesEarly = false;
        $link = $this->mcp('restoreLink', ['backup_id' => $id]);
        $this->assertFalse($link['web_restore']);
        $this->assertStringContainsString('./cli lifeboat:restore '.$id, $link['cli']);
    }

    // Kills: a link that promises a web restore where the admin turned it off.
    public function testRestoreLinkHonoursTheWebRestoreSwitch(): void
    {
        $id = $this->backup();
        $this->switchWebRestoreOff();
        $this->assertFalse($this->mcp('restoreLink', ['backup_id' => $id])['web_restore']);
    }

    // The web pre-flight honours LIFEBOAT_WEB_RESTORE=false. Kills: the agent's check going round the switch.
    public function testCheckHonoursTheWebRestoreSwitch(): void
    {
        $id = $this->backup();
        $this->switchWebRestoreOff();
        $this->assertStringStartsWith('web_restore_disabled', $this->refusal('checkRestore', ['backup_id' => $id]));
        $this->assertSame([], $this->queue);
    }

    private function switchWebRestoreOff(): void
    {
        unset($this->container['lifeboatReauth']);
        $this->container['lifeboatReauth'] = new class ($this->container) extends Reauth {
            public function webRestoreAllowed(): bool
            {
                return false;
            }
        };
    }

    // Kills: a passphrase archive queued to fail later, or an answer that asks the agent for the passphrase.
    public function testCheckRefusesAPassphraseArchive(): void
    {
        $id = $this->backup(false, 'a long passphrase');
        $this->assertStringContainsString('restore_link', $this->refusal('checkRestore', ['backup_id' => $id]));
        $this->assertSame([], $this->queue);
    }

    // Kills: a read that probes the web server, creates or chmods a directory, or stores anything (readTokens).
    public function testReadsWriteNothing(): void
    {
        $this->container['configModel']->save(['application_url' => 'https://kb.example.test/']);
        $this->container['memoryCache']->flush();
        foreach (['before the directory exists', 'with a stale exposure answer and loose modes'] as $i => $when) {
            if ($i === 1) {
                $this->backup();
                $this->container['lifeboatProgress']->start('backup', ['backup'], '0123456789abcdef');
                $stored = json_decode($this->container['lifeboatSettings']->get('exposure', '{}'), true);
                $this->container['lifeboatSettings']->set('exposure', json_encode(['checked_at' => 1] + (array) $stored));
                foreach (['/progress', '/archives', '/run.lock'] as $path) {
                    chmod($this->root.$path, 0755);
                }
            }
            $this->exposure->probes = [];
            $before = $this->snapshot();
            $this->mcp('backupStats');
            $this->mcp('listBackups');
            $this->mcp('runStatus');
            $this->mcp('runStatus', ['run_id' => '0123456789abcdef']);
            if ($i === 1) {
                $this->mcp('restoreLink', ['backup_id' => 1]);
            }
            $this->assertSame($before, $this->snapshot(), $when);
            $this->assertSame([], $this->exposure->probes, $when);
        }
        $this->assertSame(ExposureCheck::NONE, (function (): string {
            $this->container['db']->table('lifeboat_archives')->remove();

            return $this->mcp('backupStats')['exposure']['state'];
        })());
    }

    // Kills: any field that carries a key, a path, a file name, a hash, an account or a skipped file's name.
    public function testNoAnswerCarriesASecretOrAPath(): void
    {
        mkdir($this->base.'/files');
        file_put_contents($this->base.'/files/skipme.php', 'x');
        $this->container['db']->table('users')->eq('id', $this->userId)->update(['api_access_token' => 'tok-planted']);
        $made = $this->runNow('createBackup');
        $id = $made['backup_id'];
        $row = $this->container['lifeboatArchives']->get($id);
        $answers = [$made, $this->runNow('checkRestore', ['backup_id' => $id]), $this->mcp('runStatus'), $this->mcp('backupStats'),
            $this->mcp('listBackups'), $this->mcp('restoreLink', ['backup_id' => $id]), $this->mcp('createBackup')];
        $json = json_encode($answers, JSON_UNESCAPED_SLASHES);
        $planted = [$this->instanceKeyHex(), $this->base, 'data/lifeboat', $row['filename'], $row['sha256'], $row['archive_id'], 'skipme', 'lb-admin', 'lb-user', 'tok-planted'];
        foreach ($planted as $value) {
            $this->assertStringNotContainsString($value, $json);
        }
        $this->assertSame(1, $answers[1]['report']['token_users']);
        $this->finishRequest();
    }

    // Kills: an answer that forgets to say whose key opens the backup.
    public function testCreateSaysWhichKeyOpensIt(): void
    {
        $answer = $this->mcp('createBackup');
        $this->assertSame('running', $answer['state']);
        $this->assertStringContainsString("instance's key", $answer['note']);
    }
}
