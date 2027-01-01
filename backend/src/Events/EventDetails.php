<?php

namespace App\Events;

/**
 * One event's page. The property names are the JSON field names.
 */
final readonly class EventDetails
{
    /**
     * Dates are YYYY-MM-DD and times ISO 8601 in UTC. The waiver is the text a runner
     * accepts to register (RUN-4).
     *
     * @param list<array{id: int, name: string, priceCents: int, capacity: int, spotsLeft: int}> $distances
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
        public string $waiver,
        public array $distances,
    ) {
    }
}
