<?php

namespace App\Registration;

use App\Shared\JobLoop;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The background worker for the jobs that only need the database (D-8, D-20).
 */
#[AsCommand(name: 'app:worker', description: 'Run the background jobs until stopped')]
final class WorkerCommand
{
    private const EXPIRE_EVERY_SECONDS = 10;
    private const CHECK_EVERY_SECONDS = 60;

    public function __construct(
        private readonly HoldExpirer $expirer,
        private readonly CounterCheck $counterCheck,
        private readonly JobLoop $loop,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(
        OutputInterface $output,
        #[Option(description: 'Run every job this many times without waiting, print memory use, then exit')]
        int $rounds = 0,
    ): int {
        return $this->loop->run([
            ['name' => 'expire holds', 'everySeconds' => self::EXPIRE_EVERY_SECONDS, 'work' => $this->expireHolds(...)],
            ['name' => 'check the counter', 'everySeconds' => self::CHECK_EVERY_SECONDS, 'work' => $this->checkCounter(...)],
        ], $rounds, $output);
    }

    private function expireHolds(): void
    {
        // A large backlog takes a while, so a stop request is checked between holds.
        $expired = $this->expirer->expireOverdue(shouldStop: $this->loop->stopping(...));
        if ($expired > 0) {
            $this->logger->info('Expired holds', ['count' => $expired]);
        }
    }

    private function checkCounter(): void
    {
        foreach ($this->counterCheck->differences() as $difference) {
            $this->logger->error('Counter differs from the holds and registrations', [
                'distance_id' => $difference->distanceId,
                'counter' => $difference->counter,
                'actual' => $difference->actual,
            ]);
        }
    }
}
