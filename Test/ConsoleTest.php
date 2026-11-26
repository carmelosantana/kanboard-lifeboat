<?php
require_once __DIR__.'/support/LifeboatTestCase.php';

use Kanboard\Plugin\Lifeboat\Console\BackupCommand;
use Kanboard\Plugin\Lifeboat\Console\MigrateCommand;
use Kanboard\Plugin\Lifeboat\Console\RestoreCommand;
use Kanboard\Plugin\Lifeboat\Core\Crypto\ArchiveCipher;
use Kanboard\Plugin\Lifeboat\Core\Crypto\Key;
use Kanboard\Plugin\Lifeboat\Core\Crypto\KeyStore;
use Kanboard\Plugin\Lifeboat\Model\Lease;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use Kanboard\Plugin\Lifeboat\Model\LogModel;
use Kanboard\Plugin\Lifeboat\Model\MoveReport;
use Kanboard\Plugin\Lifeboat\Model\MoveService;
use Kanboard\Plugin\Lifeboat\Model\RestoreService;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/** The process seams a test sets: the uid (Task 11 M4), directory owners (R34) and whether stdin is a terminal (R33). */
trait ConsoleTestSeams
{
    public ?int $uid = null;
    /** @var array<string, int> directory => the owner the test pretends it has */
    public array $owners = [];
    public bool $tty = false;

    protected function processUid(): ?int
    {
        return $this->uid ?? parent::processUid();
    }

    protected function ownerOf(string $dir): int|false
    {
        return $this->owners[$dir] ?? parent::ownerOf($dir);
    }

    protected function stdinIsTty(InputInterface $input): bool
    {
        return $this->tty;
    }
}

final class ConsoleTestRestoreCommand extends RestoreCommand
{
    use ConsoleTestSeams;
}

final class ConsoleTestBackupCommand extends BackupCommand
{
    use ConsoleTestSeams;
}

/** lifeboat:migrate with the seams, and its hidden password prompt answered by the test. */
final class ConsoleTestMigrateCommand extends MigrateCommand
{
    use ConsoleTestSeams;

    /** @var list<string> the labels of the hidden prompts asked */
    public array $hidden = [];
    public string $hiddenAnswer = '';

    protected function askHidden(InputInterface $input, OutputInterface $output, string $label): string
    {
        $this->hidden[] = $label;

        return $this->hiddenAnswer;
    }
}

