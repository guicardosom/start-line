<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Purpose: Rename tables, constraints and indexes to the naming rules in CLAUDE.md. Only
 * names change: no data is rewritten. Earlier migrations keep the old names, because they
 * have already run.
 */
final class Version20261229030000 extends AbstractMigration
{
    // Old name => new name.
    private const TABLES = [
        'account' => 'accounts',
        'event' => 'events',
        'distance' => 'distances',
        'hold' => 'holds',
    ];

    // Keyed by the new table name. Renaming a primary key or unique constraint
    // renames the index behind it too.
    private const CONSTRAINTS = [
        'accounts' => [
            'account_pkey' => 'pk_accounts',
            'account_role_check' => 'ck_accounts_role_valid',
        ],
        'events' => [
            'event_pkey' => 'pk_events',
            'event_check' => 'ck_events_opens_before_closes',
            'event_status_check' => 'ck_events_status_valid',
            'event_organizer_id_fkey' => 'fk_events_organizer_id',
        ],
        'distances' => [
            'distance_pkey' => 'pk_distances',
            'distance_capacity_check' => 'ck_distances_capacity_not_negative',
            'distance_price_cents_check' => 'ck_distances_price_not_negative',
            'spots_within_capacity' => 'ck_distances_spots_within_capacity',
            'distance_event_id_fkey' => 'fk_distances_event_id',
        ],
        'orders' => [
            'orders_pkey' => 'pk_orders',
            'orders_price_not_negative' => 'ck_orders_price_not_negative',
            'orders_status_valid' => 'ck_orders_status_valid',
            'orders_account_id_fkey' => 'fk_orders_account_id',
            'orders_id_account_unique' => 'uq_orders_id_account_id',
        ],
        'holds' => [
            'hold_pkey' => 'pk_holds',
            'hold_status_valid' => 'ck_holds_status_valid',
            'hold_order_id_fkey' => 'fk_holds_order_id',
            'hold_account_id_fkey' => 'fk_holds_account_id',
            'hold_distance_id_fkey' => 'fk_holds_distance_id',
            'hold_account_matches_order' => 'fk_holds_order_id_account_id',
        ],
        'sessions' => ['sessions_pkey' => 'pk_sessions'],
        'cache_items' => ['cache_items_pkey' => 'pk_cache_items'],
    ];

    // Indexes that aren't behind a constraint.
    private const INDEXES = [
        'account_email_unique' => 'uq_accounts_email',
        'distance_event' => 'idx_distances_event_id',
        'orders_account' => 'idx_orders_account_id',
        'one_active_hold_per_account' => 'uq_holds_account_id',
        'active_holds_by_expiry' => 'idx_holds_expires_at',
        'hold_order' => 'idx_holds_order_id',
        'sessions_lifetime' => 'idx_sessions_sess_lifetime',
    ];

    // PostgreSQL names these after the table, and keeps the name when the table
    // is renamed: the ID sequence and one constraint per NOT NULL column.
    private const NOT_NULL_COLUMNS = [
        'account' => ['id', 'email', 'password_hash', 'role', 'created_at'],
        'event' => ['id', 'organizer_id', 'name', 'description', 'location', 'event_date', 'time_zone', 'opens_at', 'closes_at', 'status'],
        'distance' => ['id', 'event_id', 'name', 'price_cents', 'capacity', 'spots_taken'],
        'hold' => ['id', 'order_id', 'account_id', 'distance_id', 'status', 'expires_at'],
    ];

    /**
     * Purpose: Describe the migration in Doctrine's listings.
     *
     * @return string One sentence.
     */
    public function getDescription(): string
    {
        return 'Rename tables, constraints and indexes to the naming rules in CLAUDE.md';
    }

    /**
     * Purpose: Apply the change.
     *
     * @param Schema $schema Not used: the SQL is written by hand.
     */
    public function up(Schema $schema): void
    {
        foreach (self::TABLES as $old => $new) {
            $this->addSql("ALTER TABLE $old RENAME TO $new");
            $this->addSql("ALTER SEQUENCE {$old}_id_seq RENAME TO {$new}_id_seq");
            foreach (self::NOT_NULL_COLUMNS[$old] as $column) {
                $this->addSql("ALTER TABLE $new RENAME CONSTRAINT {$old}_{$column}_not_null TO {$new}_{$column}_not_null");
            }
        }
        foreach (self::CONSTRAINTS as $table => $names) {
            foreach ($names as $old => $new) {
                $this->addSql("ALTER TABLE $table RENAME CONSTRAINT $old TO $new");
            }
        }
        foreach (self::INDEXES as $old => $new) {
            $this->addSql("ALTER INDEX $old RENAME TO $new");
        }
    }

    /**
     * Purpose: Undo the change.
     *
     * @param Schema $schema Not used: the SQL is written by hand.
     */
    public function down(Schema $schema): void
    {
        foreach (self::INDEXES as $old => $new) {
            $this->addSql("ALTER INDEX $new RENAME TO $old");
        }
        foreach (self::CONSTRAINTS as $table => $names) {
            foreach ($names as $old => $new) {
                $this->addSql("ALTER TABLE $table RENAME CONSTRAINT $new TO $old");
            }
        }
        foreach (self::TABLES as $old => $new) {
            foreach (self::NOT_NULL_COLUMNS[$old] as $column) {
                $this->addSql("ALTER TABLE $new RENAME CONSTRAINT {$new}_{$column}_not_null TO {$old}_{$column}_not_null");
            }
            $this->addSql("ALTER SEQUENCE {$new}_id_seq RENAME TO {$old}_id_seq");
            $this->addSql("ALTER TABLE $new RENAME TO $old");
        }
    }
}
