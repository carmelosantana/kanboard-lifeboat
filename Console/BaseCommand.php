<?php
namespace Kanboard\Plugin\Lifeboat\Console;

use Kanboard\Console\BaseCommand as KanboardCommand;
use Kanboard\Plugin\Lifeboat\Model\RestoreService;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The base of every `lifeboat:*` command (ruling R3). While the maintenance lease is held a command exits 75
 * (EX_TEMPFAIL) with `error: lease_held` on stderr before it does anything; a command that must run during a
 * lease (lifeboat:unlock) overrides honoursLease().
 *
 * Exit codes: 0 done, 1 failed, 2 refused before anything changed, 75 lease_held (a lease, or another run holding
 * run.lock). Errors go to stderr as `error: <code>` with the frozen code only, never an exception's own message
 * (a PDOException can carry row values).
 */
abstract class BaseCommand extends KanboardCommand
{
    public const EXIT_LEASE_HELD = 75;
    public const LEASE_HELD_MESSAGE = 'error: lease_held';
    public const EXIT_FAILED = 1;
    public const EXIT_REFUSED = 2;

    final protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($this->honoursLease() && $this->container['lifeboatLease']->held()) {
            self::stderr($output)->writeln(self::LEASE_HELD_MESSAGE);

            return self::EXIT_LEASE_HELD;
        }

        return $this->handle($input, $output);
    }

    protected function honoursLease(): bool
    {
        return true;
    }

    abstract protected function handle(InputInterface $input, OutputInterface $output): int;

    /**
     * Task 11 M4: true when this process runs as the user owning DATA_DIR (the Lifeboat root's parent) and
     * FILES_DIR, where those exist. Otherwise prints a worded refusal: a backup or restore run as root (as
     * `docker exec` does by default) would leave the key, archives and restored attachments owned by root,
     * unreadable by the web server. An unknown uid does not refuse.
     */
    protected function ownerMatches(OutputInterface $output): bool
    {
        $uid = $this->processUid();
        if ($uid === null) {
            return true;
        }
        $dirs = [
            'data directory (data/)' => dirname($this->container['lifeboatPaths']->root()),
            'attachments directory (data/files)' => $this->container['lifeboatEnv']->filesDir(),
        ];
        foreach ($dirs as $label => $dir) {
            clearstatcache(true, $dir);
            $owner = is_dir($dir) ? @fileowner($dir) : false;
            if ($owner !== false && $owner !== $uid) {
                self::stderr($output)->writeln(sprintf(
                    'Refused: user %d owns the %s but this command runs as user %d, so the files it writes would get the wrong owner. Run it as user %d (for example: docker compose exec --user %d … or sudo -u \'#%d\' ./cli …). Nothing was changed.',
                    $owner, $label, $uid, $owner, $owner, $owner,
                ));

                return false;
            }
        }

        return true;
    }

    /** This process's effective uid: posix_geteuid(), else the owner of a fresh temp file; null when unknown. A test seam. */
    protected function processUid(): ?int
    {
        if (function_exists('posix_geteuid')) {
            return posix_geteuid();
        }
        $fh = tmpfile();
        if ($fh === false) {
            return null;
        }
        $stat = fstat($fh);
        fclose($fh);

        return is_array($stat) ? (int) $stat['uid'] : null;
    }

    protected static function stderr(OutputInterface $output): OutputInterface
    {
        return $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
    }

    /** Prints `error: <code>` on stderr and answers the exit code: 75 for lease_held, else $exit. */
    protected static function fail(OutputInterface $output, \Throwable $e, int $exit): int
    {
        $code = RestoreService::errorCode($e);
        self::stderr($output)->writeln('error: '.$code);

        return $code === 'lease_held' ? self::EXIT_LEASE_HELD : $exit;
    }

    /** One line from stdin without its line ending; null at the end of input. Secrets arrive this way, never on argv. */
    protected static function stdinLine(InputInterface $input): ?string
    {
        $stream = ($input instanceof StreamableInputInterface ? $input->getStream() : null) ?? STDIN;
        $line = fgets($stream);

        return $line === false ? null : rtrim($line, "\r\n");
    }
}
