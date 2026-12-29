<?php

namespace App\Registration;

use App\Events\SpotCounter;
use Doctrine\DBAL\Connection;

/**
 * Compares each distance's counter with the rows it should be counting.
 * Plan 2 adds confirmed registrations to the active holds.
 */
final class CounterCheck
{
    public function __construct(
        private readonly Connection $db,
        private readonly SpotCounter $spots,
    ) {
    }

    /**
     * Call outside a transaction.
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
