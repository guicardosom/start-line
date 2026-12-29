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
    /**
     * Purpose: Receive the hold service.
     */
    public function __construct(private readonly HoldService $holds)
    {
    }

    /**
     * Purpose: Run app:hold:release.
     * Changes: As HoldService::release().
     *
     * @param OutputInterface $output    Receives the outcome's name.
     * @param int             $accountId The account asking.
     * @param int             $holdId    The hold to release.
     *
     * @return int Exit code 0, whatever the outcome.
     */
    public function __invoke(OutputInterface $output, #[Argument] int $accountId, #[Argument] int $holdId): int
    {
        $output->writeln($this->holds->release($accountId, $holdId)->name);

        return Command::SUCCESS;
    }
}
