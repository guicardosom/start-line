<?php

namespace App\Registration;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Purpose: Lets the concurrency tests start holds from separate processes.
 */
#[AsCommand(name: 'app:hold:create', description: 'Hold a spot for an account and print the outcome')]
final class CreateHoldCommand
{
    public function __construct(private readonly HoldService $holds)
    {
    }

    public function __invoke(OutputInterface $output, #[Argument] int $accountId, #[Argument] int $distanceId): int
    {
        $output->writeln($this->holds->startHold($accountId, $distanceId)->outcome->name);

        return Command::SUCCESS;
    }
}
