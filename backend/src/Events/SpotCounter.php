<?php

namespace App\Events;

use Doctrine\DBAL\Connection;

/**
 * The only code that changes distance.spots_taken.
 */
final class SpotCounter
{
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * False means sold out (or no such distance). Runs in the caller's transaction, if any.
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
     * @return array<int, int> distance id => spots taken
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
