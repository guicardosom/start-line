<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Refunds can be refused by the provider';
    }

    public function up(Schema $schema): void
    {
        // PostgreSQL can't change a check constraint, only replace it.
        $this->addSql('ALTER TABLE refunds DROP CONSTRAINT ck_refunds_status_valid');
        $this->addSql("ALTER TABLE refunds ADD CONSTRAINT ck_refunds_status_valid CHECK (status IN ('pending', 'sent', 'refused'))");
    }

    public function down(Schema $schema): void
    {
        // The old constraint doesn't allow "refused". These refunds may not have been made, so
        // they become pending again and not sent. Someone has to check them.
        $this->addSql("UPDATE refunds SET status = 'pending' WHERE status = 'refused'");
        $this->addSql('ALTER TABLE refunds DROP CONSTRAINT ck_refunds_status_valid');
        $this->addSql("ALTER TABLE refunds ADD CONSTRAINT ck_refunds_status_valid CHECK (status IN ('pending', 'sent'))");
    }
}
