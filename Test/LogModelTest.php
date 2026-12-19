<?php
require_once __DIR__.'/support/LifeboatTestCase.php';

use Kanboard\Plugin\Lifeboat\Model\LogModel;

/** lifeboat_log rows: never an absolute path or an oversized value; security actions also reach the system log. */
class LogModelTest extends LifeboatTestCase
{
    private function logModel(): LogModel
    {
        return $this->container['lifeboatLog'];
    }

    public function testNoAbsolutePathsInDetail(): void
    {
        $this->logModel()->add('backup', 'ok', [
            'path' => '/var/www/app/data/lifeboat/archives/x.zip.lbx',
            'nested' => ['where' => '/etc/passwd', 'relative' => 'tasks/1/abc', 'deeper' => ['/root', 'ok']],
            'big' => str_repeat('a', 513),
            'edge' => str_repeat('b', 512),
            'count' => 3,
            'flag' => true,
            'none' => null,
            'name' => 'manual',
        ], 4);

        $rows = $this->logRows();
        $this->assertCount(1, $rows);
        $this->assertSame(4, (int) $rows[0]['user_id']);
        $this->assertSame(['backup', 'ok'], [$rows[0]['action'], $rows[0]['outcome']]);
        $this->assertGreaterThan(0, (int) $rows[0]['created_at']);
        $detail = json_decode($rows[0]['detail'], true);
        $this->assertSame([
            'nested' => ['relative' => 'tasks/1/abc', 'deeper' => [1 => 'ok']],
            'edge' => str_repeat('b', 512),
            'count' => 3,
            'flag' => true,
            'none' => null,
            'name' => 'manual',
        ], $detail);
        $this->assertStringNotContainsString('/var/www', $rows[0]['detail']);
        $this->assertStringNotContainsString('/etc', $rows[0]['detail']);
    }

    public function testEmptyDetailIsAnEmptyObject(): void
    {
        $this->logModel()->add('backup', 'fail');
        $this->assertSame('{}', $this->logRows()[0]['detail']);
        $this->assertNull($this->logRows()[0]['user_id']);
    }

    public function testSecurityActionsAlsoGoToTheSystemLogger(): void
    {
        foreach (['restore', 'migrate', 'unlock', 'destination', 'key', 'reauth', 'download', 'delete'] as $action) {
            $this->logModel()->add($action, 'ok', ['secretish' => 'never in the system log line'], 1);
        }
        $this->logModel()->add('backup', 'ok', [], 1);

        $lines = array_values(array_filter($this->log->lines, fn ($l) => str_starts_with($l[1], 'Lifeboat:')));
        $this->assertSame([
            ['info', 'Lifeboat: restore ok'],
            ['info', 'Lifeboat: migrate ok'],
            ['info', 'Lifeboat: unlock ok'],
            ['info', 'Lifeboat: destination ok'],
            ['info', 'Lifeboat: key ok'],
            ['info', 'Lifeboat: reauth ok'],
            ['info', 'Lifeboat: download ok'],
            ['info', 'Lifeboat: delete ok'],
        ], $lines);
        $this->assertCount(9, $this->logRows());
    }

    public function testPendingRowSettlesLater(): void
    {
        $id = $this->logModel()->pending('reauth', 'fail', ['mode' => 'password', 'reason' => 'wrong', 'where' => '/etc'], 3);
        $this->assertSame([], $this->log->lines, 'a pending row is not announced');
        $row = $this->logRows()[0];
        $this->assertSame($id, (int) $row['id']);
        $this->assertSame(['fail', 3], [$row['outcome'], (int) $row['user_id']]);
        $this->assertSame(['mode' => 'password', 'reason' => 'wrong'], json_decode($row['detail'], true));

        $this->logModel()->settle($id, 'ok', ['mode' => 'password']);
        $row = $this->logRows()[0];
        $this->assertSame(['reauth', 'ok', '{"mode":"password"}'], [$row['action'], $row['outcome'], $row['detail']]);
        $this->assertSame([['info', 'Lifeboat: reauth ok']], $this->log->lines);
        $this->assertCount(1, $this->logRows());

        $this->expectException(\InvalidArgumentException::class);
        $this->logModel()->settle($id, 'ok; drop', []);
    }

