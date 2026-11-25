<?php
namespace Kanboard\Plugin\Lifeboat\Console;

use Kanboard\Plugin\Lifeboat\Core\Crypto\Key;
use Kanboard\Plugin\Lifeboat\Model\PreflightReport;
use Kanboard\Plugin\Lifeboat\Model\RestoreService;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `./cli lifeboat:restore <archive> [--passphrase-stdin] [--key-stdin] [--ack-skip=<table>,...]
 * [--trust-unencrypted] [--yes]` (spec: Flows → Restore; Decision 17). RestoreService does the work; the lease,
 * the unlock code and the log are the web restore's.
 *
 * <archive> is an archive id, or the bare name of a file in DATA_DIR/lifeboat/import/ (RestoreService checks it
 * with the web import's rules: archive-name pattern, regular file, no symlink, no path). The command:
 *  1. refuses when this process's user does not own DATA_DIR and FILES_DIR (BaseCommand::ownerMatches);
 *  2. reads the passphrase or the instance key (64 hex) from stdin, never argv;
 *  3. prints the pre-flight report the web shows; a plain zip refuses with unencrypted_untrusted unless
 *     --trust-unencrypted, which prints the full-control warning (and the restore logs it);
 *  4. needs --yes, or `yes` typed at a terminal; with neither it refuses (no terminal: never asks);
 *  5. restores, printing the one-time unlock code to stderr the moment the lease is taken (never stored or
 *     logged), then the report; on a failure, the code and what the log says about the database and the lease.
 */
class RestoreCommand extends BaseCommand
{
    public const UNENCRYPTED_WARNING = 'An unencrypted archive gives whoever made it full control of this Kanboard.';
    private const ARCHIVE_ID = '/^[1-9][0-9]{0,9}$/D';

    protected function configure(): void
    {
        $this->setName('lifeboat:restore')
            ->setDescription('Restore a Lifeboat archive into the current database (a safety backup is taken first)')
            ->addArgument('archive', InputArgument::REQUIRED, 'An archive id, or the file name of an archive in data/lifeboat/import/')
            ->addOption('passphrase-stdin', null, InputOption::VALUE_NONE, 'Read the archive\'s passphrase from the first line of stdin')
            ->addOption('key-stdin', null, InputOption::VALUE_NONE, 'Read the instance key (64 hex) of the Kanboard that made the archive from the first line of stdin')
            ->addOption('ack-skip', null, InputOption::VALUE_REQUIRED, 'Comma-separated tables no installed plugin owns, to skip')
            ->addOption('trust-unencrypted', null, InputOption::VALUE_NONE, 'Accept an unencrypted archive (a zip built by hand)')
            ->addOption('yes', null, InputOption::VALUE_NONE, 'Confirm without asking');
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->ownerMatches($output)) {
            return self::EXIT_REFUSED;
        }
        $arg = (string) $input->getArgument('archive');
        $ref = preg_match(self::ARCHIVE_ID, $arg) ? (int) $arg : $arg;
        $ack = array_values(array_filter(array_map('trim', explode(',', (string) $input->getOption('ack-skip'))), fn ($t) => $t !== ''));
        $trust = (bool) $input->getOption('trust-unencrypted');
        if ($input->getOption('passphrase-stdin') && $input->getOption('key-stdin')) {
            self::stderr($output)->writeln('Refused: give --passphrase-stdin or --key-stdin, not both. Nothing was changed.');

            return self::EXIT_REFUSED;
        }
        $secret = $input->getOption('passphrase-stdin') || $input->getOption('key-stdin') ? (self::stdinLine($input) ?? '') : null;

        $service = $this->service();
        try {
            $plain = !$service->encrypted($ref);
            if ($plain && $trust) {
                $output->writeln('<comment>'.self::UNENCRYPTED_WARNING.'</comment>');
            }
            $key = $plain ? null : $this->key($ref, $input->getOption('passphrase-stdin') ? $secret : null, $input->getOption('key-stdin') ? $secret : null);
            unset($secret);
            $report = $service->preflight($ref, $key, $trust);
        } catch (\Throwable $e) {
            return self::fail($output, $e, self::EXIT_REFUSED);
        }

        $this->printReport($output, $report);
        $blocking = $report->firstBlocking($ack);
        if ($blocking !== null) {
            self::stderr($output)->writeln('error: '.$blocking['id']);

            return self::EXIT_REFUSED;
        }
        if (!$this->confirmed($input, $output)) {
            return self::EXIT_REFUSED;
        }

        $leased = false;
        try {
            $result = $service->restore(
                $ref,
                $key,
                $ack,
                null,
                function (#[\SensitiveParameter] string $code) use ($output, &$leased): void {
                    $leased = true;
                    self::stderr($output)->writeln('Maintenance lease taken. One-time unlock code (write it down, it is shown only once): '.$code);
                },
                fn (string $phase) => $output->writeln('… '.$phase),
                $trust,
            );
        } catch (\Throwable $e) {
            $exit = self::fail($output, $e, self::EXIT_FAILED);
            $this->printFailure($output, $leased);

            return $exit;
        }

        $output->writeln(sprintf('Restore done. Safety backup: archive %d. Tables replaced: %d. Attachments restored: %d.', $result->safetyArchiveId, count($result->tables), $result->filesRestored));
        foreach ($result->warnings as $warning) {
            $output->writeln('warning: '.$warning);
        }
        $output->writeln(e('Every session has ended. Log in with the archive\'s credentials.'));
        $output->writeln(e('Consider regenerating the API and webhook tokens in Settings: the archive\'s are active now.'));

        return 0;
    }

    // --- Helpers ---------------------------------------------------------------------------------------------

    private function key(int|string $ref, #[\SensitiveParameter] ?string $passphrase, #[\SensitiveParameter] ?string $hex): ?Key
    {
        if ($passphrase === '' || ($hex !== null && trim($hex) === '')) {
            // The flag was given with nothing on stdin: say which secret is missing rather than try without it.
            throw new \Kanboard\Plugin\Lifeboat\Core\LifeboatException('key_missing');
        }

        return $this->service()->keyFrom($ref, $passphrase, $hex);
    }

    /** The Restore tab's pre-flight, as text: the archive, the checklist, who gets control, the unowned tables. */
    private function printReport(OutputInterface $output, PreflightReport $report): void
    {
        $r = $report->toArray();
        $labels = PreflightReport::checkLabels();
        $output->writeln(e('Pre-flight'));
        $output->writeln(sprintf(
            'Archive made %s with Kanboard %s on %s. %s',
            gmdate('Y-m-d H:i \U\T\C', (int) $r['archive']['created_at']),
            $r['archive']['kanboard_version'],
            $r['archive']['source_engine'],
            $r['archive']['includes_files'] ? sprintf('It holds %d attachment file(s).', (int) $r['archive']['files']) : 'It holds no attachments.',
        ));
        foreach ($r['checks'] as $check) {
            $warning = ($check['detail']['level'] ?? null) === 'warning';
            $status = $check['ok'] ? 'yes' : ($warning ? 'warning' : 'no');
            $output->writeln(sprintf('  [%-7s] %s', $status, $labels[$check['id']] ?? $check['id']));
        }
        if ($report->noUsableAdmin) {
            $output->writeln(e('The archive has no active admin with a local password. After the restore you may not be able to log in with a password.'));
        }
        $output->writeln(e('Restoring this archive gives whoever made it full control of this Kanboard.').' '.e('Its users, passwords, 2FA secrets and API tokens replace the current ones, and every session ends, yours included. Log in afterwards with the archive\'s credentials.'));
        $output->writeln(e('Admins in the archive:').' '.($r['admins'] === [] ? e('none') : implode(', ', $r['admins'])));
        $output->writeln(e('Users with an API token or 2FA:').' '.($r['token_users'] === [] ? e('none') : implode(', ', $r['token_users'])));
        $output->writeln(e('Credential settings in the archive:').' '.($r['credential_settings'] === [] ? e('none') : implode(', ', $r['credential_settings'])));
        if ($r['unowned_tables'] !== []) {
            $output->writeln('Tables no installed plugin owns:');
            foreach ($r['unowned_tables'] as $table => $plugin) {
                $output->writeln('  '.$table.($plugin !== null ? ' ('.$plugin.')' : ''));
            }
            $output->writeln('To skip them, add --ack-skip='.implode(',', array_keys($r['unowned_tables'])));
        }
    }

    /** --yes, or `yes` typed at a terminal. Without a terminal and without --yes it never asks. */
    private function confirmed(InputInterface $input, OutputInterface $output): bool
    {
        if ($input->getOption('yes')) {
            return true;
        }
        $stream = $input instanceof StreamableInputInterface ? $input->getStream() : null;
        if (!$input->isInteractive() || ($stream === null && !stream_isatty(STDIN))) {
            self::stderr($output)->writeln('Refused: add --yes, or run this from a terminal and type yes. Nothing was changed.');

            return false;
        }
        $output->write('Type yes to restore this archive: ');
        if (self::stdinLine($input) !== 'yes') {
            $output->writeln('Not confirmed. Nothing was changed.');

            return false;
        }

        return true;
    }

    /** After a failed run: what the restore's log row says about the database and the lease (codes only). */
    private function printFailure(OutputInterface $output, bool $leased): void
    {
        if (!$leased) {
            $output->writeln('Nothing was changed.');

            return;
        }
        try {
            $row = $this->container['lifeboatLog']->latest('restore');
            $detail = is_array($row['detail'] ?? null) ? $row['detail'] : [];
        } catch (\Throwable) {
            $detail = [];
        }
        foreach (['phase', 'safety', 'database', 'database_code', 'lease'] as $field) {
            if (isset($detail[$field]) && is_scalar($detail[$field])) {
                $output->writeln($field.': '.$detail[$field]);
            }
        }
        if (($detail['lease'] ?? 'held') !== 'released') {
            $output->writeln('Kanboard is still in maintenance. Check the database, then run ./cli lifeboat:unlock (or enter the unlock code on the status page).');
        }
    }

    private function service(): RestoreService
    {
        return $this->container['lifeboatRestore'];
    }
}
