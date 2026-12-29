<?php

namespace App\Registration;

/**
 * Purpose: A hold as callers see it, with the price locked on its order.
 */
final readonly class HoldView
{
    /**
     * Purpose: Describe one hold.
     *
     * @param int                $holdId     The hold ID.
     * @param int                $orderId    Its order.
     * @param int                $distanceId The distance held.
     * @param int                $priceCents Price when the hold began.
     * @param \DateTimeImmutable $expiresAt  When the hold runs out.
     */
    public function __construct(
        public int $holdId,
        public int $orderId,
        public int $distanceId,
        public int $priceCents,
        public \DateTimeImmutable $expiresAt,
    ) {
    }
}
