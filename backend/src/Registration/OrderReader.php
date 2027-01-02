<?php

namespace App\Registration;

use App\Payments\PaymentStore;
use App\Payments\RefundService;
use Doctrine\DBAL\Connection;

final class OrderReader
{
    public function __construct(
        private readonly Connection $db,
        private readonly PaymentStore $payments,
        private readonly RefundService $refunds,
    ) {
    }

    /**
     * Reads an order with its hold, its latest payment and that payment's refund. It asks
     * the provider nothing, so a page can poll it.
     *
     * Concurrency: Call outside a transaction. It reads everything in one REPEATABLE READ
     * transaction, so a payment that finishes between two queries can't show up as paid
     * with neither a registration nor a refund.
     *
     * Security: The owner is part of the query (NFR-10).
     *
     * @see \App\Tests\Registration\PaymentApiTest::testOrderIsNotMixedUpByAPaymentFinishedWhileItIsRead()
     *
     * @return array{id: int, status: string, priceCents: int, hold: array{holdId: int, distanceId: int, status: string, expiresAt: string}, payment: array{status: string}|null, refund: array{status: string}|null, registrationId: int|null}|null
     *         Null if there is no such order or it belongs to someone else. An overdue hold
     *         shows "active" until it is expired. The registration ID is null until the
     *         registration is confirmed.
     */
    public function findForAccount(int $orderId, int $accountId): ?array
    {
        return $this->db->transactional(function () use ($orderId, $accountId): ?array {
            // Every query sees the database as it was at the first one. The setting ends with
            // the transaction, so it doesn't stay on the reused connection (D-18).
            $this->db->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');

            return $this->read($orderId, $accountId);
        });
    }

    /**
     * @return array<string, mixed>|null
     */
    private function read(int $orderId, int $accountId): ?array
    {
        $row = $this->db->fetchAssociative(
            <<<'SQL'
                SELECT
                    o.id,
                    o.status,
                    o.price_cents,
                    h.id AS hold_id,
                    h.distance_id,
                    h.status AS hold_status,
                    h.expires_at,
                    r.id AS registration_id
                FROM orders AS o
                INNER JOIN holds AS h
                    ON h.order_id = o.id
                LEFT JOIN registrations AS r
                    ON r.order_id = o.id
                    AND r.status <> 'pending'
                WHERE o.id = :id
                    AND o.account_id = :account;
                SQL,
            ['id' => $orderId, 'account' => $accountId],
        );

        if (false === $row) {
            return null;
        }

        $payment = $this->payments->latestForOrder($orderId);
        $refundStatus = null === $payment ? null : $this->refunds->statusFor($payment->id);

        return [
            'id' => $row['id'],
            'status' => $row['status'],
            'priceCents' => $row['price_cents'],
            'hold' => [
                'holdId' => $row['hold_id'],
                'distanceId' => $row['distance_id'],
                'status' => $row['hold_status'],
                'expiresAt' => (new \DateTimeImmutable($row['expires_at']))->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM),
            ],
            'payment' => null === $payment ? null : ['status' => $payment->status->value],
            'refund' => null === $refundStatus ? null : ['status' => $refundStatus],
            'registrationId' => $row['registration_id'],
        ];
    }
}
