<?php

namespace App\Payments;

/**
 * One row of payments, as it was when it was read.
 */
final readonly class Payment
{
    /**
     * @param string|null $requestId The web request that started it, for the logs (NFR-12).
     */
    public function __construct(
        public int $id,
        public int $orderId,
        public string $requestKey,
        public int $amountCents,
        public PaymentStatus $status,
        public ?string $requestId,
    ) {
    }
}
