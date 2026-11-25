<?php
namespace Kanboard\Plugin\Lifeboat\Console;

use Kanboard\Plugin\Lifeboat\Core\LifeboatException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** `./cli lifeboat:unlock`: clears a maintenance lease left by a failed run, for hosts with a shell. Logged. */
class UnlockCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this->setName('lifeboat:unlock')
            ->setDescription('Clear the Lifeboat maintenance lease after a failed restore or move');
    }

    protected function honoursLease(): bool
    {
        return false;
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $lease = $this->container['lifeboatLease'];
        if (!$lease->held()) {
            $output->writeln('No maintenance lease is held.');

            return 0;
        }
        try {
            $result = $lease->forceUnlock(null);
        } catch (LifeboatException $e) {
            if ($e->code() !== 'lease_held') {
                throw $e;
            }
            // A run still holds run.lock (ruling R25): unlocking now would open a half-copied database.
            ($output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output)->writeln(self::LEASE_HELD_MESSAGE);
            $output->writeln('A Lifeboat run is still in progress; wait for it to finish.');

            return self::EXIT_LEASE_HELD;
        }
        foreach (['row' => 'lease row', 'file' => 'lease file'] as $part => $label) {
            $output->writeln($label.': '.($result[$part] ? 'cleared' : 'not cleared'));
        }
        if (!$result['row'] || !$result['file']) {
            $output->writeln('The maintenance lease is still held; fix the cause and run lifeboat:unlock again.');

            return 1;
        }
        $output->writeln('Maintenance lease cleared.');

        return 0;
    }
}
