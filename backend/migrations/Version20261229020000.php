<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Purpose: Add the "released" status to holds and orders.
 * Implements: RUN-9, D-16
 */
final class Version20261229020000 extends AbstractMigration
{
    /**
     * Purpose: Describe the migration in Doctrine's listings.
     *
     * @return string One sentence.
     */
    public function getDescription(): string
    {
        return "A runner can release a hold: hold and order gain the status 'released' (D-16)";
    }

    /**
     * Purpose: Apply the change.
     *
     * @param Schema $schema Not used: the SQL is written by hand.
     */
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
     * Purpose: Undo the change. Released holds and orders become expired, so that difference
     * is lost.
     *
     * @param Schema $schema Not used: the SQL is written by hand.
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