    public function testARowThatCannotBeWrittenThrows(): void
    {
        // PicoDb turns a constraint failure (SQLSTATE 23000) into a false return, not an exception.
        $this->container['db']->getConnection()->exec(
            "CREATE TRIGGER lb_no_log BEFORE INSERT ON lifeboat_log BEGIN SELECT RAISE(ABORT, 'read only'); END"
        );
        $this->expectException(\RuntimeException::class);
        $this->logModel()->add('unlock', 'attempt', [], null);
    }

    public function testMalformedActionOrOutcomeRefused(): void
    {
        foreach ([['Backup now', 'ok'], ['backup', 'ok; rm'], [str_repeat('a', 33), 'ok']] as [$action, $outcome]) {
            try {
                $this->logModel()->add($action, $outcome);
                $this->fail("accepted $action/$outcome");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame([], $this->logRows());
    }

    public function testRetentionLocalFallsBackToTheDefault(): void
    {
        $settings = $this->container['lifeboatSettings'];
        $this->assertSame(5, $settings->retentionLocal());
        foreach (['0', 'abc', '', '-2'] as $stored) {
            // A value written behind set()'s back (an older version, a hand edit) never shrinks retention to nothing.
            $this->container['db']->table('lifeboat_settings')->eq('name', 'retention_local')->remove();
            $this->container['db']->table('lifeboat_settings')->insert(['name' => 'retention_local', 'value' => $stored]);
            $this->assertSame(5, $settings->retentionLocal(), "stored '$stored'");
        }
    }

    public function testSettingsDefaultsAndRoundTrip(): void
    {
        $settings = $this->container['lifeboatSettings'];
        $this->assertSame('5', $settings->get('retention_local', '5'));
        $settings->set('retention_local', '7');
        $settings->set('retention_local', '8');
        $this->assertSame('8', $settings->get('retention_local', '5'));
        $settings->set('schedule', 'daily');
        foreach (['0', '-1', 'abc', '', '1.5', ' 3'] as $bad) {
            try {
                $settings->set('retention_local', $bad);
                $this->fail("retention_local accepted '$bad'");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(8, $settings->retentionLocal());
        $this->assertSame('daily', $settings->get('schedule', ''));
        $this->expectException(\InvalidArgumentException::class);
        $settings->set('not_a_setting', 'x');
    }

    // Kills: "last failure" answering the newest row whatever its outcome.
    public function testLatestFiltersByOutcome(): void
    {
        $log = $this->container['lifeboatLog'];
        $log->add('backup', 'fail', ['code' => 'disk_space'], 1);
        $log->add('backup', 'ok', ['archive' => 3], 1);
        $this->assertSame('ok', $log->latest('backup')['outcome']);
        $this->assertSame('disk_space', $log->latest('backup', outcome: 'fail')['detail']['code']);
        $this->assertNull($log->latest('restore', outcome: 'fail'));
    }

    // Kills: a run looked up by anything but its exact id, or beyond the newest 200 rows.
    public function testRunFindsItsRow(): void
    {
        $log = $this->container['lifeboatLog'];
        $log->add('check', 'ok', ['run' => 'aaaaaaaaaaaaaaaa', 'archive' => 1], 1);
        $log->add('backup', 'fail', ['run' => 'bbbbbbbbbbbbbbbb', 'code' => 'disk_space'], 1);
        $this->assertSame('check', $log->run('aaaaaaaaaaaaaaaa')['action']);
        $this->assertSame('disk_space', $log->run('bbbbbbbbbbbbbbbb')['detail']['code']);
        $this->assertNull($log->run('cccccccccccccccc'));
        $this->assertNull($log->run('%'));
    }
}
