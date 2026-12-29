<?php

namespace App\Events;

use Doctrine\DBAL\Connection;

/**
 * Purpose: Creates events and distances. For now only the load test uses it; the
 * organizer endpoints come later.
 */
final class EventSetup
{
    /**
     * Purpose: Receive the database connection.
     */
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * Purpose: Add a published event in Toronto, dated a month after registration closes.
     * Changes: Adds one event.
     *
     * @param int                $organizerId Account that owns the event.
     * @param string             $name        Event name.
     * @param \DateTimeImmutable $opensAt     When registration opens.
     * @param \DateTimeImmutable $closesAt    When it closes; must be after it opens.
     *
     * @return int The new event ID.
     */
    public function createPublishedEvent(int $organizerId, string $name, \DateTimeImmutable $opensAt, \DateTimeImmutable $closesAt): int
    {
        return (int) $this->db->fetchOne(
            <<<'SQL'
                INSERT INTO events (organizer_id, name, location, event_date, time_zone, opens_at, closes_at, status)
                VALUES (:organizer, :name, 'Toronto', :date, 'America/Toronto', :opens, :closes, 'published')
                RETURNING id;
                SQL,
            [
                'organizer' => $organizerId,
                'name' => $name,
                'date' => $closesAt->modify('+1 month')->format('Y-m-d'),
                'opens' => $opensAt->format(\DATE_ATOM),
                'closes' => $closesAt->format(\DATE_ATOM),
            ],
        );
    }

    /**
     * Purpose: Add a distance to an event.
     * Changes: Adds one distance with no spots taken.
     *
     * @param int    $eventId    The event it belongs to.
     * @param string $name       Such as "10K".
     * @param int    $priceCents Price; zero or more.
     * @param int    $capacity   Number of spots; zero or more.
     *
     * @return int The new distance ID.
     */
    public function addDistance(int $eventId, string $name, int $priceCents, int $capacity): int
    {
        return (int) $this->db->fetchOne(
            <<<'SQL'
                INSERT INTO distances (event_id, name, price_cents, capacity)
                VALUES (:event, :name, :price, :capacity)
                RETURNING id;
                SQL,
            ['event' => $eventId, 'name' => $name, 'price' => $priceCents, 'capacity' => $capacity],
        );
    }
}