/** A log whose `restore fail` insert fails, as on a full disk (SQLite inserts fail while selects work). */
final class ConsoleTestFullDiskLog extends LogModel
{
    public function add(string $action, string $outcome, array $detail = [], ?int $userId = null): void
    {
        if ($action === 'restore' && $outcome === 'fail') {
            throw new \PDOException('SQLSTATE[HY000]: database or disk is full');
        }
        parent::add($action, $outcome, $detail, $userId);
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
        foreach (['lifeboat:backup', 'lifeboat:restore', 'lifeboat:unlock', 'lifeboat:migrate'] as $name) {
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

        // ... but not when the database references attachments: their directory is missing, which is an error.
        $db = $this->container['db'];
        foreach ([
            fn () => $db->table('task_has_files')->insert(['name' => 'a.txt', 'path' => 'tasks/1/x', 'task_id' => 1]),
            fn () => $db->table('project_has_files')->insert(['name' => 'b.txt', 'path' => 'projects/1/y', 'project_id' => 1]),
            fn () => $db->table('users')->eq('id', 1)->update(['avatar_path' => 'avatars/1/z']),
        ] as $n => $reference) {
            $db->table('task_has_files')->remove();
            $db->table('project_has_files')->remove();
            $db->table('users')->eq('id', 1)->update(['avatar_path' => null]);
            $reference();
            $t = $this->cli('lifeboat:backup');
            $this->assertSame(2, $t->getStatusCode(), "reference $n");
            $this->assertStringContainsString($this->files, $t->getErrorOutput());
            $this->assertStringContainsString('--no-files', $t->getErrorOutput());
            $this->assertCount(3, $this->archiveRows());
        }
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

    /** Ruling R36: data/lifeboat/ cannot be created: the code, then one worded line naming the directory. */
    public function testUnwritableLifeboatDirectoryIsWorded(): void
    {
        $id = $this->backup();
        self::rmTree($this->root);
        file_put_contents($this->root, 'a file where data/lifeboat/ should be');

        foreach ([['lifeboat:backup', [], 1], ['lifeboat:restore', ['archive' => (string) $id, '--yes' => true], 2]] as [$name, $args, $exit]) {
            $t = $this->cli($name, $args);
            $this->assertSame($exit, $t->getStatusCode(), $name);
            $this->assertStringStartsWith("error: archive_invalid\n", $t->getErrorOutput(), $name);
            $this->assertStringContainsString('data/lifeboat/', $t->getErrorOutput(), $name);
            $this->assertStringNotContainsString($this->base, $t->getErrorOutput(), $name);
        }
    }

    public function testUnencryptedRefusedWithoutFlag(): void
    {
        $name = $this->plainImport($this->backup());
        $this->setTitle('changed title');

        $t = $this->cli('lifeboat:restore', ['archive' => $name, '--yes' => true]);
        $this->assertSame(2, $t->getStatusCode());
        $this->assertStringStartsWith("error: unencrypted_untrusted\n", $t->getErrorOutput());
        $this->assertStringContainsString('restore it with --trust-unencrypted only if you built it yourself', $t->getErrorOutput());
        $this->assertSame(2, substr_count($t->getErrorOutput(), "\n"), 'one hint line');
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

    public function testValueFindingsBlockTheRestore(): void
    {
        // A SQLite archive into a MySQL Kanboard: users.api_access_token is VARCHAR(255), MySQL refuses longer.
        $this->container['db']->getConnection()->prepare('UPDATE users SET api_access_token = ? WHERE id = 1')->execute(['leaked'.str_repeat('x', 250)]);
        $id = $this->backup();
        $this->setTitle('changed title');
        $this->container['lifeboatEnv']->driverName = 'mysql';
        $archives = count($this->archiveRows());

        $t = $this->cli('lifeboat:restore', ['archive' => (string) $id, '--yes' => true]);

        $this->assertSame(2, $t->getStatusCode());
        $this->assertSame("error: length_exceeded\n", $t->getErrorOutput());
        $this->assertStringContainsString('[no     ] Every value fits its column here', $t->getDisplay());
        $this->assertStringContainsString('    users.api_access_token, row id 1', $t->getDisplay());
        $this->assertStringNotContainsString('leaked', $t->getDisplay());
        $this->assertUntouched($archives);
    }

    public function testPreflightPrintsSinglePrecisionColumns(): void
    {
        $report = new \Kanboard\Plugin\Lifeboat\Model\PreflightReport([], [], ['admin'], [], [], false, [],
            ['archive_id' => str_repeat('a', 32), 'created_at' => 1795000000, 'kanboard_version' => '1.2.47', 'source_engine' => 'mysql', 'includes_files' => false, 'files' => 0],
            ['currencies' => ['rate'], 'tasks' => ['time_estimated', 'time_spent']]);
        $output = new \Symfony\Component\Console\Output\BufferedOutput();
        $print = new ReflectionMethod(\Kanboard\Plugin\Lifeboat\Console\RestoreCommand::class, 'printReport');
        $print->invoke(new \Kanboard\Plugin\Lifeboat\Console\RestoreCommand($this->container), $output, $report);

        $text = $output->fetch();
        $this->assertStringContainsString("Columns compared at single precision (4-byte floats):\n  currencies: rate\n  tasks: time_estimated, time_spent\n", $text);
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
            $this->assertStringContainsString("data/lifeboat belongs to user $owner, the web server's user", $t->getErrorOutput());
            $this->assertStringContainsString('runs as user '.($owner + 1), $t->getErrorOutput());
            $this->assertUntouched(1);
        }

        $restore->uid = $owner;
        $t = $this->cli('lifeboat:restore', ['archive' => (string) $id, '--yes' => true], [], false, $restore);
        $this->assertSame(0, $t->getStatusCode(), $t->getErrorOutput());
    }

    /** R34: the owner of data/lifeboat (and FILES_DIR) decides; DATA_DIR only when neither exists yet. */
    public function testOwnerAnchorsOnTheLifeboatDirectory(): void
    {
        $uid = fileowner($this->files);
        $backup = new ConsoleTestBackupCommand($this->container);
        // DATA_DIR owned by root, say, with data/files the web server's (ours): allowed before Lifeboat ever ran.
        $this->assertDirectoryDoesNotExist($this->root);
        $backup->owners = [$this->base => $uid + 1];
        $t = $this->cli('lifeboat:backup', [], [], false, $backup);
        $this->assertSame(0, $t->getStatusCode(), $t->getErrorOutput());
        // ... and once data/lifeboat exists (ours), still allowed.
        $this->assertDirectoryExists($this->root);
        $t = $this->cli('lifeboat:backup', [], [], false, $backup);
        $this->assertSame(0, $t->getStatusCode(), $t->getErrorOutput());

        // A data/lifeboat of another user refuses even when DATA_DIR is ours.
        $backup->owners = [$this->root => $uid + 1];
        $t = $this->cli('lifeboat:backup', [], [], false, $backup);
        $this->assertSame(2, $t->getStatusCode());
        $this->assertStringContainsString('data/lifeboat belongs to user '.($uid + 1), $t->getErrorOutput());

        // Neither data/lifeboat nor data/files yet: DATA_DIR's owner decides.
        self::rmTree($this->root);
        self::rmTree($this->files);
        $backup->owners = [$this->base => $uid + 1];
        $t = $this->cli('lifeboat:backup', [], [], false, $backup);
        $this->assertSame(2, $t->getStatusCode());
        $this->assertStringContainsString('data/ belongs to user '.($uid + 1).", the web server's user", $t->getErrorOutput());
        $this->assertDirectoryDoesNotExist($this->root, 'nothing written');
    }

    /** The DATA_DIR-only fallback never lets root anchor on a root-owned DATA_DIR: root is not the web server's user. */
    public function testRootRefusedWhenOnlyARootOwnedDataDirExists(): void
    {
        self::rmTree($this->files);
        $this->assertDirectoryDoesNotExist($this->root);
        $backup = new ConsoleTestBackupCommand($this->container);
        $backup->uid = 0;
        $backup->owners = [$this->base => 0];
        $t = $this->cli('lifeboat:backup', [], [], false, $backup);
        $this->assertSame(2, $t->getStatusCode());
        $this->assertStringContainsString('runs as root', $t->getErrorOutput());
        $this->assertStringContainsString("Run it as the web server's user", $t->getErrorOutput());
        $this->assertDirectoryDoesNotExist($this->root, 'nothing written');

        // Another uid on a root-owned DATA_DIR is refused by the owner rule as before; root on a DATA_DIR it does
        // not own too.
        $backup->owners = [$this->base => 33];
        $t = $this->cli('lifeboat:backup', [], [], false, $backup);
        $this->assertSame(2, $t->getStatusCode());
        $this->assertStringContainsString('data/ belongs to user 33', $t->getErrorOutput());
    }

    /** R33: a secret flag with a terminal on stdin refuses (typed text would echo); nothing is read. */
    public function testSecretFlagsRefuseATerminal(): void
    {
        $id = $this->backup();
        $restore = new ConsoleTestRestoreCommand($this->container);
        $backup = new ConsoleTestBackupCommand($this->container);
        $restore->tty = $backup->tty = true;
        $cases = [
            [$backup, ['--passphrase-stdin' => true]],
            [$restore, ['archive' => (string) $id, '--passphrase-stdin' => true, '--yes' => true]],
            [$restore, ['archive' => (string) $id, '--key-stdin' => true, '--yes' => true]],
        ];
        foreach ($cases as [$command, $args]) {
            $t = $this->cli($command->getName(), $args, ['typed secret'], false, $command);
            $this->assertSame(2, $t->getStatusCode(), $command->getName());
            $this->assertStringContainsString('< passfile', $t->getErrorOutput());
            $this->assertStringContainsString('read -rs P', $t->getErrorOutput());
        }
        $this->assertCount(1, $this->archiveRows());
        $this->assertSame(['backup ok'], $this->actions());

        // A terminal without a secret flag is fine (the interactive yes).
        $t = $this->cli('lifeboat:restore', ['archive' => (string) $id, '--yes' => true], [], false, $restore);
        $this->assertSame(0, $t->getStatusCode(), $t->getErrorOutput());
    }

    /** FILES_DIR is checked on its own: a data directory we own does not excuse attachments owned by another. */
    public function testMissingFilesDirIsPrintedWithoutControlCharacters(): void
    {
        // Codex security review: FILES_DIR went to stderr unfiltered; a path with terminal escapes could rewrite
        // the admin's terminal.
        $this->container['lifeboatEnv']->files = $this->files."/missing\e]0;pwned\x07\e[2J";
        $this->container['db']->table('task_has_files')->insert(['name' => 'a.txt', 'path' => 'tasks/1/x', 'task_id' => 1]);
        $t = $this->cli('lifeboat:backup');
        $this->assertSame(2, $t->getStatusCode());
        $this->assertStringContainsString($this->files.'/missing', $t->getErrorOutput());
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x08\x0B-\x1F\x7F]/', $t->getErrorOutput());
    }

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
        $this->assertStringContainsString('data/files belongs to user '.fileowner('/').", the web server's user", $t->getErrorOutput());
        $this->assertUntouched(1);
    }

