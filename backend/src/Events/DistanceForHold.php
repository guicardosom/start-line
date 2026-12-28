<?php

namespace App\Events;

/**
 * What Registration needs to know about a distance before holding a spot in it.
 */
final readonly class DistanceForHold
{
    public function __construct(
        public int $id,
        public int $priceCents,
        public \DateTimeImmutable $opensAt,
        public \DateTimeImmutable $closesAt,
    ) {
    }
}
