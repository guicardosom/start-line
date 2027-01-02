<?php

namespace App\Registration;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The counter check as a command. Exit code 1 means there is a difference.
 */
#[AsCommand(name: 'app:counter:check', description: 'Compare spots_taken with active holds and confirmed registrations')]
final class CounterCheckCommand
{
    public function __construct(private readonly CounterCheck $check)
    {
    }

    public function __invoke(OutputInterface $output): int
    {
        $differences = $this->check->differences();

        foreach ($differences as $difference) {
            $output->writeln(sprintf('Distance %d: counter %d, actual %d', $difference->distanceId, $difference->counter, $difference->actual));
        }

        return [] === $differences ? Command::SUCCESS : Command::FAILURE;
    }
}