    public function testFailureAfterTheLeaseShowsThisRunsDetailOnly(): void
    {
        $this->container['configModel']->save(['application_url' => 'https://old.example.test/']);
        $id = $this->backup();
        $this->setTitle('changed title');
        // Another run's row says the lease was released: it must never stand in for this run's outcome.
        $this->container['lifeboatLog']->add('restore', 'fail', ['code' => 'verify_failed', 'phase' => 'copy', 'lease' => 'released', 'database' => 'restored'], null);
        // This run's own fail row cannot be written (full disk) ...
        unset($this->container['lifeboatLog']);
        $this->container['lifeboatLog'] = new ConsoleTestFullDiskLog($this->container);
        // ... and its COMMIT fails (a foreign key SQLite checks only then): an ambiguous failure, the lease stays held.
        $this->container['db']->getConnection()->exec("CREATE TRIGGER lb_late AFTER UPDATE ON settings WHEN NEW.option = 'application_url'
            BEGIN INSERT INTO subtasks (title, task_id) VALUES ('orphan-row-value', 99999); END");

        $t = $this->cli('lifeboat:restore', ['archive' => (string) $id, '--yes' => true]);
        $this->assertSame(1, $t->getStatusCode());
        $this->assertStringContainsString("error: database\n", $t->getErrorOutput());
        $this->assertMatchesRegularExpression('/unlock code[^\n]*: [0-9A-Z]{20}\n/', $t->getErrorOutput(), 'the code is shown as soon as it exists');
        $out = $t->getDisplay();
        $this->assertStringContainsString('phase: copy', $out);
        $this->assertStringContainsString('lease: held', $out);
        $this->assertStringNotContainsString('lease: released', $out);
        $this->assertStringNotContainsString('database: restored', $out);
        $this->assertStringContainsString('lifeboat:unlock', $out);
        $this->assertTrue($this->container['lifeboatLease']->held());
        foreach (['FOREIGN KEY', 'SQLSTATE', 'orphan-row-value', 'disk is full'] as $leak) {
            $this->assertStringNotContainsString($leak, $out.$t->getErrorOutput());
        }
    }

    /** Ruling R35: archive columns the target lacks are listed in the CLI pre-flight. */
    public function testPreflightListsDroppedColumns(): void
    {
        $pdo = $this->container['db']->getConnection();
        $pdo->exec('ALTER TABLE tasks ADD COLUMN lb_old_col TEXT');
        $id = $this->backup();
        $pdo->exec('ALTER TABLE tasks DROP COLUMN lb_old_col');

        $t = $this->cli('lifeboat:restore', ['archive' => (string) $id]);

        $this->assertStringContainsString("Archive columns this Kanboard lacks (their values are not restored):\n  tasks: lb_old_col\n", $t->getDisplay());
    }

    /** A failure about one table names it (an identifier, never a row value) after the code. */
    public function testFailureNamesItsTable(): void
    {
        $id = $this->backup();
        $this->setTitle('changed title');
        // The copy lands, then a trigger changes it: the verifier refuses before the commit.
        $this->container['db']->getConnection()->exec("CREATE TRIGGER lb_tamper AFTER INSERT ON tasks
            BEGIN UPDATE tasks SET title = 'tampered-row-value' WHERE id = NEW.id; END");

        $t = $this->cli('lifeboat:restore', ['archive' => (string) $id, '--yes' => true]);
        $this->assertSame(1, $t->getStatusCode());
        $this->assertStringContainsString("error: verify_failed\ntable: tasks\n", $t->getErrorOutput());
        $this->assertStringNotContainsString('tampered-row-value', $t->getDisplay().$t->getErrorOutput());
        $this->assertSame('changed title', $this->title(), 'rolled back');
    }

    /** Archive-derived names are shown as text: no console markup, no control characters. */
    public function testArchiveStringsAreEscaped(): void
    {
        // C0 (ESC, BEL) and UTF-8 C1 controls (U+009B CSI, U+0085 NEL) are all dropped.
        $this->container['db']->table('users')->insert(['username' => "<error>evil</error>\x1b[31m\x07\u{9B}2J\u{85}end", 'password' => 'x', 'role' => 'app-admin', 'is_active' => 1]);
        $id = $this->backup();
        $t = $this->cli('lifeboat:restore', ['archive' => (string) $id]);
        $this->assertStringContainsString('<error>evil</error>[31m2Jend', $t->getDisplay());
        $this->assertStringNotContainsString("\x1b", $t->getDisplay());
        $this->assertStringNotContainsString("\x07", $t->getDisplay());
        $this->assertStringNotContainsString("\u{9B}", $t->getDisplay());
        $this->assertStringNotContainsString("\u{85}", $t->getDisplay());

        // Invalid UTF-8 cannot rebuild a C1 control once a C0 byte between its halves is gone, and a lone 8-bit
        // C1 byte never passes. (A backup refuses invalid UTF-8, so text() is called directly.)
        $text = new \ReflectionMethod(RestoreCommand::class, 'text');
        foreach (["\xC2\x07\x9B", "\xC2\xC2\x9B\x9B", "\x9B2J", "a\xC2\x1b\x85b"] as $hostile) {
            $out = $text->invoke(null, $hostile);
            $this->assertTrue(mb_check_encoding($out, 'UTF-8'), bin2hex($hostile));
            $this->assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F\x{80}-\x{9F}]/u', $out, bin2hex($hostile));
            $this->assertStringNotContainsString("\x9B", $out, bin2hex($hostile));
        }
        $this->assertSame('café ¢5 €9', $text->invoke(null, 'café ¢5 €9'));
    }

    /** R32: the spec's inner name (`.zip`) is also addressable in import/; the content still decides. */
    public function testImportAcceptsThePlainZipName(): void
    {
        $id = $this->backup();
        $lbx = $this->plainImport($id);
        $import = $this->container['lifeboatPaths']->import();
        rename($import.'/'.$lbx, $import.'/lifeboat-20261125T120000Z-00112233445566ff.zip');
        $this->setTitle('changed title');

        $t = $this->cli('lifeboat:restore', ['archive' => 'lifeboat-20261125T120000Z-00112233445566ff.zip', '--yes' => true]);
        $this->assertSame(2, $t->getStatusCode());
        $this->assertStringStartsWith("error: unencrypted_untrusted\n", $t->getErrorOutput(), 'a .zip name is no trust');
        $t = $this->cli('lifeboat:restore', ['archive' => 'lifeboat-20261125T120000Z-00112233445566ff.zip', '--trust-unencrypted' => true, '--yes' => true]);
        $this->assertSame(0, $t->getStatusCode(), $t->getErrorOutput());
        $this->assertSame('archived title', $this->title());

        // An encrypted archive under a .zip name opens as encrypted (no warning), by its content.
        $name = basename($this->container['lifeboatArchives']->pathOf($id));
        copy($this->root.'/archives/'.$name, $import.'/lifeboat-20261125T120000Z-aaaaaaaaaaaaaaaa.zip');
        $this->setTitle('changed title');
        $t = $this->cli('lifeboat:restore', ['archive' => 'lifeboat-20261125T120000Z-aaaaaaaaaaaaaaaa.zip', '--yes' => true]);
        $this->assertSame(0, $t->getStatusCode(), $t->getErrorOutput());
        $this->assertStringNotContainsString(self::WARNING, $t->getDisplay());
        $this->assertSame('archived title', $this->title());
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

    // --- lifeboat:migrate (Task 19) ----------------------------------------------------------------------------

    private const MOVE_TARGET = ['driver' => 'sqlite', 'filename' => 'moved.sqlite'];

    private function migrate(array $args = [], array $stdin = [], bool $interactive = false, ?ConsoleTestMigrateCommand $command = null): CommandTester
    {
        $this->container['lifeboatEnv']->data = $this->base;
        $this->container['lifeboatEnv']->pluginList ??= [];

        return $this->cli('lifeboat:migrate', $args, $stdin, $interactive, $command ?? new ConsoleTestMigrateCommand($this->container));
    }

    private function movedTitle(): string|false
    {
        return (new PDO('sqlite:'.$this->base.'/moved.sqlite'))->query('SELECT title FROM tasks WHERE id = 1')->fetchColumn();
    }

    private function moveIdentity(): string
    {
        return 'sqlite:'.realpath($this->base).'/moved.sqlite';
    }

    public function testMigrateHasNoDsnOption(): void
    {
        // Spec: Flows → Move, step 1: never a --to=<DATABASE_URL> (shell history, process lists).
        $this->assertTrue($this->container['cli']->has('lifeboat:migrate'));
        $definition = $this->container['cli']->get('lifeboat:migrate')->getDefinition();
        $this->assertFalse($definition->hasOption('to'));
        $this->assertFalse($definition->hasOption('dsn'));
        $this->assertSame(['target-file', 'no-lease', 'yes'], array_keys($definition->getOptions()));
        $this->assertSame([], $definition->getArguments(), 'no argument takes a URL either');
    }

    public function testTargetFileMustBe0600(): void
    {
        $file = $this->base.'/target.json';
        file_put_contents($file, json_encode(self::MOVE_TARGET));
        symlink($file, $this->base.'/link.json');
        foreach ([0644 => $file, 0640 => $file, 0400 => $file, 0600 => $this->base.'/link.json'] as $mode => $path) {
            chmod($file, $mode);
            $t = $this->migrate(['--target-file' => $path, '--yes' => true]);
            $this->assertSame(2, $t->getStatusCode(), sprintf('%o %s', $mode, basename($path)));
            $this->assertStringContainsString('0600', $t->getErrorOutput());
        }
        $this->assertFileDoesNotExist($this->base.'/moved.sqlite');
        $this->assertNotContains('migrate fail', $this->actions());

        chmod($file, 0600);
        $t = $this->migrate(['--target-file' => $file, '--yes' => true]);
        $this->assertSame(0, $t->getStatusCode(), $t->getErrorOutput());
        $this->assertSame('archived title', $this->movedTitle());
    }

    public function testMigrateReadsStdinAndPrintsTheConfigLines(): void
    {
        $t = $this->migrate(['--yes' => true], [json_encode(self::MOVE_TARGET)]);

        $this->assertSame(0, $t->getStatusCode(), $t->getErrorOutput());
        $display = $t->getDisplay();
        $this->assertStringContainsString('Target: sqlite '.$this->moveIdentity(), $display, 'the identity, to the admin');
        $this->assertMatchesRegularExpression('/One-time unlock code \(write it down, it is shown only once\): [0-9A-Z]{20}\n/', $t->getErrorOutput());
        $this->assertStringContainsString("define('DB_DRIVER', 'sqlite');\ndefine('DB_FILENAME', '".realpath($this->base)."/moved.sqlite');\n", $display);
        $this->assertStringContainsString("DB_DRIVER=sqlite\nDB_FILENAME=".realpath($this->base)."/moved.sqlite\n", $display);
        $this->assertSame('archived title', $this->movedTitle());
        $this->assertSame('migrate ok', $this->actions()[count($this->actions()) - 1]);
        $this->assertStringNotContainsString('moved.sqlite', json_encode($this->logRows()), 'ruling R45: the identity is never logged');
    }

    public function testMigrateNeedsYesOrATerminal(): void
    {
        $t = $this->migrate([], [json_encode(self::MOVE_TARGET)]);

        $this->assertSame(2, $t->getStatusCode());
        $this->assertStringContainsString('--yes', $t->getErrorOutput());
        $this->assertFileDoesNotExist($this->base.'/moved.sqlite');
        $this->assertNotContains('migrate ok', $this->actions());
    }

    public function testMigrateAsksAtATerminal(): void
    {
        $command = new ConsoleTestMigrateCommand($this->container);
        $command->tty = true;
        $t = $this->migrate([], ['sqlite', 'moved.sqlite', 'no'], true, $command);
        $this->assertSame(2, $t->getStatusCode());
        $this->assertFileDoesNotExist($this->base.'/moved.sqlite');

        $t = $this->migrate(['--no-lease' => true], ['sqlite', 'moved.sqlite', 'yes'], true, $command);
        $this->assertSame(0, $t->getStatusCode(), $t->getErrorOutput());
        $this->assertSame('archived title', $this->movedTitle());
        $this->assertStringNotContainsString('unlock code', $t->getErrorOutput(), '--no-lease: no lease, no code');
        $this->assertSame([], $command->hidden, 'SQLite asks no password');

        // A server target's password comes from the hidden prompt, never echoed.
        $command->hiddenAnswer = 'Pa55-from-the-prompt';
        $t = $this->migrate([], ['mysql', 'db.example.test', '3306', 'kanboard', 'kb'], true, $command);
        $this->assertSame(['Password (not shown): '], $command->hidden);
        $this->assertSame(2, $t->getStatusCode());
        $this->assertSame("error: target_unreachable\n".\Kanboard\Plugin\Lifeboat\Model\ErrorText::code('target_unreachable')."\n", $t->getErrorOutput());
        $this->assertStringNotContainsString('Pa55', $t->getDisplay().$t->getErrorOutput());
    }

    public function testMigrateRefusesSettingsItDoesNotKnow(): void
    {
        foreach ([['dsn' => 'mysql://u:p@h/db'] + self::MOVE_TARGET, ['driver' => 'mssql'], ['filename' => '../moved.sqlite'] + self::MOVE_TARGET, [self::MOVE_TARGET]] as $settings) {
            $t = $this->migrate(['--yes' => true], [json_encode($settings)]);
            $this->assertSame(2, $t->getStatusCode(), json_encode($settings));
            $this->assertStringContainsString('connection settings', $t->getErrorOutput());
            $this->assertStringNotContainsString('mysql://', $t->getDisplay().$t->getErrorOutput());
        }
        $t = $this->migrate(['--yes' => true], ['{not json']);
        $this->assertSame(2, $t->getStatusCode());
        $this->assertFileDoesNotExist($this->base.'/moved.sqlite');
    }

    public function testMigrateErrorMidRunShowsOnlyItsWording(): void
    {
        // A plugin migration that throws (its own name: a process loads one version of a plugin's schema) part-way through the build: its message goes nowhere.
        mkdir($this->base.'/plugins/Widget/Schema', 0700, true);
        file_put_contents($this->base.'/plugins/Widget/Schema/Sqlite.php', "<?php\nnamespace Kanboard\\Plugin\\Widget\\Schema;\n\nuse PDO;\n\nconst VERSION = 1;\n\nfunction version_1(PDO \$pdo)\n{\n    throw new \\RuntimeException('migration failed at /srv/secret-path');\n}\n");
        $this->container['lifeboatEnv']->pluginsPath = $this->base.'/plugins';
        $this->container['lifeboatEnv']->pluginList = [['name' => 'Widget', 'version' => '1.0.0', 'has_tables' => true]];

        $t = $this->migrate(['--yes' => true], [json_encode(self::MOVE_TARGET)]);

        $this->assertSame(1, $t->getStatusCode());
        $this->assertStringContainsString("\nerror: error\n", $t->getErrorOutput());
        $this->assertStringContainsString('error code: error', $t->getErrorOutput());
        $this->assertStringContainsString("phase: build\ntarget: left_as_is\n", $t->getDisplay());
        $this->assertStringContainsString(\Kanboard\Plugin\Lifeboat\Model\ErrorText::targetState('left_as_is'), $t->getDisplay());
        $this->assertStringNotContainsString('migration failed', $t->getDisplay().$t->getErrorOutput());
        $this->assertStringNotContainsString('secret-path', $t->getDisplay().$t->getErrorOutput());
    }

    public function testMigratePrintsTheReasonNextToTheCode(): void
    {
        // Ruling T18 M1: target_is_source {reason: identity_changed} reads apart from "the target is the live DB".
        unset($this->container['lifeboatMove']);
        $this->container['lifeboatMove'] = new class ($this->container) extends MoveService {
            public function run(array $targetSettings, string $confirmedIdentity, bool $lease, ?int $userId, ?callable $onLeaseCode = null, ?callable $onPhase = null, ?callable $onFailure = null): MoveReport
            {
                $onFailure(['code' => 'target_is_source', 'phase' => 'target', 'target_state' => 'untouched']);

                throw new LifeboatException('target_is_source', ['reason' => 'identity_changed']);
            }
        };

        $t = $this->migrate(['--yes' => true], [json_encode(self::MOVE_TARGET)]);

        $this->assertSame(1, $t->getStatusCode());
        $this->assertSame("error: target_is_source (identity_changed)\n".\Kanboard\Plugin\Lifeboat\Model\ErrorText::code('target_is_source', ['reason' => 'identity_changed'])."\n", $t->getErrorOutput());
        $this->assertStringContainsString("phase: target\ntarget: untouched\n", $t->getDisplay());
    }

    public function testMigrateHonoursTheLease(): void
    {
        $this->container['lifeboatLease']->acquire('restore', 1);
        $t = $this->migrate(['--yes' => true], [json_encode(self::MOVE_TARGET)]);

        $this->assertSame(75, $t->getStatusCode());
        $this->assertSame("error: lease_held\n", $t->getErrorOutput());
        $this->assertFileDoesNotExist($this->base.'/moved.sqlite');
    }

    public function testMigratePreflightRefusalListsItsRowsInMoveWording(): void
    {
        // Ruling R50 / Decision 13: stderr names table, column and id under the move's wording.
        unset($this->container['lifeboatMove']);
        $this->container['lifeboatMove'] = new class ($this->container) extends MoveService {
            public function run(array $targetSettings, string $confirmedIdentity, bool $lease, ?int $userId, ?callable $onLeaseCode = null, ?callable $onPhase = null, ?callable $onFailure = null): MoveReport
            {
                $onFailure(['code' => 'length_exceeded', 'phase' => 'preflight', 'target_state' => 'left_as_is']);

                throw new LifeboatException('length_exceeded', ['findings' => [
                    ['code' => 'length_exceeded', 'table' => 'tasks', 'column' => 'title', 'id' => 7],
                    ['code' => 'length_exceeded', 'table' => 'users', 'column' => 'name', 'id' => 3, 'reason' => 'trailing_space'],
                ], 'truncated' => false]);
            }
        };

        $t = $this->migrate(['--yes' => true], [json_encode(self::MOVE_TARGET)]);

        $this->assertSame(1, $t->getStatusCode());
        $this->assertStringStartsWith("error: length_exceeded\n".\Kanboard\Plugin\Lifeboat\Model\ErrorText::code('length_exceeded', ['op' => 'move'])."\n  tasks.title, row id 7\n  users.name, row id 3 ", $t->getErrorOutput());
        foreach (['archive', 'restore', 'Tick', 'pre-flight lists'] as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $t->getErrorOutput().$t->getDisplay(), $word);
        }
    }

    public function testMigrateNamesInvalidUtf8NeverShowsIt(): void
    {
        $this->container['db']->getConnection()->prepare('UPDATE tasks SET title = ? WHERE id = 1')->execute(["lb-secret-value\xff"]);

        $t = $this->migrate(['--yes' => true], [json_encode(self::MOVE_TARGET)]);

        $this->assertSame(1, $t->getStatusCode());
        $this->assertStringContainsString("\nerror: invalid_utf8\n".\Kanboard\Plugin\Lifeboat\Model\ErrorText::code('invalid_utf8', ['op' => 'move'])."\n  tasks.title, row id 1\n", $t->getErrorOutput());
        $all = $t->getErrorOutput().$t->getDisplay().json_encode($this->logRows());
        $this->assertStringNotContainsString('lb-secret-value', $all);
        foreach (['archive', 'restore'] as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $t->getErrorOutput().$t->getDisplay(), $word);
        }
    }

