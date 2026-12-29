<?php

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Purpose: Base class for tests that use the database. Tests commit for real, so each one
 * starts by emptying every table except the migration history.
 */
abstract class DatabaseTestCase extends WebTestCase
{
    protected KernelBrowser $client;
    protected Connection $db;

    protected function setUp(): void
    {
        parent::setUp();

        // createClient() boots the app, so it must come before getContainer().
        $this->client = static::createClient();
        $this->db = static::getContainer()->get(Connection::class);
        $this->truncateAllTables();
    }

    private function truncateAllTables(): void
    {
        // Never wipe the development data, whatever the config says.
        $database = $this->db->fetchOne('SELECT current_database()');
        if (!str_ends_with($database, '_test')) {
            throw new \LogicException(sprintf('Refusing to truncate "%s": not a test database.', $database));
        }

        $tables = $this->db->fetchFirstColumn(
            <<<'SQL'
                SELECT
                    tablename
                FROM pg_tables
                WHERE schemaname = 'public'
                    AND tablename <> :excluded;
                SQL,
            ['excluded' => 'doctrine_migration_versions'],
        );

        if ([] === $tables) {
            return;
        }

        // Table names can't be bound parameters, so they are quoted instead.
        $quoted = array_map($this->db->quoteSingleIdentifier(...), $tables);
        $this->db->executeStatement('TRUNCATE '.implode(', ', $quoted).' RESTART IDENTITY CASCADE');
    }
}
