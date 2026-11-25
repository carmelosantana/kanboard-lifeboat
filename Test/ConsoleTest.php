<?php
require_once __DIR__.'/support/LifeboatTestCase.php';

use Kanboard\Plugin\Lifeboat\Console\BackupCommand;
use Kanboard\Plugin\Lifeboat\Console\RestoreCommand;
use Kanboard\Plugin\Lifeboat\Core\Crypto\ArchiveCipher;
use Kanboard\Plugin\Lifeboat\Core\Crypto\Key;
use Kanboard\Plugin\Lifeboat\Core\Crypto\KeyStore;
use Kanboard\Plugin\Lifeboat\Model\Lease;
use Kanboard\Plugin\Lifeboat\Model\RestoreReport;
use Kanboard\Plugin\Lifeboat\Model\RestoreService;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/** RestoreCommand and BackupCommand with the process uid seam set by the test (Task 11 M4). */
final class ConsoleTestRestoreCommand extends RestoreCommand
{
    public ?int $uid = null;

    protected function processUid(): ?int
    {
        return $this->uid ?? parent::processUid();
    }
}

final class ConsoleTestBackupCommand extends BackupCommand
{
    public ?int $uid = null;

    protected function processUid(): ?int
    {
        return $this->uid ?? parent::processUid();
    }
}

/**
 * `./cli lifeboat:backup` and `./cli lifeboat:restore` (spec: Flows → Backup and Restore, the CLI forms;
 * Decision 17), on Kanboard's in-memory test database with real archives.
 */
class ConsoleTest extends LifeboatTestCase
{
    private const ARCHIVE_LINE = '/^archive ([1-9][0-9]*) (lifeboat-\d{8}T\d{6}Z-[0-9a-f]{16}\.zip\.lbx) ([1-9][0-9]*)\n$/D';
    private const WARNING = 'An unencrypted archive gives whoever made it full control of this Kanboard.';

    private string $files;

    protected function setUp(): void
    {
        parent::setUp();
        $this->files = $this->base.'/files';
        mkdir($this->files, 0755);
        $this->container['lifeboatEnv']->files = $this->files;
        $this->assertSame(1, $this->container['projectModel']->create(['name' => 'Lifeboat test']));
        $this->assertSame(1, $this->container['taskCreationModel']->create(['title' => 'archived title', 'project_id' => 1]));
        file_put_contents($this->files.'/attachment', 'attachment bytes');
    }

    protected function tearDown(): void
    {
        Lease::disown();
        parent::tearDown();
    }

    private function tester(string $name, ?Command $command = null): CommandTester
    {
        $app = new Application();
        $app->setAutoExit(false);
        $app->add(new BackupCommand($this->container));
        $app->add(new RestoreCommand($this->container));
        if ($command !== null) {
            $app->add($command);
        }

        return new CommandTester($app->find($name));
    }

    /** Runs a command, non-interactive unless said otherwise, stderr captured on its own. */
    private function cli(string $name, array $args = [], array $stdin = [], bool $interactive = false, ?Command $command = null): CommandTester
    {
        $tester = $this->tester($name, $command);
        $tester->setInputs($stdin);
        $tester->execute($args, ['interactive' => $interactive, 'capture_stderr_separately' => true]);

        return $tester;
    }

    private function backup(array $args = [], array $stdin = []): int
    {
        $t = $this->cli('lifeboat:backup', $args, $stdin);
        $this->assertSame(0, $t->getStatusCode(), $t->getErrorOutput());
        $this->assertMatchesRegularExpression(self::ARCHIVE_LINE, $t->getDisplay());
        preg_match(self::ARCHIVE_LINE, $t->getDisplay(), $m);

        return (int) $m[1];
    }

    private function title(): string
    {
        return (string) $this->container['db']->table('tasks')->eq('id', 1)->findOneColumn('title');
    }

    private function setTitle(string $title): void
    {
        $this->container['db']->table('tasks')->eq('id', 1)->update(['title' => $title]);
    }

    /** @return list<string> "action outcome" for every log row */
    private function actions(): array
    {
        return array_map(fn ($r) => $r['action'].' '.$r['outcome'], $this->logRows());
    }

