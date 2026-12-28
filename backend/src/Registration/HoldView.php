<?php

namespace App\Registration;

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
