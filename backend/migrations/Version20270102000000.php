<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270102000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Emails can be refused by the mail server';
    }

    public function up(Schema $schema): void
    {
        // PostgreSQL can't change a check constraint, only replace it.
        $this->addSql('ALTER TABLE outbox_emails DROP CONSTRAINT ck_outbox_emails_status_valid');
        $this->addSql("ALTER TABLE outbox_emails ADD CONSTRAINT ck_outbox_emails_status_valid CHECK (status IN ('pending', 'sent', 'refused'))");
    }

    public function down(Schema $schema): void
    {
        // The old constraint doesn't allow "refused". These emails were never sent, so they
        // become pending again, and are tried again.
        $this->addSql("UPDATE outbox_emails SET status = 'pending' WHERE status = 'refused'");
        $this->addSql('ALTER TABLE outbox_emails DROP CONSTRAINT ck_outbox_emails_status_valid');
        $this->addSql("ALTER TABLE outbox_emails ADD CONSTRAINT ck_outbox_emails_status_valid CHECK (status IN ('pending', 'sent'))");
    }
}