    private function lastDetail(): array
    {
        $rows = $this->logRows();

        return json_decode((string) end($rows)['detail'], true);
    }

    /** Nothing changed: the live data as it was, no lease, no safety archive. */
    private function assertUntouched(int $archives): void
    {
        $this->assertSame('changed title', $this->title());
        $this->assertFalse($this->container['lifeboatLease']->held(), 'no lease');
        $this->assertCount($archives, $this->archiveRows(), 'no safety backup');
    }

    /** The archive decrypted to a plain zip, dropped into import/ under an archive name. */
    private function plainImport(int $id): string
    {
        $name = 'lifeboat-20261125T120000Z-00112233445566ff.zip.lbx';
        $store = new KeyStore($this->root, null);
        ArchiveCipher::decrypt(
            $this->container['lifeboatArchives']->pathOf($id),
            $this->container['lifeboatPaths']->import().'/'.$name,
            fn () => Key::instance($store->instanceKey()),
        );
        $this->assertStringStartsWith('PK', (string) file_get_contents($this->container['lifeboatPaths']->import().'/'.$name, false, null, 0, 2));

        return $name;
    }

    public function testCommandsAreRegistered(): void
    {
        foreach (['lifeboat:backup', 'lifeboat:restore', 'lifeboat:unlock'] as $name) {
            $this->assertTrue($this->container['cli']->has($name), $name);
        }
    }

    public function testBackupPrintsArchiveLine(): void
    {
        $t = $this->cli('lifeboat:backup');
        $this->assertSame(0, $t->getStatusCode());
        $this->assertMatchesRegularExpression(self::ARCHIVE_LINE, $t->getDisplay());
        preg_match(self::ARCHIVE_LINE, $t->getDisplay(), $m);
        $row = $this->container['lifeboatArchives']->get((int) $m[1]);
        $this->assertSame($m[2], $row['filename']);
        $this->assertSame((int) $m[3], (int) $row['size']);
        $this->assertSame((int) $m[3], filesize($this->root.'/archives/'.$m[2]));
        $this->assertSame(['manual', 'instance', 1, null], [$row['kind'], $row['key_kind'], (int) $row['includes_files'], $row['created_by']]);
        $this->assertSame('', $t->getErrorOutput());

        $id = $this->backup(['--no-files' => true]);
        $this->assertSame(0, (int) $this->container['lifeboatArchives']->get($id)['includes_files']);

        // No data/files yet (nothing ever uploaded): database only, said on stderr, as the safety backup does.
        unlink($this->files.'/attachment');
        rmdir($this->files);
        $t = $this->cli('lifeboat:backup');
        $this->assertSame(0, $t->getStatusCode(), $t->getErrorOutput());
        $this->assertMatchesRegularExpression(self::ARCHIVE_LINE, $t->getDisplay());
        $this->assertStringContainsString('database only', $t->getErrorOutput());
        $this->assertSame(0, (int) $this->archiveRows()[2]['includes_files']);
    }

    public function testBackupPassphraseFromStdin(): void
    {
        $id = $this->backup(['--passphrase-stdin' => true], ['correct horse battery']);
        $this->assertSame('passphrase', $this->container['lifeboatArchives']->get($id)['key_kind']);
        $service = new RestoreService($this->container);
        $this->assertSame(['admin'], $service->preflight($id, $service->passphraseKey($id, 'correct horse battery'))->admins);

        // An empty passphrase is refused, not taken as "no passphrase".
        $t = $this->cli('lifeboat:backup', ['--passphrase-stdin' => true], ['']);
        $this->assertSame(2, $t->getStatusCode());
        $this->assertCount(1, $this->archiveRows());
    }

