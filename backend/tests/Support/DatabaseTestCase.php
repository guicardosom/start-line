<?php

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Tests commit for real, so each one starts by emptying every table.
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
        $tables = $this->db->fetchFirstColumn(
            "SELECT tablename FROM pg_tables WHERE schemaname = 'public' AND tablename <> ?",
            ['doctrine_migration_versions'],
        );

        if ([] === $tables) {
            return;
        }

        // Table names can't be bound parameters, so they are quoted instead.
        $quoted = array_map($this->db->quoteSingleIdentifier(...), $tables);
        $this->db->executeStatement('TRUNCATE '.implode(', ', $quoted).' RESTART IDENTITY CASCADE');
    }
}
