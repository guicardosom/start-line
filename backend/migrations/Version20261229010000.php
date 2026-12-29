<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Purpose: The table for the sign-in limit counters.
 * Implements: NFR-16, D-15
 */
final class Version20261229010000 extends AbstractMigration
{
    /**
     * Purpose: Describe the migration in Doctrine's listings.
     *
     * @return string One sentence.
     */
    public function getDescription(): string
    {
        return 'Sign-in rate limit counters (D-15)';
    }

    /**
     * Purpose: Apply the change.
     *
     * @param Schema $schema Not used: the SQL is written by hand.
     */
    public function up(Schema $schema): void
    {
        // The table and column names Symfony's DoctrineDbalAdapter expects.
        // It would create the table itself on first use; this keeps it in migrations.
        $this->addSql(<<<'SQL'
            CREATE TABLE cache_items (
                item_id VARCHAR(255) NOT NULL PRIMARY KEY,
                item_data BYTEA NOT NULL,
                item_lifetime INTEGER DEFAULT NULL,
                item_time INTEGER NOT NULL
            )
            SQL);
    }

    /**
     * Purpose: Undo the change.
     *
     * @param Schema $schema Not used: the SQL is written by hand.
     */
    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE cache_items');
    }
}
