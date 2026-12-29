<?php

namespace App\Registration;

/**
 * Purpose: A hold as callers see it. The price is the one locked when the hold began.
 */
final readonly class HoldView
{
    public function __construct(
        public int $holdId,
        public int $orderId,
        public int $distanceId,
        public int $priceCents,
        public \DateTimeImmutable $expiresAt,
    ) {
    }
}
