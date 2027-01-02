<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Waivers, participants, registrations, payments, refunds and emails to send';
    }

    public function up(Schema $schema): void
    {
        // The default gives the events that already exist a waiver to accept (RUN-4).
        $this->addSql(<<<'SQL'
            ALTER TABLE events
            ADD COLUMN waiver TEXT NOT NULL DEFAULT 'I take part at my own risk.'
            SQL);

        // One participant per order (D-10). Group checkout would drop uq_participants_order_id.
        // uq_participants_identity and uq_participants_id_order_id look redundant next to
        // the primary key, but the foreign keys of registrations point at them.
        $this->addSql(<<<'SQL'
            CREATE TABLE participants (
                id BIGINT GENERATED ALWAYS AS IDENTITY,
                order_id BIGINT NOT NULL,
                name TEXT NOT NULL,
                normalized_name TEXT NOT NULL,
                birth_date DATE NOT NULL,
                emergency_contact_name TEXT NOT NULL,
                emergency_contact_phone TEXT NOT NULL,
                waiver_accepted_at TIMESTAMPTZ NOT NULL,
                CONSTRAINT pk_participants PRIMARY KEY (id),
                CONSTRAINT uq_participants_order_id UNIQUE (order_id),
                CONSTRAINT uq_participants_identity UNIQUE (id, normalized_name, birth_date),
                CONSTRAINT uq_participants_id_order_id UNIQUE (id, order_id),
                CONSTRAINT fk_participants_order_id FOREIGN KEY (order_id) REFERENCES orders (id)
            )
            SQL);

        // normalized_name and birth_date are copies, so that one index can cover them
        // with the distance (D-21). The foreign key keeps them equal to the participant's.
        $this->addSql(<<<'SQL'
            CREATE TABLE registrations (
                id BIGINT GENERATED ALWAYS AS IDENTITY,
                order_id BIGINT NOT NULL,
                participant_id BIGINT NOT NULL,
                distance_id BIGINT NOT NULL,
                normalized_name TEXT NOT NULL,
                birth_date DATE NOT NULL,
                status TEXT NOT NULL,
                created_at TIMESTAMPTZ NOT NULL,
                confirmed_at TIMESTAMPTZ,
                CONSTRAINT pk_registrations PRIMARY KEY (id),
                CONSTRAINT uq_registrations_participant_id UNIQUE (participant_id),
                CONSTRAINT ck_registrations_status_valid CHECK (status IN ('pending', 'confirmed', 'cancelled')),
                CONSTRAINT fk_registrations_order_id FOREIGN KEY (order_id) REFERENCES orders (id),
                CONSTRAINT fk_registrations_participant_identity
                    FOREIGN KEY (participant_id, normalized_name, birth_date)
                    REFERENCES participants (id, normalized_name, birth_date),
                CONSTRAINT fk_registrations_participant_id_order_id
                    FOREIGN KEY (participant_id, order_id)
                    REFERENCES participants (id, order_id),
                CONSTRAINT fk_registrations_distance_id FOREIGN KEY (distance_id) REFERENCES distances (id)
            )
            SQL);
        // The same person can't be registered twice for a distance (SYS-2), including
        // while a payment is still pending (D-24).
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uq_registrations_distance_id_participant
                ON registrations (distance_id, normalized_name, birth_date)
                WHERE status IN ('pending', 'confirmed')
            SQL);
        $this->addSql('CREATE INDEX idx_registrations_order_id ON registrations (order_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE payments (
                id BIGINT GENERATED ALWAYS AS IDENTITY,
                order_id BIGINT NOT NULL,
                request_key TEXT NOT NULL,
                amount_cents INTEGER NOT NULL,
                status TEXT NOT NULL,
                request_id TEXT,
                created_at TIMESTAMPTZ NOT NULL,
                next_check_at TIMESTAMPTZ NOT NULL,
                finished_at TIMESTAMPTZ,
                CONSTRAINT pk_payments PRIMARY KEY (id),
                CONSTRAINT uq_payments_request_key UNIQUE (request_key),
                CONSTRAINT ck_payments_amount_not_negative CHECK (amount_cents >= 0),
                CONSTRAINT ck_payments_status_valid CHECK (status IN ('pending', 'paid', 'failed')),
                CONSTRAINT fk_payments_order_id FOREIGN KEY (order_id) REFERENCES orders (id)
            )
            SQL);
        // An order can't be charged twice (NFR-2). Failed payments are outside the index,
        // so the runner can try again.
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uq_payments_order_id
                ON payments (order_id)
                WHERE status IN ('pending', 'paid')
            SQL);
        // The worker's to-do lists cover pending rows only, so they stay small.
        $this->addSql("CREATE INDEX idx_payments_next_check_at ON payments (next_check_at) WHERE status = 'pending'");

        $this->addSql(<<<'SQL'
            CREATE TABLE refunds (
                id BIGINT GENERATED ALWAYS AS IDENTITY,
                payment_id BIGINT NOT NULL,
                request_key TEXT NOT NULL,
                amount_cents INTEGER NOT NULL,
                status TEXT NOT NULL,
                created_at TIMESTAMPTZ NOT NULL,
                next_attempt_at TIMESTAMPTZ NOT NULL,
                sent_at TIMESTAMPTZ,
                CONSTRAINT pk_refunds PRIMARY KEY (id),
                CONSTRAINT uq_refunds_payment_id UNIQUE (payment_id),
                CONSTRAINT uq_refunds_request_key UNIQUE (request_key),
                CONSTRAINT ck_refunds_amount_not_negative CHECK (amount_cents >= 0),
                CONSTRAINT ck_refunds_status_valid CHECK (status IN ('pending', 'sent')),
                CONSTRAINT fk_refunds_payment_id FOREIGN KEY (payment_id) REFERENCES payments (id)
            )
            SQL);
        $this->addSql("CREATE INDEX idx_refunds_next_attempt_at ON refunds (next_attempt_at) WHERE status = 'pending'");

        $this->addSql(<<<'SQL'
            CREATE TABLE outbox_emails (
                id BIGINT GENERATED ALWAYS AS IDENTITY,
                recipient TEXT NOT NULL,
                subject TEXT NOT NULL,
                body TEXT NOT NULL,
                status TEXT NOT NULL,
                attempts INTEGER NOT NULL DEFAULT 0,
                request_id TEXT,
                created_at TIMESTAMPTZ NOT NULL,
                next_attempt_at TIMESTAMPTZ NOT NULL,
                sent_at TIMESTAMPTZ,
                CONSTRAINT pk_outbox_emails PRIMARY KEY (id),
                CONSTRAINT ck_outbox_emails_status_valid CHECK (status IN ('pending', 'sent'))
            )
            SQL);
        $this->addSql("CREATE INDEX idx_outbox_emails_next_attempt_at ON outbox_emails (next_attempt_at) WHERE status = 'pending'");
    }

    public function down(Schema $schema): void
    {
        // Reverse order of creation, so no foreign key points at a dropped table.
        // Dropping a table drops its indexes and constraints too.
        $this->addSql('DROP TABLE outbox_emails');
        $this->addSql('DROP TABLE refunds');
        $this->addSql('DROP TABLE payments');
        $this->addSql('DROP TABLE registrations');
        $this->addSql('DROP TABLE participants');
        $this->addSql('ALTER TABLE events DROP COLUMN waiver');
    }
}
