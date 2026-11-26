<?php
namespace Kanboard\Plugin\Lifeboat\Console;

use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use Kanboard\Plugin\Lifeboat\Model\ErrorText;
use Kanboard\Plugin\Lifeboat\Model\LogModel;
use Kanboard\Plugin\Lifeboat\Model\MoveReport;
use Kanboard\Plugin\Lifeboat\Model\MoveService;
use Kanboard\Plugin\Lifeboat\Model\PreflightReport;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;

/**
 * `./cli lifeboat:migrate [--target-file=<path>] [--no-lease] [--yes]` (spec: Flows → Move; Decision 5; rulings
 * R42–R45). MoveService does the work; the lease, the unlock code and the log are the web wizard's.
 *
 * The target's settings (MoveService::settingsFrom: driver, hostname, port, username, password, database,
 * filename, ssl_key, ssl_cert, ssl_ca) come, in this order of preference:
 *  - from --target-file, a JSON object in a regular file of mode 0600 (anything else is refused);
 *  - from stdin, the same JSON, when stdin is not a terminal;
 *  - from prompts at a terminal, the password hidden.
 * There is no option for a URL or DSN: one would land in shell history and process lists (spec step 1).
 *
 * It refuses unless this process runs as the web server's user (ruling R34), prints the target's identity (to the
 * admin only, never logged: R45), needs --yes or `yes` typed at a terminal, runs (the one-time unlock code to
 * stderr the moment the lease is taken), then prints the config lines (the password as `<password>`).
 *
 * An empty --target-file= is refused (never read from stdin instead).
 *
 * Errors: `error: <code>` on stderr, the reason next to it for target_is_source {reason: identity_changed} (ruling
 * T18 M1), then ErrorText's wording for a move and the rows a refusal names (ErrorText::details, ruling R50, one
 * per line); never an exception's own message (a driver's can carry the host or a row value). After a failed run,
 * the phase and the target's state, and `lease: held` with how to clear it when the lease could not be released.
 */
class MigrateCommand extends BaseCommand
{
    /** The largest settings document read from a file or stdin. */
    private const MAX_JSON = 65536;

    protected function configure(): void
    {
        $this->setName('lifeboat:migrate')
            ->setDescription('Move the database to another engine (SQLite, MySQL/MariaDB or Postgres); the current database is not changed')
            ->addOption('target-file', null, InputOption::VALUE_REQUIRED, 'A mode-0600 JSON file with the target\'s settings (otherwise stdin, or prompts at a terminal)')
            ->addOption('no-lease', null, InputOption::VALUE_NONE, 'Do not take the maintenance lease: the site stays up, and writes made during the copy are not carried over')
            ->addOption('yes', null, InputOption::VALUE_NONE, 'Confirm the target without asking');
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->ownerMatches($output)) {
            return self::EXIT_REFUSED;
        }
        try {
            $settings = $this->settings($input, $output);
        } catch (\InvalidArgumentException|\JsonException) {
            return self::invalidSettings($output);
        }
        if ($settings === null) {
            return self::EXIT_REFUSED;
        }

        $service = $this->service();
        try {
            $target = $service->check($settings);
        } catch (\InvalidArgumentException) {
            return self::invalidSettings($output);
        } catch (\Throwable $e) {
            $exit = self::moveFail($output, $e, self::EXIT_REFUSED);
            $output->writeln(e('Nothing was changed.'));

            return $exit;
        }
        $output->writeln('Target: '.self::text($target['engine']).' '.self::text($target['identity']));
        if (!$this->confirmed($input, $output, 'Type yes to move the database there: ')) {
            return self::EXIT_REFUSED;
        }

