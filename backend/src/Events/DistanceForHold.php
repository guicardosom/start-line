<?php

namespace App\Events;

/**
 * Purpose: What Registration needs to know about a distance before holding a spot in it.
 */
final readonly class DistanceForHold
{
    /**
     * Purpose: Describe one distance.
     *
     * @param int                $id         The distance ID.
     * @param int                $priceCents Current price.
     * @param \DateTimeImmutable $opensAt    When registration opens, in UTC.
     * @param \DateTimeImmutable $closesAt   When it closes, in UTC; closed from this instant.
     */
    public function __construct(
        public int $id,
        public int $priceCents,
        public \DateTimeImmutable $opensAt,
        public \DateTimeImmutable $closesAt,
    ) {
    }
}
