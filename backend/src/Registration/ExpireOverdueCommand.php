<?php

namespace App\Registration;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Purpose: One round of the worker's expiry job, so the concurrency tests can run it as its
 * own process.
 */
#[AsCommand(name: 'app:hold:expire-overdue', description: 'Expire overdue holds once and print how many')]
final class ExpireOverdueCommand
{
    /**
     * Purpose: Receive the expirer.
     */
    public function __construct(private readonly HoldExpirer $expirer)
    {
    }

    /**
     * Purpose: Run app:hold:expire-overdue.
     * Changes: As HoldExpirer::expireOverdue().
     *
     * @param OutputInterface $output Receives the number of holds expired.
     *
     * @return int Exit code 0.
     */
    public function __invoke(OutputInterface $output): int
    {
        $output->writeln((string) $this->expirer->expireOverdue());

        return Command::SUCCESS;
    }
}
