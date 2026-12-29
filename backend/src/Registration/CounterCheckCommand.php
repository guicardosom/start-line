<?php

namespace App\Registration;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Purpose: The counter check as a command. Exit code 1 means there is a difference.
 */
#[AsCommand(name: 'app:counter:check', description: 'Compare spots_taken with the active holds')]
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
