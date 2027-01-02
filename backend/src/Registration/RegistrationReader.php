<?php

namespace App\Registration;

use App\Events\EventCatalog;
use Doctrine\DBAL\Connection;

final class RegistrationReader
{
    public function __construct(
        private readonly Connection $db,
        private readonly EventCatalog $events,
    ) {
    }

    /**
     * Lists the registrations an account made, including pending ones (RUN-7).
     *
     * Security: The owner is part of the query (NFR-10).
     *
     * @return list<array{id: int, orderId: int, status: string, participantName: string, eventName: string, distanceName: string, eventDate: string}>
     *         Newest first. Dates are YYYY-MM-DD.
     */
    public function listForAccount(int $accountId): array
    {
        $rows = $this->db->fetchAllAssociative(
            <<<'SQL'
                SELECT
                    r.id,
                    r.order_id,
                    r.distance_id,
                    r.status,
                    p.name
                FROM registrations AS r
                INNER JOIN orders AS o
                    ON o.id = r.order_id
                INNER JOIN participants AS p
                    ON p.id = r.participant_id
                WHERE o.account_id = :account_id
                ORDER BY r.id DESC;
                SQL,
            ['account_id' => $accountId],
        );

        // The names belong to another module, so they are looked up instead of joined (NFR-14).
        $races = $this->events->distanceNames(array_values(array_unique(array_column($rows, 'distance_id'))));

        return array_map(fn (array $row) => [
            'id' => $row['id'],
            'orderId' => $row['order_id'],
            'status' => $row['status'],
            'participantName' => $row['name'],
            'eventName' => $races[$row['distance_id']]['eventName'],
            'distanceName' => $races[$row['distance_id']]['distanceName'],
            'eventDate' => $races[$row['distance_id']]['eventDate'],
        ], $rows);
    }
}
