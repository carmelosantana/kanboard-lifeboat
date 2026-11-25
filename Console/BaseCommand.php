<?php
namespace Kanboard\Plugin\Lifeboat\Console;

use Kanboard\Console\BaseCommand as KanboardCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The base of every `lifeboat:*` command (ruling R3). While the maintenance lease is held a command exits 75
 * (EX_TEMPFAIL) with `error: lease_held` on stderr before it does anything; a command that must run during a
 * lease (lifeboat:unlock) overrides honoursLease().
 */
abstract class BaseCommand extends KanboardCommand
{
    public const EXIT_LEASE_HELD = 75;
    public const LEASE_HELD_MESSAGE = 'error: lease_held';

    final protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($this->honoursLease() && $this->container['lifeboatLease']->held()) {
            ($output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output)->writeln(self::LEASE_HELD_MESSAGE);

            return self::EXIT_LEASE_HELD;
        }

        return $this->handle($input, $output);
    }

    protected function honoursLease(): bool
    {
        return true;
    }

    abstract protected function handle(InputInterface $input, OutputInterface $output): int;
}
