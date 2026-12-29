<?php

namespace App\Registration;

use Doctrine\DBAL\Connection;

/**
 * Purpose: Reads orders for their owners.
 */
final class OrderReader
{
    /**
     * Purpose: Receive the database connection.
     */
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * Purpose: Read an order, only if the account owns it.
     * Security: The owner is part of the query (NFR-10).
     *
     * @param int $orderId   The order.
     * @param int $accountId The account asking.
     *
     * @return array{id: int, status: string, priceCents: int, hold: array{holdId: int, distanceId: int, status: string, expiresAt: string}}|null
     *         The order, or null if there is none or it belongs to someone else. Statuses are
     *         as stored, so an overdue hold shows "active" until it is expired.
     */
    public function findForAccount(int $orderId, int $accountId): ?array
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
                    h.expires_at
                FROM orders AS o
                INNER JOIN holds AS h
                    ON h.order_id = o.id
                WHERE o.id = :id
                    AND o.account_id = :account;
                SQL,
            ['id' => $orderId, 'account' => $accountId],
        );

        if (false === $row) {
            return null;
        }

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
        ];
    }
}
