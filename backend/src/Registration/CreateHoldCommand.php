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
    /**
     * Purpose: Receive the hold service.
     */
    public function __construct(private readonly HoldService $holds)
    {
    }

    /**
     * Purpose: Run app:hold:create.
     * Changes: As HoldService::startHold().
     *
     * @param OutputInterface $output     Receives the outcome's name.
     * @param int             $accountId  Who holds the spot.
     * @param int             $distanceId In which distance.
     *
     * @return int Exit code 0, whatever the outcome.
     */
    public function __invoke(OutputInterface $output, #[Argument] int $accountId, #[Argument] int $distanceId): int
    {
        $output->writeln($this->holds->startHold($accountId, $distanceId)->outcome->name);

        return Command::SUCCESS;
    }
}