        $lease = !$input->getOption('no-lease');
        $failure = [];
        try {
            $report = $service->run(
                $settings,
                $target['identity'],
                $lease,
                null,
                function (#[\SensitiveParameter] string $code) use ($output): void {
                    self::stderr($output)->writeln('Maintenance lease taken. One-time unlock code (write it down, it is shown only once): '.$code);
                },
                fn (string $phase) => $output->writeln('… '.$phase),
                function (array $detail) use (&$failure): void {
                    $failure = $detail;
                },
            );
        } catch (\InvalidArgumentException) {
            return self::invalidSettings($output);
        } catch (\Throwable $e) {
            $exit = self::moveFail($output, $e, self::EXIT_FAILED);
            foreach (['phase', 'target_state', 'lease'] as $field) {
                if (isset($failure[$field]) && is_string($failure[$field])) {
                    $output->writeln(str_replace('_state', '', $field).': '.self::text($failure[$field]));
                }
            }
            if (isset($failure['target_state'])) {
                $output->writeln(ErrorText::targetState((string) $failure['target_state']));
            }
            if (($failure['lease'] ?? null) === 'held') {
                $output->writeln(ErrorText::leaseHeld());
            }

            return $exit;
        }
        unset($settings);
        $this->printReport($output, $report);

        return 0;
    }

    /**
     * The target's settings from --target-file, stdin or prompts; null after a refusal already printed.
     *
     * @throws \InvalidArgumentException|\JsonException settings that are not a target's
     */
    private function settings(InputInterface $input, OutputInterface $output): ?array
    {
        $file = $input->getOption('target-file');
        if ($file === '') {
            // `--target-file=` names no file: refused, never read from stdin instead.
            self::stderr($output)->writeln('Refused: --target-file needs the path of a mode-0600 JSON file. Nothing was changed.');

            return null;
        }
        if (is_string($file)) {
            $json = self::protectedFile($file);
            if ($json === null) {
                self::stderr($output)->writeln('Refused: --target-file must be a regular file (not a link) of mode 0600, readable by this user: chmod 600 '.self::text($file).'. Nothing was changed.');

                return null;
            }

            return MoveService::settingsFrom(self::decode($json), true);
        }
        if (!$this->stdinIsTty($input)) {
            $stream = ($input instanceof StreamableInputInterface ? $input->getStream() : null) ?? STDIN;

            return MoveService::settingsFrom(self::decode((string) stream_get_contents($stream, self::MAX_JSON + 1)), true);
        }

        return $this->prompts($input, $output);
    }

    /**
     * The file's JSON, or null unless it is a regular file (no link) of mode 0600 within MAX_JSON bytes. The checks
     * and the read are on one open handle (fstat), and the handle must be the very file lstat saw (device and
     * inode), so a swap between them is refused rather than read.
     */
    private static function protectedFile(string $path): ?string
    {
        clearstatcache(true, $path);
        $link = @lstat($path);
        // Only a regular file is opened: a FIFO would block, a link could point anywhere.
        if ($link === false || ($link['mode'] & 0170000) !== 0100000) {
            return null;
        }
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return null;
        }
        try {
            $stat = fstat($fh);
            if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || ($stat['mode'] & 0777) !== 0600
                || $stat['dev'] !== $link['dev'] || $stat['ino'] !== $link['ino']) {
                return null;
            }
            $json = stream_get_contents($fh, self::MAX_JSON + 1);
        } finally {
            fclose($fh);
        }

        return is_string($json) ? $json : null;
    }

    /** @throws \JsonException|\InvalidArgumentException */
    private static function decode(string $json): array
    {
        if (strlen($json) > self::MAX_JSON) {
            throw new \InvalidArgumentException('The settings are too large');
        }
        $data = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        if (!is_array($data) || array_is_list($data)) {
            throw new \InvalidArgumentException('The settings are not a JSON object');
        }

        return $data;
    }

    /** The settings asked one by one at a terminal; the password through a hidden prompt (askHidden). */
    private function prompts(InputInterface $input, OutputInterface $output): array
    {
        $ask = function (string $label) use ($input, $output): string {
            $output->write($label);

            return trim((string) self::stdinLine($input));
        };
        $raw = ['driver' => $ask('Engine (sqlite, mysql or postgres): ')];
        if ($raw['driver'] === 'sqlite') {
            $raw['filename'] = $ask('File name, created in data/ (such as kanboard-new.sqlite): ');
        } else {
            $raw['hostname'] = $ask('Host: ');
            $raw['port'] = $ask('Port (empty for the default): ');
            $raw['database'] = $ask('Database name: ');
            $raw['username'] = $ask('User: ');
            $raw['password'] = $this->askHidden($input, $output, 'Password (not shown): ');
        }

        return MoveService::settingsFrom(array_filter($raw, fn ($v) => $v !== ''), true);
    }

    /** A hidden prompt (Symfony's, which turns the terminal's echo off); it refuses rather than echo. A test seam. */
    protected function askHidden(InputInterface $input, OutputInterface $output, string $label): string
    {
        $question = (new Question($label))->setHidden(true)->setHiddenFallback(false)->setTrimmable(false);
        /** @var QuestionHelper $helper */
        $helper = $this->getHelper('question');

        return (string) $helper->ask($input, $output, $question);
    }

    private function printReport(OutputInterface $output, MoveReport $report): void
    {
        $output->writeln(sprintf('Move done: %s to %s, %d tables copied and verified in %s s.', $report->sourceEngine, $report->targetEngine, count($report->tables), $report->elapsedSeconds));
        foreach ($report->warnings as $warning) {
            $output->writeln('warning: '.self::text($warning));
        }
        if ($report->preflight->singleColumns !== []) {
            // Decision 13: floats there are compared at a 4-byte float's precision.
            $output->writeln(e('Columns compared at single precision (4-byte floats):'));
            foreach (PreflightReport::columnLines($report->preflight->singleColumns) as $line) {
                $output->writeln('  '.self::text($line));
            }
        }
        if ($report->preflight->droppedColumns !== []) {
            // Ruling R35: columns the target has no place for are listed, never dropped silently.
            $output->writeln(e('Columns not copied (the target has no such column):'));
            foreach (PreflightReport::columnLines($report->preflight->droppedColumns) as $line) {
                $output->writeln('  '.self::text($line));
            }
        }
        $output->writeln('');
        $output->writeln(e('To switch, put these lines in config.php (the password where it says <password>):'));
        foreach ($report->configLines['config'] as $line) {
            $output->writeln(self::text($line));
        }
        $output->writeln(e('Or set these environment variables:'));
        foreach ($report->configLines['env'] as $line) {
            $output->writeln(self::text($line));
        }
        $output->writeln(e('Then restart Kanboard. The current database is unchanged: to roll back, keep its settings.'));
    }

    /**
     * `error: <code>` on stderr, with the reason for target_is_source {identity_changed} (ruling T18 M1), then the
     * code's wording. Answers the exit code: 75 for lease_held and requests_running, else $exit.
     */
    private static function moveFail(OutputInterface $output, \Throwable $e, int $exit): int
    {
        $code = LogModel::errorCode($e);
        $line = 'error: '.$code;
        if ($code === 'target_is_source' && $e instanceof LifeboatException && ($e->context()['reason'] ?? null) === 'identity_changed') {
            $line .= ' (identity_changed)';
        }
        self::stderr($output)->writeln($line);
        self::stderr($output)->writeln(ErrorText::of($e, 'move'));
        // Ruling R50: the rows a refusal is about (allow-listed identifiers, never a value).
        foreach (ErrorText::details($e) as $detail) {
            self::stderr($output)->writeln('  '.self::text($detail));
        }

        return in_array($code, ['lease_held', 'requests_running'], true) ? self::EXIT_LEASE_HELD : $exit;
    }

    /** Settings that are not a target's: one wording (the checks' own messages are not printed), nothing changed. */
    private static function invalidSettings(OutputInterface $output): int
    {
        self::stderr($output)->writeln('Refused: '.ErrorText::moveSettings().' Nothing was changed.');

        return self::EXIT_REFUSED;
    }

    private function service(): MoveService
    {
        return $this->container['lifeboatMove'];
    }
}
