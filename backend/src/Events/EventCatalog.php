<?php

namespace App\Events;

use Doctrine\DBAL\Connection;

/**
 * Reads published events. Drafts are treated as if they didn't exist (ORG-4).
 */
final class EventCatalog
{
    public function __construct(private readonly Connection $db)
    {
    }

    /** @return list<EventSummary> Soonest first, including past events. */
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

    /** @return EventDetails|null Null if the event is missing or a draft. */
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
                    description,
                    waiver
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
            $row['waiver'],
            $distances,
        );
    }

    /** @return DistanceForHold|null Null if the distance is missing or its event is a draft. */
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
     * Converts a timestamptz to UTC.
     *
     * DBAL returns it as a string in the database session's time zone, such as
     * "2027-01-01 23:00:00+09".
     */
    private function utc(string $timestamp): \DateTimeImmutable
    {
        return (new \DateTimeImmutable($timestamp))->setTimezone(new \DateTimeZone('UTC'));
    }
}
