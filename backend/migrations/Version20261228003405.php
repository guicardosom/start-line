<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Purpose: The first schema: accounts, events, distances, orders and holds, under the
 * names they had then.
 */
final class Version20261228003405 extends AbstractMigration
{
    /**
     * Purpose: Describe the migration in Doctrine's listings.
     *
     * @return string One sentence.
     */
    public function getDescription(): string
    {
        return 'Accounts, events, distances, orders and holds, with the rules the database enforces';
    }

    /**
     * Purpose: Apply the change.
     *
     * @param Schema $schema Not used: the SQL is written by hand.
     */
    public function up(Schema $schema): void
    {
        // addSql() only queues a statement; Doctrine runs the queue afterwards, in one
        // transaction per migration. PostgreSQL can roll back DDL, so a failed migration
        // leaves nothing behind.
        $this->addSql(<<<'SQL'
            CREATE TABLE account (
                id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                email TEXT NOT NULL,
                password_hash TEXT NOT NULL,
                role TEXT NOT NULL CHECK (role IN ('runner', 'organizer')),
                created_at TIMESTAMPTZ NOT NULL DEFAULT now()
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX account_email_unique ON account (lower(email))
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE event (
                id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                organizer_id BIGINT NOT NULL REFERENCES account (id),
                name TEXT NOT NULL,
                description TEXT NOT NULL DEFAULT '',
                location TEXT NOT NULL,
                event_date DATE NOT NULL,
                time_zone TEXT NOT NULL,
                opens_at TIMESTAMPTZ NOT NULL,
                closes_at TIMESTAMPTZ NOT NULL,
                status TEXT NOT NULL CHECK (status IN ('draft', 'published')),
                CHECK (opens_at < closes_at)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE distance (
                id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                event_id BIGINT NOT NULL REFERENCES event (id),
                name TEXT NOT NULL,
                price_cents INTEGER NOT NULL CHECK (price_cents >= 0),
                capacity INTEGER NOT NULL CHECK (capacity >= 0),
                spots_taken INTEGER NOT NULL DEFAULT 0,
                CONSTRAINT spots_within_capacity CHECK (spots_taken BETWEEN 0 AND capacity)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX distance_event ON distance (event_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE orders (
                id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                account_id BIGINT NOT NULL REFERENCES account (id),
                price_cents INTEGER NOT NULL,
                status TEXT NOT NULL CHECK (status IN ('open', 'completed', 'expired', 'refunded')),
                created_at TIMESTAMPTZ NOT NULL
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX orders_account ON orders (account_id)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE hold (
                id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                order_id BIGINT NOT NULL REFERENCES orders (id),
                account_id BIGINT NOT NULL REFERENCES account (id),
                distance_id BIGINT NOT NULL REFERENCES distance (id),
                status TEXT NOT NULL CHECK (status IN ('active', 'used', 'expired')),
                expires_at TIMESTAMPTZ NOT NULL
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX one_active_hold_per_account ON hold (account_id) WHERE status = 'active'
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX active_holds_by_expiry ON hold (expires_at) WHERE status = 'active'
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX hold_order ON hold (order_id)
            SQL);
    }

    /**
     * Purpose: Undo the change.
     *
     * @param Schema $schema Not used: the SQL is written by hand.
     */
    public function down(Schema $schema): void
    {
        // Reverse order of creation, so no foreign key points at a dropped table.
        $this->addSql('DROP TABLE hold');
        $this->addSql('DROP TABLE orders');
        $this->addSql('DROP TABLE distance');
        $this->addSql('DROP TABLE event');
        $this->addSql('DROP TABLE account');
    }
}