    public function testPassphraseFromStdinNotArgv(): void
    {
        foreach (['lifeboat:backup', 'lifeboat:restore'] as $name) {
            $command = (new Application())->add($name === 'lifeboat:backup' ? new BackupCommand($this->container) : new RestoreCommand($this->container));
            $def = $command->getDefinition();
            $this->assertFalse($def->hasOption('passphrase'), "$name has no --passphrase=");
            $this->assertFalse($def->hasOption('key'), "$name has no --key=");
            $this->assertTrue($def->hasOption('passphrase-stdin'));
            $this->assertFalse($def->getOption('passphrase-stdin')->acceptValue(), '--passphrase-stdin takes no value');
            foreach ($def->getOptions() as $option) {
                $this->assertDoesNotMatchRegularExpression('/secret|password|token/', $option->getName());
                if (preg_match('/passphrase|key/', $option->getName())) {
                    $this->assertFalse($option->acceptValue(), $option->getName().' takes no value on argv');
                }
            }
        }
        $this->assertFalse((new RestoreCommand($this->container))->getDefinition()->getOption('key-stdin')->acceptValue());

        // The secret values are #[\SensitiveParameter] wherever they are passed.
        foreach ([BackupCommand::class, RestoreCommand::class, RestoreService::class] as $class) {
            foreach ((new \ReflectionClass($class))->getMethods() as $method) {
                if (!str_starts_with($method->getDeclaringClass()->getName(), 'Kanboard\\Plugin\\Lifeboat\\')) {
                    continue;
                }
                foreach ($method->getParameters() as $param) {
                    if (preg_match('/^(passphrase|hex|secret|code)$/', $param->getName())) {
                        $this->assertNotEmpty($param->getAttributes(\SensitiveParameter::class), $class.'::'.$method->getName().' $'.$param->getName());
                    }
                }
            }
        }
    }

    public function testRestoreNeedsYes(): void
    {
        $id = $this->backup();
        $this->setTitle('changed title');

        // No terminal and no --yes: the pre-flight is shown, then refused.
        $t = $this->cli('lifeboat:restore', ['archive' => (string) $id]);
        $this->assertSame(2, $t->getStatusCode());
        $this->assertStringContainsString('Same Kanboard version', $t->getDisplay(), 'the pre-flight report');
        $this->assertStringContainsString('Restoring this archive gives whoever made it full control of this Kanboard.', $t->getDisplay());
        $this->assertStringContainsString('Admins in the archive: admin', $t->getDisplay());
        $this->assertStringContainsString('--yes', $t->getErrorOutput());
        $this->assertUntouched(1);

        // A terminal: anything but "yes" refuses.
        $t = $this->cli('lifeboat:restore', ['archive' => (string) $id], ['y'], true);
        $this->assertSame(2, $t->getStatusCode());
        $this->assertStringContainsString('Type yes', $t->getDisplay());
        $this->assertUntouched(1);
        $this->assertSame(['backup ok'], $this->actions());

        $t = $this->cli('lifeboat:restore', ['archive' => (string) $id], ['yes'], true);
        $this->assertSame(0, $t->getStatusCode(), $t->getErrorOutput());
        $this->assertSame('archived title', $this->title());
    }

    public function testRestoreWithYesPrintsTheUnlockCodeOnly(): void
    {
        $id = $this->backup();
        $this->setTitle('changed title');

        $t = $this->cli('lifeboat:restore', ['archive' => (string) $id, '--yes' => true]);
        $this->assertSame(0, $t->getStatusCode(), $t->getErrorOutput());
        $this->assertSame('archived title', $this->title());
        $this->assertFalse($this->container['lifeboatLease']->held());
        $this->assertMatchesRegularExpression('/unlock code[^\n]*: ([0-9A-Z]{20})\n/', $t->getErrorOutput());
        preg_match('/unlock code[^\n]*: ([0-9A-Z]{20})\n/', $t->getErrorOutput(), $m);
        $this->assertStringNotContainsString($m[1], json_encode($this->logRows()).json_encode($this->log->lines), 'never logged');
        $this->assertStringNotContainsString($m[1], $t->getDisplay(), 'stderr only');
        $this->assertSame(['backup ok', 'backup ok', 'restore ok'], $this->actions());
        $this->assertNull($this->lastDetail()['user'] ?? null);
        $this->assertArrayNotHasKey('trust_unencrypted', $this->lastDetail());
        $this->assertStringContainsString('Restore done', $t->getDisplay());
    }

