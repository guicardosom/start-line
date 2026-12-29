<?php

namespace App\Registration;

use App\Events\SpotCounter;
use Doctrine\DBAL\Connection;

/**
 * Purpose: Compares each distance's counter with the holds it should be counting. It reports
 * differences and doesn't repair them. Only active holds are counted: confirmed
 * registrations (NFR-1) don't exist yet.
 * Implements: D-6
 */
final class CounterCheck
{
    /**
     * Purpose: Receive the connection and the spot counter.
     */
    public function __construct(
        private readonly Connection $db,
        private readonly SpotCounter $spots,
    ) {
    }

    /**
     * Purpose: Find the distances whose counter is wrong.
     * Concurrency: One REPEATABLE READ transaction, so both counts are of the same moment.
     * Requires: Call outside a transaction.
     *
     * @return list<CounterDifference> Empty when every counter is right.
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
