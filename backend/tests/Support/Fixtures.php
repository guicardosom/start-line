<?php

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;

final class Fixtures
{
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * Purpose: The account can't sign in: its hash is not a real one.
     */
    public function account(string $email = 'runner@example.com', string $role = 'runner'): int
    {
        return $this->insert('accounts', [
            'email' => $email,
            'password_hash' => 'not-a-real-hash',
            'role' => $role,
        ]);
    }

    /**
     * Purpose: By default published and open for registration now.
     *
     * @param array<string, mixed> $overrides Column => value.
     */
    public function event(array $overrides = []): int
    {
        // Emails are unique, so each new organizer needs its own.
        $overrides['organizer_id'] ??= $this->account(
            sprintf('organizer-%s@example.com', bin2hex(random_bytes(4))),
            'organizer',
        );
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        // array_merge: for string keys, the later array wins.
        return $this->insert('events', array_merge([
            'name' => 'City Run',
            'location' => 'Toronto',
            'event_date' => $now->modify('+1 month')->format('Y-m-d'),
            'time_zone' => 'America/Toronto',
            'opens_at' => $now->modify('-1 hour')->format(\DATE_ATOM),
            'closes_at' => $now->modify('+1 day')->format(\DATE_ATOM),
            'status' => 'published',
        ], $overrides));
    }

    public function distance(int $eventId, int $capacity = 10, int $priceCents = 5000): int
    {
        return $this->insert('distances', [
            'event_id' => $eventId,
            'name' => '10K',
            'price_cents' => $priceCents,
            'capacity' => $capacity,
        ]);
    }

    /**
     * @param array<string, mixed> $values column => value
     */
    private function insert(string $table, array $values): int
    {
        // Connection::insert() can't return the new id, so RETURNING does it.
        // Column names can't be bound parameters, so they are quoted instead.
        $columns = array_map($this->db->quoteSingleIdentifier(...), array_keys($values));
        $sql = sprintf(
            <<<'SQL'
                INSERT INTO %s (%s)
                VALUES (%s)
                RETURNING id;
                SQL,
            $this->db->quoteSingleIdentifier($table),
            implode(', ', $columns),
            implode(', ', array_fill(0, count($values), '?')),
        );

        return (int) $this->db->fetchOne($sql, array_values($values));
    }
}
