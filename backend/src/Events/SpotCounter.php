<?php

namespace App\Events;

use Doctrine\DBAL\Connection;

/**
 * The only application code that changes distances.spots_taken (NFR-1, D-6).
 */
final class SpotCounter
{
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * Takes one spot, if one is left.
     *
     * Concurrency: One UPDATE checks and adds, so two requests can't both take the last spot.
     * The row stays locked until the caller's transaction, if any, ends. The database also
     * enforces the limit (ck_distances_spots_within_capacity).
     *
     * @see \App\Tests\Registration\HoldConcurrencyTest::testParallelRunnersNeverOversell()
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
     * Returns one spot.
     *
     * Call it in the transaction that ends the hold which counted the spot.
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

    /** @return array<int, int> Distance ID => spots taken. */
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
