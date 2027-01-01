<?php

namespace App\Payments;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

final class RefundService
{
    public function __construct(
        private readonly Connection $db,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Saves a pending refund, due at once. The provider isn't called here.
     *
     * Call it in the transaction that decides the runner gets their money back.
     *
     * @throws \Doctrine\DBAL\Exception\UniqueConstraintViolationException If the payment
     *         already has a refund (uq_refunds_payment_id).
     */
    public function create(int $paymentId, int $amountCents): void
    {
        $this->db->executeStatement(
            <<<'SQL'
                INSERT INTO refunds (payment_id, request_key, amount_cents, status, created_at, next_attempt_at)
                VALUES (:payment_id, :request_key, :amount_cents, 'pending', :now, :now);
                SQL,
            [
                'payment_id' => $paymentId,
                // Saved before the provider sees it, so every attempt uses the same key and
                // the runner can't be refunded twice.
                'request_key' => Uuid::v4()->toRfc4122(),
                'amount_cents' => $amountCents,
                'now' => $this->clock->now()->format('Y-m-d\TH:i:s.uP'),
            ],
        );
    }

    /**
     * @return string|null "pending" or "sent" (ck_refunds_status_valid). Null if the payment
     *                     has no refund.
     */
    public function statusFor(int $paymentId): ?string
    {
        $status = $this->db->fetchOne(
            <<<'SQL'
                SELECT
                    status
                FROM refunds
                WHERE payment_id = :payment_id;
                SQL,
            ['payment_id' => $paymentId],
        );

        return false === $status ? null : $status;
    }
}
