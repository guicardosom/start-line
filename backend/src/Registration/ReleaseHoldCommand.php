<?php

namespace App\Registration;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Purpose: Lets the concurrency tests release holds from separate processes.
 */
#[AsCommand(name: 'app:hold:release', description: 'Release a hold for an account and print the outcome')]
final class ReleaseHoldCommand
{
    public function __construct(private readonly HoldService $holds)
    {
    }

    public function __invoke(OutputInterface $output, #[Argument] int $accountId, #[Argument] int $holdId): int
    {
        $output->writeln($this->holds->release($accountId, $holdId)->name);

        return Command::SUCCESS;
    }
}
