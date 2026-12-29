<?php

namespace App\Shared;

use App\Accounts\AccountRepository;
use App\Accounts\AccountUser;
use App\Events\EventSetup;
use Doctrine\DBAL\Connection;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

/**
 * Purpose: The known data a load test starts from: one open event with one distance, and
 * the runners. It goes through the modules' own classes, so it writes no SQL (NFR-14).
 */
final class LoadTestData
{
    // Made-up accounts in a database that only exists on this machine. Not a secret.
    public const PASSWORD = 'load test password';

    /**
     * Purpose: Receive the connection, account storage, password hashers and event setup.
     */
    public function __construct(
        private readonly Connection $db,
        private readonly AccountRepository $accounts,
        private readonly PasswordHasherFactoryInterface $hashers,
        private readonly EventSetup $events,
    ) {
    }

    /**
     * Purpose: Add the organizer, the event, its distance and the runners.
     * Changes: Adds rows to an empty database.
     * Concurrency: One transaction.
     * Requires: None of these accounts exists yet.
     *
     * @param int $runners How many runner accounts to add, all with the password PASSWORD.
     * @param int $spots   The capacity of the distance.
     *
     * @return array{eventId: int, distanceId: int, emails: list<string>} What k6 and the sign-in need.
     */
    public function create(int $runners, int $spots): array
    {
        // One hash for everyone: hashing is slow on purpose, and they share a password.
        $hash = $this->hashers->getPasswordHasher(AccountUser::class)->hash(self::PASSWORD);

        // One transaction, so thousands of inserts don't each wait for the disk.
        return $this->db->transactional(function () use ($runners, $spots, $hash): array {
            $organizer = $this->accounts->create('organizer@loadtest.example', $hash, 'organizer');
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $eventId = $this->events->createPublishedEvent($organizer, 'Load test race', $now->modify('-1 hour'), $now->modify('+1 day'));
            $distanceId = $this->events->addDistance($eventId, '10K', 5000, $spots);

            $emails = [];
            for ($i = 1; $i <= $runners; ++$i) {
                $emails[] = $email = "runner-$i@loadtest.example";
                $this->accounts->create($email, $hash, 'runner');
            }

            return ['eventId' => $eventId, 'distanceId' => $distanceId, 'emails' => $emails];
        });
    }
}