    public function testEmptyTargetFileIsRefused(): void
    {
        // Task 19 review M9: `--target-file=` never falls back to stdin.
        $t = $this->migrate(['--target-file' => '', '--yes' => true], [json_encode(self::MOVE_TARGET)]);

        $this->assertSame(2, $t->getStatusCode());
        $this->assertStringContainsString('--target-file', $t->getErrorOutput());
        $this->assertFileDoesNotExist($this->base.'/moved.sqlite');
        $this->assertNotContains('migrate ok', $this->actions());
    }

    public function testTargetFileThatIsNotARegularFileIsRefused(): void
    {
        // Task 19 review M6: the 0600 check and the read are one open handle; a directory or FIFO is refused too.
        mkdir($this->base.'/dir.json', 0700);
        chmod($this->base.'/dir.json', 0600);
        posix_mkfifo($this->base.'/fifo.json', 0600);
        foreach (['dir.json', 'fifo.json', 'missing.json'] as $name) {
            $t = $this->migrate(['--target-file' => $this->base.'/'.$name, '--yes' => true]);
            $this->assertSame(2, $t->getStatusCode(), $name);
            $this->assertStringContainsString('0600', $t->getErrorOutput(), $name);
        }
        chmod($this->base.'/dir.json', 0700);
        unlink($this->base.'/fifo.json');
        $this->assertFileDoesNotExist($this->base.'/moved.sqlite');
    }