    public function testRestoreByImportFileName(): void
    {
        $id = $this->backup();
        $name = basename($this->container['lifeboatArchives']->pathOf($id));
        copy($this->root.'/archives/'.$name, $this->container['lifeboatPaths']->import().'/'.$name);
        $this->setTitle('changed title');

        // Paths, symlinks and other names are refused by the web import's rules.
        symlink($this->root.'/archives/'.$name, $this->container['lifeboatPaths']->import().'/lifeboat-20261125T120000Z-aaaaaaaaaaaaaaaa.zip.lbx');
        foreach (['../archives/'.$name, $this->root.'/archives/'.$name, 'lifeboat-20261125T120000Z-aaaaaaaaaaaaaaaa.zip.lbx', 'nope.zip', '0', '-1'] as $bad) {
            $t = $this->cli('lifeboat:restore', ['archive' => $bad, '--yes' => true]);
            $this->assertSame(2, $t->getStatusCode(), $bad);
            $this->assertSame("error: archive_invalid\n", $t->getErrorOutput(), $bad);
        }
        $this->assertUntouched(1);

        $t = $this->cli('lifeboat:restore', ['archive' => $name, '--yes' => true]);
        $this->assertSame(0, $t->getStatusCode(), $t->getErrorOutput());
        $this->assertSame('archived title', $this->title());
        $this->assertSame('import', $this->lastDetail()['archive']);
    }

    public function testUnencryptedRefusedWithoutFlag(): void
    {
        $name = $this->plainImport($this->backup());
        $this->setTitle('changed title');

        $t = $this->cli('lifeboat:restore', ['archive' => $name, '--yes' => true]);
        $this->assertSame(2, $t->getStatusCode());
        $this->assertSame("error: unencrypted_untrusted\n", $t->getErrorOutput());
        $this->assertStringNotContainsString(self::WARNING, $t->getDisplay());
        $this->assertStringNotContainsString('Same Kanboard version', $t->getDisplay(), 'refused before any pre-flight');
        $this->assertUntouched(1);
        $this->assertSame(['backup ok'], $this->actions());
    }

    public function testUnencryptedAcceptedAndLoggedWithFlag(): void
    {
        $name = $this->plainImport($this->backup());
        $this->setTitle('changed title');

        $t = $this->cli('lifeboat:restore', ['archive' => $name, '--trust-unencrypted' => true, '--yes' => true]);
        $this->assertSame(0, $t->getStatusCode(), $t->getErrorOutput());
        $this->assertStringContainsString(self::WARNING, $t->getDisplay());
        $this->assertSame('archived title', $this->title());
        $this->assertSame(['backup ok', 'backup ok', 'restore ok'], $this->actions());
        $this->assertTrue($this->lastDetail()['trust_unencrypted']);

        // An encrypted archive with the flag: no warning, nothing logged about trust.
        $id = $this->backup();
        $t = $this->cli('lifeboat:restore', ['archive' => (string) $id, '--trust-unencrypted' => true, '--yes' => true]);
        $this->assertSame(0, $t->getStatusCode(), $t->getErrorOutput());
        $this->assertStringNotContainsString(self::WARNING, $t->getDisplay());
        $this->assertArrayNotHasKey('trust_unencrypted', $this->lastDetail());
    }

    public function testRestoreReadsThePassphraseAndKeyFromStdin(): void
    {
        $id = $this->backup(['--passphrase-stdin' => true], ['correct horse battery']);
        $this->setTitle('changed title');

        $t = $this->cli('lifeboat:restore', ['archive' => (string) $id, '--yes' => true]);
        $this->assertSame(2, $t->getStatusCode());
        $this->assertSame("error: key_missing\n", $t->getErrorOutput());
        $t = $this->cli('lifeboat:restore', ['archive' => (string) $id, '--yes' => true, '--passphrase-stdin' => true], ['wrong horse']);
        $this->assertSame("error: decrypt_failed\n", $t->getErrorOutput());
        $this->assertUntouched(1);

        $t = $this->cli('lifeboat:restore', ['archive' => (string) $id, '--yes' => true, '--passphrase-stdin' => true], ['correct horse battery']);
        $this->assertSame(0, $t->getStatusCode(), $t->getErrorOutput());
        $this->assertSame('archived title', $this->title());
        $this->assertStringNotContainsString('correct horse', $t->getDisplay().json_encode($this->logRows()));

        // A fresh install: the instance key arrives on stdin as 64 hex.
        $instance = $this->backup();
        $hex = bin2hex((new KeyStore($this->root, null))->instanceKey());
        unlink($this->root.'/key');
        $this->setTitle('changed title');
        $t = $this->cli('lifeboat:restore', ['archive' => (string) $instance, '--yes' => true]);
        $this->assertSame("error: key_missing\n", $t->getErrorOutput());
        $t = $this->cli('lifeboat:restore', ['archive' => (string) $instance, '--yes' => true, '--key-stdin' => true], [chunk_split($hex, 16, ' ')]);
        $this->assertSame(0, $t->getStatusCode(), $t->getErrorOutput());
        $this->assertSame('archived title', $this->title());
        $this->assertStringNotContainsString($hex, $t->getDisplay().json_encode($this->logRows()));

        $t = $this->cli('lifeboat:restore', ['archive' => (string) $instance, '--yes' => true, '--key-stdin' => true, '--passphrase-stdin' => true], ['a', 'b']);
        $this->assertSame(2, $t->getStatusCode(), 'one secret at a time');
    }

