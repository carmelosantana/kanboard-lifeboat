<?php
namespace Kanboard\Plugin\Lifeboat\Console;

use Symfony\Component\Console\Input\InputInterface;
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
        $lease->forceUnlock(null);
        $output->writeln('Maintenance lease cleared.');

        return 0;
    }
}