    public function testMigrateSaysWhenTheLeaseIsStillHeldAfterAFailure(): void
    {
        // Task 19 review M1: the site stays in maintenance; the admin is told, and how to clear it.
        unset($this->container['lifeboatMove']);
        $this->container['lifeboatMove'] = new class ($this->container) extends MoveService {
            public function run(array $targetSettings, string $confirmedIdentity, bool $lease, ?int $userId, ?callable $onLeaseCode = null, ?callable $onPhase = null, ?callable $onFailure = null): MoveReport
            {
                $onFailure(['code' => 'invalid_utf8', 'phase' => 'copy', 'target_state' => 'left_as_is', 'lease' => 'held']);

                throw new LifeboatException('invalid_utf8', ['table' => 'tasks', 'row' => 1]);
            }
        };

        $t = $this->migrate(['--yes' => true], [json_encode(self::MOVE_TARGET)]);

        $this->assertSame(1, $t->getStatusCode());
        $this->assertStringContainsString("phase: copy\ntarget: left_as_is\nlease: held\n", $t->getDisplay());
        $this->assertStringContainsString('./cli lifeboat:unlock', $t->getDisplay());
    }

    public function testMigrateReportListsSinglePrecisionColumns(): void
    {
        // Task 19 review M2: as the restore's CLI does (Decision 13, last clause).
        unset($this->container['lifeboatMove']);
        $this->container['lifeboatMove'] = new class ($this->container) extends MoveService {
            public function run(array $targetSettings, string $confirmedIdentity, bool $lease, ?int $userId, ?callable $onLeaseCode = null, ?callable $onPhase = null, ?callable $onFailure = null): MoveReport
            {
                $preflight = new \Kanboard\Plugin\Lifeboat\Model\PreflightReport([], [], [], [], [], false, [], [], ['subtask_time_tracking' => ['time_spent'], 'tasks' => ['time_estimated', 'time_spent']]);

                return new MoveReport('sqlite', 'mysql', ['tasks'], 2.5, $this->configLines($targetSettings), [], $lease, $preflight);
            }
        };

        $t = $this->migrate(['--yes' => true], [json_encode(self::MOVE_TARGET)]);

        $this->assertSame(0, $t->getStatusCode(), $t->getErrorOutput());
        $this->assertStringContainsString('in 2.5 s.', $t->getDisplay());
        $this->assertStringContainsString("Columns compared at single precision (4-byte floats):\n  subtask_time_tracking: time_spent\n  tasks: time_estimated, time_spent\n", $t->getDisplay());
    }

    public function testMigrateReportListsTheColumnsNotCopied(): void
    {
        // Final review M1 / ruling R35: columns the target has no place for are shown, never dropped silently.
        $this->container['db']->getConnection()->exec('ALTER TABLE tasks ADD COLUMN lb_legacy_note TEXT');
        $this->container['db']->getConnection()->exec("UPDATE tasks SET lb_legacy_note = 'kept in the source'");

        $t = $this->migrate(['--yes' => true], [json_encode(self::MOVE_TARGET)]);

        $this->assertSame(0, $t->getStatusCode(), $t->getErrorOutput());
        $this->assertStringContainsString("Columns not copied (the target has no such column):\n  tasks: lb_legacy_note\n", $t->getDisplay());
    }
}