    public function testUnownedTablesNeedAckSkip(): void
    {
        // A table the archive has but the target lacks: make one, back up, drop it.
        $this->container['db']->getConnection()->exec('CREATE TABLE plug_extra (id INTEGER PRIMARY KEY, v TEXT)');
        $this->container['db']->getConnection()->exec("INSERT INTO plug_extra (id, v) VALUES (1, 'x')");
        $withExtra = $this->backup();
        $this->container['db']->getConnection()->exec('DROP TABLE plug_extra');
        $this->setTitle('changed title');

        $t = $this->cli('lifeboat:restore', ['archive' => (string) $withExtra, '--yes' => true]);
        $this->assertSame(2, $t->getStatusCode());
        $this->assertSame("error: table_unowned\n", $t->getErrorOutput());
        $this->assertStringContainsString('plug_extra', $t->getDisplay());
        $this->assertStringContainsString('--ack-skip=plug_extra', $t->getDisplay());

        $t = $this->cli('lifeboat:restore', ['archive' => (string) $withExtra, '--yes' => true, '--ack-skip' => 'plug_extra']);
        $this->assertSame(0, $t->getStatusCode(), $t->getErrorOutput());
        $this->assertSame(['plug_extra'], $this->lastDetail()['skipped_tables']);
    }

    public function testCommandsHonourTheLease(): void
    {
        $id = $this->backup();
        $this->container['lifeboatLease']->acquire('restore', 1);
        foreach ([['lifeboat:backup', []], ['lifeboat:restore', ['archive' => (string) $id, '--yes' => true]]] as [$name, $args]) {
            $t = $this->cli($name, $args);
            $this->assertSame(75, $t->getStatusCode(), $name);
            $this->assertSame("error: lease_held\n", $t->getErrorOutput(), $name);
        }
        $this->assertCount(1, $this->archiveRows());
    }

    public function testARunningRunIsLeaseHeld(): void
    {
        $id = $this->backup();
        $lock = \Kanboard\Plugin\Lifeboat\Model\RunLock::acquire($this->container['lifeboatPaths']->runLock(), 'test');
        try {
            foreach ([['lifeboat:backup', []], ['lifeboat:restore', ['archive' => (string) $id, '--yes' => true]]] as [$name, $args]) {
                $t = $this->cli($name, $args);
                $this->assertSame(75, $t->getStatusCode(), $name);
                $this->assertSame("error: lease_held\n", $t->getErrorOutput(), $name);
            }
        } finally {
            \Kanboard\Plugin\Lifeboat\Model\RunLock::release($lock);
        }
    }

