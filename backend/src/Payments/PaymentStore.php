<?php

namespace App\Payments;

use App\Shared\Backlog;
use App\Shared\RequestIdSubscriber;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Clock\ClockInterface;

/**
 * The queries on the payments table, apart from the join in RefundService.
 *
 * A payment is saved as pending before the provider is called (D-7), and becomes paid or
 * failed once.
 */
final class PaymentStore
{
    // How long a pending payment is left alone before the worker asks about it (D-22).
    private const CHECK_EVERY = '+30 seconds';

    public function __construct(
        private readonly Connection $db,
        private readonly ClockInterface $clock,
        private readonly RequestIdSubscriber $requestIds,
    ) {
    }

    /**
     * Saves a pending payment, due for the worker in 30 seconds (D-7, NFR-2).
     *
     * Call it inside the caller's transaction, and commit before calling the provider.
     *
     * Security: $amountCents is the order's price, never a value from the request.
     *
     * @return Payment|null Null if the request key is already used.
     *
     * @throws UniqueConstraintViolationException If the order already has a pending or paid
     *                                            payment (uq_payments_order_id).
     */
    public function start(int $orderId, int $amountCents, #[\SensitiveParameter] string $requestKey): ?Payment
    {
        $now = $this->clock->now();

        // ON CONFLICT instead of catching the unique violation: PostgreSQL writes every
        // error to its own log, and that error quotes the request key.
        $row = $this->db->fetchAssociative(
            <<<'SQL'
                INSERT INTO payments (order_id, request_key, amount_cents, status, request_id, created_at, next_check_at)
                VALUES (:order_id, :request_key, :amount_cents, 'pending', :request_id, :now, :next)
                ON CONFLICT (request_key) DO NOTHING
                RETURNING id, order_id, request_key, amount_cents, status, request_id;
                SQL,
            [
                'order_id' => $orderId,
                'request_key' => $requestKey,
                'amount_cents' => $amountCents,
                'request_id' => $this->requestIds->currentRequestId(),
                'now' => $this->timestamp($now),
                'next' => $this->timestamp($now->modify(self::CHECK_EVERY)),
            ],
        );

        return $this->payment($row);
    }

    public function findByRequestKey(#[\SensitiveParameter] string $requestKey): ?Payment
    {
        return $this->payment($this->db->fetchAssociative(
            <<<'SQL'
                SELECT
                    id,
                    order_id,
                    request_key,
                    amount_cents,
                    status,
                    request_id
                FROM payments
                WHERE request_key = :request_key;
                SQL,
            ['request_key' => $requestKey],
        ));
    }

    public function latestForOrder(int $orderId): ?Payment
    {
        return $this->payment($this->db->fetchAssociative(
            <<<'SQL'
                SELECT
                    id,
                    order_id,
                    request_key,
                    amount_cents,
                    status,
                    request_id
                FROM payments
                WHERE order_id = :order_id
                ORDER BY id DESC
                LIMIT 1;
                SQL,
            ['order_id' => $orderId],
        ));
    }

    /**
     * @return bool False if the payment wasn't pending, so nothing changed.
     */
    public function markPaid(int $id): bool
    {
        return $this->finish($id, PaymentStatus::Paid);
    }

    /**
     * Only for a result the provider gave: declined, or closed uncharged (D-19).
     *
     * @return bool False if the payment wasn't pending, so nothing changed.
     */
    public function markFailed(int $id): bool
    {
        return $this->finish($id, PaymentStatus::Failed);
    }

    /**
     * Takes the pending payment that has been due the longest, and puts off its next check
     * by 30 seconds (D-19, D-22).
     *
     * Concurrency: Call outside a transaction, so the claim commits before the provider is
     * asked. SKIP LOCKED makes two workers take different payments, and the later
     * next_check_at keeps others away afterwards. If the worker dies, the payment is simply
     * due again.
     *
     * @see \App\Tests\Payments\PaymentStoreTest::testASecondWorkerClaimsAnotherPaymentWithoutWaiting()
     *
     * @param \DateTimeImmutable $dueBy Claims only what was due by then. Pass the time a round
     *                                  started, and the round tries each payment once at most.
     *
     * @return Payment|null Null if none was due.
     */
    public function claimDue(\DateTimeImmutable $dueBy): ?Payment
    {
        return $this->payment($this->db->fetchAssociative(
            <<<'SQL'
                UPDATE payments
                SET next_check_at = :next
                WHERE id = (
                    SELECT
                        id
                    FROM payments
                    WHERE status = 'pending'
                        AND next_check_at <= :due_by
                    ORDER BY next_check_at, id
                    LIMIT 1
                    FOR UPDATE SKIP LOCKED
                )
                RETURNING id, order_id, request_key, amount_cents, status, request_id;
                SQL,
            [
                'due_by' => $this->timestamp($dueBy),
                'next' => $this->timestamp($this->clock->now()->modify(self::CHECK_EVERY)),
            ],
        ));
    }

    /**
     * @return array<int, int> Order ID => payment ID. An order has at most one
     *                         (uq_payments_order_id).
     */
    public function pending(): array
    {
        return $this->db->fetchAllKeyValue(<<<'SQL'
            SELECT
                order_id,
                id
            FROM payments
            WHERE status = 'pending'
            ORDER BY id;
            SQL);
    }

    /**
     * Payments whose money we keep. A refund counts as soon as it is saved, sent or not.
     *
     * @return array<int, int> Order ID => payment ID. An order has at most one
     *                         (uq_payments_order_id).
     */
    public function paidWithoutRefund(): array
    {
        return $this->db->fetchAllKeyValue(<<<'SQL'
            SELECT
                p.order_id,
                p.id
            FROM payments AS p
            LEFT JOIN refunds AS r
                ON r.payment_id = p.id
            WHERE p.status = 'paid'
                AND r.id IS NULL
            ORDER BY p.id;
            SQL);
    }

    /**
     * Payments without a result, for the logs (NFR-12).
     */
    public function backlog(): Backlog
    {
        return Backlog::fromRow($this->db->fetchAssociative(<<<'SQL'
            SELECT
                count(*) AS count,
                min(created_at) AS oldest
            FROM payments
            WHERE status = 'pending';
            SQL), $this->clock->now());
    }

    private function finish(int $id, PaymentStatus $status): bool
    {
        // Checking the status in the UPDATE itself means only one caller can win.
        return 1 === $this->db->executeStatement(
            <<<'SQL'
                UPDATE payments
                SET status = :status,
                    finished_at = :now
                WHERE id = :id
                    AND status = 'pending';
                SQL,
            ['id' => $id, 'status' => $status->value, 'now' => $this->timestamp($this->clock->now())],
        );
    }

    /**
     * @param array<string, mixed>|false $row DBAL returns false when there is no row.
     */
    private function payment(array|false $row): ?Payment
    {
        if (false === $row) {
            return null;
        }

        return new Payment(
            $row['id'],
            $row['order_id'],
            $row['request_key'],
            $row['amount_cents'],
            PaymentStatus::from($row['status']),
            $row['request_id'],
        );
    }

    private function timestamp(\DateTimeImmutable $time): string
    {
        return $time->format('Y-m-d\TH:i:s.uP');
    }
}
