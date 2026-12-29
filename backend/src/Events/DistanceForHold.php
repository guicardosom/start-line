<?php

namespace App\Events;

/**
 * Purpose: What Registration needs to know about a distance before holding a spot in it.
 */
final readonly class DistanceForHold
{
    /**
     * Times are in UTC. Registration is closed from $closesAt onwards.
     */
    public function __construct(
        public int $id,
        public int $priceCents,
        public \DateTimeImmutable $opensAt,
        public \DateTimeImmutable $closesAt,
    ) {
    }
}
