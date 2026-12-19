<?php
namespace Kanboard\Plugin\Lifeboat\Console;

use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `./cli lifeboat:backup [--no-files] [--passphrase-stdin]` (spec: Flows → Backup): one manual backup through
 * BackupService, then `archive <id> <filename> <bytes>` on stdout. A passphrase comes from the first line of
 * stdin, never from argv (where `ps` and shell history would see it). Refuses when run as another user than the
 * web server's user (BaseCommand::ownerMatches). Before the first upload there is no data/files: when the database
 * references no attachment (task/project files, avatars) the backup is then database only and says so on stderr;
 * when it does, the missing directory is refused with its path, never silently skipped.
 */
class BackupCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this->setName('lifeboat:backup')
            ->setDescription('Back up the Kanboard database and attachments into an encrypted Lifeboat archive')
            ->addOption('no-files', null, InputOption::VALUE_NONE, 'Database only, without attachments')
            ->addOption('passphrase-stdin', null, InputOption::VALUE_NONE, 'Encrypt with a passphrase read from the first line of stdin instead of the instance key');
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->ownerMatches($output)) {
            return self::EXIT_REFUSED;
        }
        $passphrase = null;
        if ($input->getOption('passphrase-stdin')) {
            $passphrase = $this->secretFromStdin($input, $output, '--passphrase-stdin');
            if ($passphrase === false) {
                return self::EXIT_REFUSED;
            }
            if ($passphrase === null || $passphrase === '') {
                self::stderr($output)->writeln('Refused: --passphrase-stdin needs the passphrase on the first line of stdin. Nothing was changed.');

                return self::EXIT_REFUSED;
            }
        }
        $wanted = !$input->getOption('no-files');
        try {
            $includeFiles = $this->container['lifeboatBackup']->withAttachments($wanted);
        } catch (LifeboatException) {
            // The database names attachments but their directory is gone: a backup without them would lose data.
            self::stderr($output)->writeln(sprintf('Refused: the database references attachments, but the attachments directory (FILES_DIR: %s) does not exist. Fix FILES_DIR, or back up the database alone with --no-files. Nothing was changed.', self::text($this->container['lifeboatEnv']->filesDir())));

            return self::EXIT_REFUSED;
        } catch (\Throwable $e) {
            return self::fail($output, $e, self::EXIT_FAILED);
        }
        if ($wanted && !$includeFiles) {
            // Kanboard creates data/files on the first upload; until then there is nothing to include.
            self::stderr($output)->writeln('No attachments directory (data/files) yet: database only.');
        }
        try {
            $id = $this->container['lifeboatBackup']->create($includeFiles, $passphrase, 'manual', null);
            unset($passphrase);
            $row = $this->container['lifeboatArchives']->get($id);
        } catch (\Throwable $e) {
            return self::fail($output, $e, self::EXIT_FAILED);
        }
        $output->writeln(sprintf('archive %d %s %d', $id, $row['filename'], (int) $row['size']));

        return 0;
    }
}
