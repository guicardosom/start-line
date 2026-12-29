<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Purpose: Make the database keep a hold's account the same as its order's, and order
 * prices zero or more.
 */
final class Version20261228005052 extends AbstractMigration
{
    /**
     * Purpose: Describe the migration in Doctrine's listings.
     *
     * @return string One sentence.
     */
    public function getDescription(): string
    {
        return 'A hold belongs to the same account as its order, and order prices are not negative';
    }

    /**
     * Purpose: Apply the change.
     *
     * @param Schema $schema Not used: the SQL is written by hand.
     */
    public function up(Schema $schema): void
    {
        // A foreign key must point at a unique constraint covering exactly its columns.
        // id is already unique on its own, but Postgres still wants this pair declared.
        $this->addSql('ALTER TABLE orders ADD CONSTRAINT orders_id_account_unique UNIQUE (id, account_id)');
        $this->addSql(<<<'SQL'
            ALTER TABLE hold ADD CONSTRAINT hold_account_matches_order
                FOREIGN KEY (order_id, account_id) REFERENCES orders (id, account_id)
            SQL);
        $this->addSql('ALTER TABLE orders ADD CONSTRAINT orders_price_not_negative CHECK (price_cents >= 0)');
    }

    /**
     * Purpose: Undo the change.
     *
     * @param Schema $schema Not used: the SQL is written by hand.
     */
    public function down(Schema $schema): void
    {
        // The foreign key depends on the unique constraint, so it goes first.
        $this->addSql('ALTER TABLE orders DROP CONSTRAINT orders_price_not_negative');
        $this->addSql('ALTER TABLE hold DROP CONSTRAINT hold_account_matches_order');
        $this->addSql('ALTER TABLE orders DROP CONSTRAINT orders_id_account_unique');
    }
}
