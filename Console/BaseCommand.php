<?php
namespace Kanboard\Plugin\Lifeboat\Console;

use Symfony\Component\Console\Formatter\OutputFormatter;

use Kanboard\Console\BaseCommand as KanboardCommand;
use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use Kanboard\Plugin\Lifeboat\Model\ErrorText;
use Kanboard\Plugin\Lifeboat\Model\LogModel;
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
     * Task 11 M4, ruling R34: true when this process runs as the web server's user, told by who owns data/lifeboat
     * and FILES_DIR (each where it exists), or DATA_DIR when neither exists yet. Otherwise prints a worded refusal:
     * a backup or restore run as root (as `docker exec` does by default) would leave the key, archives, run.lock
     * and restored attachments owned by root, unreadable by the web server. DATA_DIR alone is never the anchor
     * once Lifeboat or Kanboard wrote anything: a root-owned data/ beside a www-data data/files must not lock
     * everyone out. Root on a root-owned DATA_DIR (the fallback) is refused: root is never the web server's user.
     * An unknown uid does not refuse. lifeboat:unlock never asks.
     */
    protected function ownerMatches(OutputInterface $output): bool
    {
        $uid = $this->processUid();
        if ($uid === null) {
            return true;
        }
        $root = $this->container['lifeboatPaths']->root();
        $dirs = array_filter(
            ['data/lifeboat' => $root, 'data/files' => $this->container['lifeboatEnv']->filesDir()],
            static fn (string $dir): bool => is_dir($dir),
        );
        if ($dirs === []) {
            $dirs = ['data/' => dirname($root)];
            clearstatcache(true, $dirs['data/']);
            if ($uid === 0 && $this->ownerOf($dirs['data/']) === 0) {
                // A root-owned DATA_DIR says nothing about the web server's user, and root never is it.
                self::stderr($output)->writeln('Refused: this command runs as root, and only a root-owned data/ exists yet, so the files it writes would belong to root and the web server could not read them. Run it as the web server\'s user (for example: docker compose exec --user <uid> … or sudo -u www-data ./cli …). Nothing was changed.');

                return false;
            }
        }
        foreach ($dirs as $label => $dir) {
            clearstatcache(true, $dir);
            $owner = $this->ownerOf($dir);
            if ($owner !== false && $owner !== $uid) {
                self::stderr($output)->writeln(sprintf(
                    'Refused: this command runs as user %d, but %s belongs to user %d, the web server\'s user, so the files it writes would get the wrong owner. Run it as user %d (for example: docker compose exec --user %d … or sudo -u \'#%d\' ./cli …). Nothing was changed.',
                    $uid, $label, $owner, $owner, $owner, $owner,
                ));

                return false;
            }
        }

        return true;
    }

    /** The owner uid of a directory, false when unknown. A test seam. */
    protected function ownerOf(string $dir): int|false
    {
        return @fileowner($dir);
    }

    /** True when stdin is a terminal. A test seam. */
    protected function stdinIsTty(InputInterface $input): bool
    {
        $stream = ($input instanceof StreamableInputInterface ? $input->getStream() : null) ?? STDIN;

        return @stream_isatty($stream);
    }

    /**
     * Ruling R33: the secret for a `--*-stdin` flag, as one stdin line (null at end of input). A terminal on stdin
     * is refused (false, hint printed): what is typed there would echo, and no stty or hidden prompt is used.
     */
    protected function secretFromStdin(InputInterface $input, OutputInterface $output, string $flag): string|null|false
    {
        if ($this->stdinIsTty($input)) {
            self::stderr($output)->writeln(sprintf(
                'Refused: %s reads the secret from a pipe, not a terminal (it would echo). Pipe it from a 0600 file: ./cli … %s < passfile, or type it unseen: read -rs P; printf \'%%s\\n\' "$P" | ./cli … %s. Nothing was changed.',
                $flag, $flag, $flag,
            ));

            return false;
        }

        return self::stdinLine($input);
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

    /** Prints `error: <code>` on stderr (plus the wording of a setup I/O failure) and answers the exit code: 75 for lease_held, else $exit. */
    protected static function fail(OutputInterface $output, \Throwable $e, int $exit): int
    {
        $code = LogModel::errorCode($e);
        self::stderr($output)->writeln('error: '.$code);
        if ($e instanceof LifeboatException && in_array($e->context()['where'] ?? null, ['lifeboat', 'tmp'], true)) {
            // Ruling R36: a setup problem gets its wording too, naming data/lifeboat/.
            self::stderr($output)->writeln(ErrorText::of($e));
        }

        return in_array($code, ['lease_held', 'requests_running'], true) ? self::EXIT_LEASE_HELD : $exit;
    }

    /** --yes, or `yes` typed at a terminal after $question. Without a terminal and without --yes it never asks. */
    protected function confirmed(InputInterface $input, OutputInterface $output, string $question): bool
    {
        if ($input->getOption('yes')) {
            return true;
        }
        $stream = $input instanceof StreamableInputInterface ? $input->getStream() : null;
        if (!$input->isInteractive() || ($stream === null && !stream_isatty(STDIN))) {
            self::stderr($output)->writeln('Refused: add --yes, or run this from a terminal and type yes. Nothing was changed.');

            return false;
        }
        $output->write($question);
        if (self::stdinLine($input) !== 'yes') {
            $output->writeln('Not confirmed. Nothing was changed.');

            return false;
        }

        return true;
    }

    /** One line from stdin without its line ending; null at the end of input. Secrets arrive this way, never on argv. */
    protected static function stdinLine(InputInterface $input): ?string
    {
        $stream = ($input instanceof StreamableInputInterface ? $input->getStream() : null) ?? STDIN;
        $line = fgets($stream);

        return $line === false ? null : rtrim($line, "\r\n");
    }

    /**
     * An archive- or environment-derived string as plain console text: scrubbed to valid UTF-8 first (each invalid byte becomes `?`,
     * so a lone 8-bit C1 byte never passes and removing a byte cannot join two halves into a new C1 sequence),
     * then C0 controls, DEL and C1 controls (U+0080–U+009F) removed in one pass, then console markup escaped.
     */
    protected static function text(string $value): string
    {
        return OutputFormatter::escape((string) preg_replace('/[\x00-\x1F\x7F\x{80}-\x{9F}]/u', '', mb_scrub($value, 'UTF-8')));
    }
}
