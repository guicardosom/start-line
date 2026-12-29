<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229020000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return "A runner can release a hold: hold and order gain the status 'released' (D-16)";
    }

    public function up(Schema $schema): void
    {
        // The old checks were unnamed, so Postgres named them <table>_status_check.
        $this->addSql('ALTER TABLE hold DROP CONSTRAINT hold_status_check');
        $this->addSql(<<<'SQL'
            ALTER TABLE hold ADD CONSTRAINT hold_status_valid
                CHECK (status IN ('active', 'used', 'expired', 'released'))
            SQL);
        $this->addSql('ALTER TABLE orders DROP CONSTRAINT orders_status_check');
        $this->addSql(<<<'SQL'
            ALTER TABLE orders ADD CONSTRAINT orders_status_valid
                CHECK (status IN ('open', 'completed', 'expired', 'refunded', 'released'))
            SQL);
    }

    /**
     * Released holds and orders become expired, so that difference is lost.
     */
    public function down(Schema $schema): void
    {
        // The old checks refuse 'released', and 'expired' is the closest status they allow.
        $this->addSql("UPDATE hold SET status = 'expired' WHERE status = 'released'");
        $this->addSql("UPDATE orders SET status = 'expired' WHERE status = 'released'");

        // The old names come back, so up() can run again.
        $this->addSql('ALTER TABLE hold DROP CONSTRAINT hold_status_valid');
        $this->addSql(<<<'SQL'
            ALTER TABLE hold ADD CONSTRAINT hold_status_check
                CHECK (status IN ('active', 'used', 'expired'))
            SQL);
        $this->addSql('ALTER TABLE orders DROP CONSTRAINT orders_status_valid');
        $this->addSql(<<<'SQL'
            ALTER TABLE orders ADD CONSTRAINT orders_status_check
                CHECK (status IN ('open', 'completed', 'expired', 'refunded'))
            SQL);
    }
}