    public function testCommandsRefuseAnotherUserThanTheDataOwner(): void
    {
        $id = $this->backup();
        $this->setTitle('changed title');
        $owner = fileowner($this->files);
        $restore = new ConsoleTestRestoreCommand($this->container);
        $backup = new ConsoleTestBackupCommand($this->container);

        foreach ([[$restore, ['archive' => (string) $id, '--yes' => true]], [$backup, []]] as [$command, $args]) {
            $command->uid = $owner + 1;
            $t = $this->cli($command->getName(), $args, [], false, $command);
            $this->assertSame(2, $t->getStatusCode(), $command->getName());
            $this->assertStringContainsString("user $owner owns the data directory", $t->getErrorOutput());
            $this->assertStringContainsString('runs as user '.($owner + 1), $t->getErrorOutput());
            $this->assertUntouched(1);
        }

        $restore->uid = $owner;
        $t = $this->cli('lifeboat:restore', ['archive' => (string) $id, '--yes' => true], [], false, $restore);
        $this->assertSame(0, $t->getStatusCode(), $t->getErrorOutput());
    }

    /** FILES_DIR is checked on its own: a data directory we own does not excuse attachments owned by another. */
    public function testRestoreRefusesAnotherUsersFilesDir(): void
    {
        $owner = fileowner($this->files);
        if (fileowner('/') === $owner) {
            $this->markTestSkipped("Run as root, '/' is this user's own: the restore would write into it.");
        }
        $id = $this->backup();
        $this->setTitle('changed title');
        $restore = new ConsoleTestRestoreCommand($this->container);
        $restore->uid = $owner;
        $this->container['lifeboatEnv']->files = '/';
        $t = $this->cli('lifeboat:restore', ['archive' => (string) $id, '--yes' => true], [], false, $restore);
        $this->assertSame(2, $t->getStatusCode());
        $this->assertStringContainsString('user '.fileowner('/').' owns the attachments directory (data/files)', $t->getErrorOutput());
        $this->assertUntouched(1);
    }

    public function testFailureAfterTheLeaseShowsCodesAndDetailOnly(): void
    {
        $id = $this->backup();
        $failing = new class ($this->container) extends RestoreService {
            public function restore(int|string $archiveRef, ?Key $key, array $ackSkippedTables, ?int $userId, ?callable $onLeaseCode = null, ?callable $onPhase = null, bool $trustUnencrypted = false): RestoreReport
            {
                $onLeaseCode('ABCDEFGHJKMNPQRSTVWX');
                $this->container['lifeboatLog']->add('restore', 'fail', ['code' => 'database', 'phase' => 'files', 'safety' => 7, 'files' => ['failed' => 1], 'database' => 'not_restored', 'database_code' => 'disk_space', 'lease' => 'held'], null);
                throw new \PDOException("SQLSTATE[23000]: UNIQUE constraint failed: users.username 'row-secret-value'");
            }
        };
        unset($this->container['lifeboatRestore']);
        $this->container['lifeboatRestore'] = $failing;

        $t = $this->cli('lifeboat:restore', ['archive' => (string) $id, '--yes' => true]);
        $this->assertSame(1, $t->getStatusCode());
        $this->assertStringContainsString("error: database\n", $t->getErrorOutput());
        $this->assertStringContainsString('ABCDEFGHJKMNPQRSTVWX', $t->getErrorOutput(), 'the code is shown as soon as it exists');
        $out = $t->getDisplay();
        $this->assertStringContainsString('database: not_restored', $out);
        $this->assertStringContainsString('lease: held', $out);
        $this->assertStringContainsString('lifeboat:unlock', $out);
        $this->assertStringNotContainsString('row-secret-value', $out.$t->getErrorOutput());
        $this->assertStringNotContainsString('SQLSTATE', $out.$t->getErrorOutput());
    }

    public function testUnknownExposureWarnsInTheCliPreflight(): void
    {
        $this->container['lifeboatEnv']->root = $this->base;
        $id = $this->backup();
        unset($this->container['lifeboatRestore']);
        $this->container['lifeboatRestore'] = new RestoreService($this->container, fn () => null);

        $t = $this->cli('lifeboat:restore', ['archive' => (string) $id]);
        $this->assertMatchesRegularExpression('/warning[^\n]*Attachments are not served by the web server \(could not check\)/', $t->getDisplay());

        unset($this->container['lifeboatRestore']);
        $this->container['lifeboatRestore'] = new RestoreService($this->container, fn () => true);
        $t = $this->cli('lifeboat:restore', ['archive' => (string) $id]);
        $this->assertMatchesRegularExpression('/warning[^\n]*Attachments are not served by the web server\n/', $t->getDisplay());
    }
}
