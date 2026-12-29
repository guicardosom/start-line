<?php

namespace App\Events;

use Doctrine\DBAL\Connection;

/**
 * Purpose: The only application code that changes distances.spots_taken.
 * Implements: NFR-1, D-6
 */
final class SpotCounter
{
    /**
     * Purpose: Receive the database connection.
     */
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * Purpose: Take one spot, if one is left.
     * Changes: Adds 1 to spots_taken.
     * Concurrency: Runs in the caller's transaction, if any, and keeps the distance row locked
     * until that ends.
     *
     * @param int $distanceId The distance.
     *
     * @return bool False if sold out, or if there is no such distance.
     */
    public function takeSpot(int $distanceId): bool
    {
        // One statement checks and adds, so two requests can't both take the last spot.
        // executeStatement() returns the number of rows changed, like ExecuteNonQuery().
        return 1 === $this->db->executeStatement(
            <<<'SQL'
                UPDATE distances
                SET spots_taken = spots_taken + 1
                WHERE id = :id
                    AND spots_taken < capacity;
                SQL,
            ['id' => $distanceId],
        );
    }

    /**
     * Purpose: Return one spot.
     * Changes: Subtracts 1 from spots_taken.
     * Concurrency: Runs in the caller's transaction, if any.
     * Requires: The hold being ended in that transaction is what counted the spot.
     *
     * @param int $distanceId The distance.
     *
     * @throws \LogicException If there was no spot to release.
     */
    public function releaseSpot(int $distanceId): void
    {
        $changed = $this->db->executeStatement(
            <<<'SQL'
                UPDATE distances
                SET spots_taken = spots_taken - 1
                WHERE id = :id
                    AND spots_taken > 0;
                SQL,
            ['id' => $distanceId],
        );

        if (1 !== $changed) {
            throw new \LogicException(sprintf('No spot to release for distance %d.', $distanceId));
        }
    }

    /**
     * Purpose: Every counter, for the counter check.
     *
     * @return array<int, int> Distance ID => spots taken.
     */
    public function allTaken(): array
    {
        // fetchAllKeyValue() turns the first column into array keys and the second into values.
        return $this->db->fetchAllKeyValue(<<<'SQL'
            SELECT
                id,
                spots_taken
            FROM distances;
            SQL);
    }
}
