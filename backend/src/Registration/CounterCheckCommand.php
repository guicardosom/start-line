<?php

namespace App\Registration;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Purpose: The counter check as a command, for running by hand and after a load test.
 */
#[AsCommand(name: 'app:counter:check', description: 'Compare spots_taken with the active holds')]
final class CounterCheckCommand
{
    /**
     * Purpose: Receive the counter check.
     */
    public function __construct(private readonly CounterCheck $check)
    {
    }

    /**
     * Purpose: Run app:counter:check.
     *
     * @param OutputInterface $output Receives one line per difference.
     *
     * @return int Exit code: 1 if there is a difference, otherwise 0.
     */
    public function __invoke(OutputInterface $output): int
    {
        $differences = $this->check->differences();

        foreach ($differences as $difference) {
            $output->writeln(sprintf('Distance %d: counter %d, actual %d', $difference->distanceId, $difference->counter, $difference->actual));
        }

        return [] === $differences ? Command::SUCCESS : Command::FAILURE;
    }
}
