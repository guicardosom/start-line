<?php

namespace App\Tests\Shared;

use App\Tests\Support\DatabaseTestCase;

/**
 * They are checked against the real database, so that a later migration can't quietly
 * break them.
 */
final class SchemaNamingTest extends DatabaseTestCase
{
    // Doctrine creates and names this one itself.
    private const NOT_OURS = 'doctrine_migration_versions';

    public function testTablesArePlural(): void
    {
        $tables = $this->db->fetchFirstColumn(
            <<<'SQL'
                SELECT
                    tablename
                FROM pg_tables
                WHERE schemaname = 'public'
                    AND tablename <> :ours
                ORDER BY tablename;
                SQL,
            ['ours' => self::NOT_OURS],
        );

        self::assertSame([
            'accounts',
            'cache_items',
            'distances',
            'events',
            'holds',
            'orders',
            'outbox_emails',
            'participants',
            'payments',
            'refunds',
            'registrations',
            'sessions',
        ], $tables);
    }

    public function testConstraintsAndIndexesStartWithTheirTypeAndTable(): void
    {
        // Constraints by type, then the indexes that aren't behind a constraint.
        $names = $this->db->fetchAllAssociative(
            <<<'SQL'
                SELECT
                    t.relname AS table_name,
                    c.conname AS name,
                    CASE c.contype WHEN 'p' THEN 'pk' WHEN 'f' THEN 'fk' WHEN 'u' THEN 'uq' WHEN 'c' THEN 'ck' END AS prefix
                FROM pg_constraint AS c
                INNER JOIN pg_class AS t
                    ON t.oid = c.conrelid
                WHERE c.connamespace = 'public'::regnamespace
                    AND c.contype <> 'n'
                    AND t.relname <> :ours
                UNION ALL
                SELECT
                    t.relname,
                    i.relname,
                    CASE WHEN x.indisunique THEN 'uq' ELSE 'idx' END
                FROM pg_index AS x
                INNER JOIN pg_class AS i
                    ON i.oid = x.indexrelid
                INNER JOIN pg_class AS t
                    ON t.oid = x.indrelid
                WHERE i.relnamespace = 'public'::regnamespace
                    AND t.relname <> :ours
                    AND NOT EXISTS (SELECT 1 FROM pg_constraint AS c WHERE c.conindid = x.indexrelid);
                SQL,
            ['ours' => self::NOT_OURS],
        );

        $wrong = [];
        foreach ($names as $row) {
            $start = $row['prefix'].'_'.$row['table_name'];
            // A primary key is just the start; everything else says what it covers.
            $right = 'pk' === $row['prefix'] ? $row['name'] === $start : str_starts_with($row['name'], $start.'_');
            if (!$right) {
                $wrong[] = $row['name'].' should start with '.$start;
            }
        }

        self::assertNotEmpty($names);
        self::assertSame([], $wrong);
    }

    public function testSequencesAndNotNullConstraintsFollowTheTableName(): void
    {
        // Neither is renamed along with its table.
        $wrong = $this->db->fetchFirstColumn(
            <<<'SQL'
                SELECT
                    s.relname
                FROM pg_class AS s
                INNER JOIN pg_depend AS d
                    ON d.objid = s.oid
                    AND d.deptype IN ('a', 'i')
                INNER JOIN pg_class AS t
                    ON t.oid = d.refobjid
                INNER JOIN pg_attribute AS a
                    ON a.attrelid = t.oid
                    AND a.attnum = d.refobjsubid
                WHERE s.relkind = 'S'
                    AND s.relnamespace = 'public'::regnamespace
                    AND s.relname <> t.relname || '_' || a.attname || '_seq'
                UNION ALL
                SELECT
                    c.conname
                FROM pg_constraint AS c
                INNER JOIN pg_class AS t
                    ON t.oid = c.conrelid
                INNER JOIN pg_attribute AS a
                    ON a.attrelid = t.oid
                    AND a.attnum = c.conkey[1]
                WHERE c.connamespace = 'public'::regnamespace
                    AND c.contype = 'n'
                    AND t.relname <> :ours
                    AND c.conname <> t.relname || '_' || a.attname || '_not_null';
                SQL,
            ['ours' => self::NOT_OURS],
        );

        self::assertSame([], $wrong);
    }
}
