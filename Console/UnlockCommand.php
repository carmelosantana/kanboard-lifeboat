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
        $result = $lease->forceUnlock(null);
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
