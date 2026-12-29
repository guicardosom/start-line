<?php

namespace App\Events;

/**
 * Purpose: One event's page. The property names are the JSON field names.
 */
final readonly class EventDetails
{
    /**
     * Purpose: Describe one event.
     *
     * @param int    $id          The event ID.
     * @param string $name        Event name.
     * @param string $location    Where it takes place.
     * @param string $eventDate   Race day, as YYYY-MM-DD.
     * @param string $timeZone    The event's IANA time zone, such as "America/Toronto".
     * @param string $opensAt     When registration opens: ISO 8601, in UTC.
     * @param string $closesAt    When it closes: ISO 8601, in UTC.
     * @param string $description Free text; may be empty.
     * @param list<array{id: int, name: string, priceCents: int, capacity: int, spotsLeft: int}> $distances
     *        One entry per distance.
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $location,
        public string $eventDate,
        public string $timeZone,
        public string $opensAt,
        public string $closesAt,
        public string $description,
        public array $distances,
    ) {
    }
}
