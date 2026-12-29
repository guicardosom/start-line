<?php

namespace App\Registration;

use App\Events\SpotCounter;
use Doctrine\DBAL\Connection;

/**
 * Compares each distance's counter with the holds it should be counting (D-6).
 *
 * It reports differences and doesn't repair them. Only active holds are counted: confirmed
 * registrations (NFR-1) don't exist yet.
 */
final class CounterCheck
{
    public function __construct(
        private readonly Connection $db,
        private readonly SpotCounter $spots,
    ) {
    }

    /**
     * Finds the distances whose counter is wrong.
     *
     * Concurrency: Call outside a transaction. It reads both counts in one REPEATABLE READ
     * transaction, so they are of the same moment.
     *
     * @see \App\Tests\Registration\WorkerTest::testCounterCheckIsNotFooledByAHoldMadeWhileItRuns()
     *
     * @return list<CounterDifference>
     */
    public function differences(): array
    {
        return $this->db->transactional(function (): array {
            // Both queries see the database as it was at the first one. With the default
            // (read committed), a hold committed between them would look like a difference.
            $this->db->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');

            $counters = $this->spots->allTaken();
            $holds = $this->db->fetchAllKeyValue(
                <<<'SQL'
                    SELECT
                        distance_id,
                        count(*)
                    FROM holds
                    WHERE status = 'active'
                    GROUP BY distance_id;
                    SQL,
            );

            $differences = [];
            foreach ($counters as $distanceId => $counter) {
                $actual = $holds[$distanceId] ?? 0;
                if ($counter !== $actual) {
                    $differences[] = new CounterDifference($distanceId, $counter, $actual);
                }
            }

            return $differences;
        });
    }
}
