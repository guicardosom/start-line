<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Purpose: The table for sign-in sessions.
 * Implements: D-4
 */
final class Version20261229000000 extends AbstractMigration
{
    /**
     * Purpose: Describe the migration in Doctrine's listings.
     *
     * @return string One sentence.
     */
    public function getDescription(): string
    {
        return 'Sign-in sessions (D-4)';
    }

    /**
     * Purpose: Apply the change.
     *
     * @param Schema $schema Not used: the SQL is written by hand.
     */
    public function up(Schema $schema): void
    {
        // The table and column names PdoSessionHandler expects.
        $this->addSql(<<<'SQL'
            CREATE TABLE sessions (
                sess_id VARCHAR(128) NOT NULL PRIMARY KEY,
                sess_data BYTEA NOT NULL,
                sess_lifetime INTEGER NOT NULL,
                sess_time INTEGER NOT NULL
            )
            SQL);
        // For deleting expired sessions.
        $this->addSql('CREATE INDEX sessions_lifetime ON sessions (sess_lifetime)');
    }

    /**
     * Purpose: Undo the change.
     *
     * @param Schema $schema Not used: the SQL is written by hand.
     */
    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE sessions');
    }
}
