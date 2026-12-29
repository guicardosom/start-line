<?php

namespace App\Events;

use Doctrine\DBAL\Connection;

/**
 * Purpose: Reads published events. Drafts are treated as if they didn't exist.
 * Implements: ORG-4
 */
final class EventCatalog
{
    /**
     * Purpose: Receive the database connection.
     */
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * Purpose: List every published event, including past ones.
     * Implements: RUN-1
     *
     * @return list<EventSummary> Ordered by event date, soonest first.
     */
    public function listPublished(): array
    {
        $rows = $this->db->fetchAllAssociative(
            <<<'SQL'
                SELECT
                    id,
                    name,
                    location,
                    event_date,
                    time_zone,
                    opens_at,
                    closes_at
                FROM events
                WHERE status = :status
                ORDER BY event_date, id;
                SQL,
            ['status' => 'published'],
        );

        return array_map(fn (array $row) => new EventSummary(
            $row['id'],
            $row['name'],
            $row['location'],
            $row['event_date'],
            $row['time_zone'],
            $this->utc($row['opens_at'])->format(\DATE_ATOM),
            $this->utc($row['closes_at'])->format(\DATE_ATOM),
        ), $rows);
    }

    /**
     * Purpose: One event with its distances and the spots left in each.
     * Implements: RUN-1
     *
     * @param int $eventId The event ID.
     *
     * @return EventDetails|null The event, or null if it is missing or a draft.
     */
    public function findPublished(int $eventId): ?EventDetails
    {
        $row = $this->db->fetchAssociative(
            <<<'SQL'
                SELECT
                    id,
                    name,
                    location,
                    event_date,
                    time_zone,
                    opens_at,
                    closes_at,
                    description
                FROM events
                WHERE id = :id
                    AND status = :status;
                SQL,
            ['id' => $eventId, 'status' => 'published'],
        );

        // fetchAssociative() returns false, not null, when there is no row.
        if (false === $row) {
            return null;
        }

        $distances = $this->db->fetchAllAssociative(
            <<<'SQL'
                SELECT
                    id,
                    name,
                    price_cents AS "priceCents",
                    capacity,
                    capacity - spots_taken AS "spotsLeft"
                FROM distances
                WHERE event_id = :id
                ORDER BY id;
                SQL,
            ['id' => $eventId],
        );

        return new EventDetails(
            $row['id'],
            $row['name'],
            $row['location'],
            $row['event_date'],
            $row['time_zone'],
            $this->utc($row['opens_at'])->format(\DATE_ATOM),
            $this->utc($row['closes_at'])->format(\DATE_ATOM),
            $row['description'],
            $distances,
        );
    }

    /**
     * Purpose: What is needed to hold a spot in a distance.
     *
     * @param int $distanceId The distance ID.
     *
     * @return DistanceForHold|null The distance, or null if it is missing or its event is a draft.
     */
    public function distanceForHold(int $distanceId): ?DistanceForHold
    {
        $row = $this->db->fetchAssociative(
            <<<'SQL'
                SELECT
                    d.id,
                    d.price_cents,
                    e.opens_at,
                    e.closes_at
                FROM distances AS d
                INNER JOIN events AS e
                    ON e.id = d.event_id
                WHERE d.id = :id
                    AND e.status = :status;
                SQL,
            ['id' => $distanceId, 'status' => 'published'],
        );

        if (false === $row) {
            return null;
        }

        return new DistanceForHold(
            $row['id'],
            $row['price_cents'],
            $this->utc($row['opens_at']),
            $this->utc($row['closes_at']),
        );
    }

    /**
     * Purpose: Convert a timestamptz to UTC. DBAL returns it as a string in the database
     * session's time zone, such as "2027-01-01 23:00:00+09".
     */
    private function utc(string $timestamp): \DateTimeImmutable
    {
        return (new \DateTimeImmutable($timestamp))->setTimezone(new \DateTimeZone('UTC'));
    }
}
