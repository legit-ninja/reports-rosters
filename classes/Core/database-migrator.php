<?php
/**
 * Database Migrator Class
 * 
 * Handles database schema migrations and upgrades.
 * Provides safe, versioned migrations with rollback support.
 * 
 * @package InterSoccer\ReportsRosters\Core
 * @version 2.0.0
 * @author Jeremy Lee
 */

namespace InterSoccer\ReportsRosters\Core;

use InterSoccer\ReportsRosters\Exceptions\DatabaseException;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Database Migrator Class
 * 
 * Manages database schema migrations
 */
class DatabaseMigrator {
    
    /**
     * WordPress database instance
     * 
     * @var \wpdb
     */
    private $wpdb;
    
    /**
     * Logger instance
     * 
     * @var Logger
     */
    private $logger;
    
    /**
     * Current database version option name
     * 
     * @var string
     */
    const VERSION_OPTION = 'intersoccer_db_version';
    
    /**
     * Current schema version
     * 
     * @var string
     */
    const CURRENT_VERSION = '2.5.0';

    /** Migration mutex option (autoload=no). */
    const MIGRATION_LOCK_OPTION = 'intersoccer_rr_migration_lock';

    /** Stale lock threshold (seconds). */
    const MIGRATION_LOCK_STALE_SECONDS = 600;

    /** migrate() return: another upgrade request is in progress. */
    const RESULT_ALREADY_RUNNING = 'already_running';

    /** migrate() return: pre-existing backup without our retention stamp. */
    const RESULT_SKIPPED_UNRECOGNISED_BACKUP = 'skipped_unrecognised_backup';

    /** migrate() return: schema migrations ran successfully. */
    const RESULT_UPGRADED = 'upgraded';

    /** migrate() return: stored version already at CURRENT_VERSION; no work done. */
    const RESULT_ALREADY_CURRENT = 'already_current';

    /** migrate() return: migration failed. */
    const RESULT_FAILED = 'failed';
    
    /**
     * Constructor
     * 
     * @param Logger|null $logger Logger instance
     */
    public function __construct(Logger $logger = null) {
        global $wpdb;
        
        $this->wpdb = $wpdb;
        $this->logger = $logger ?: new Logger();
    }
    
    /**
     * Run database migrations
     * 
     * @return string One of RESULT_* constants.
     */
    public function migrate() {
        if (!$this->acquireMigrationLock()) {
            $this->logger->info('Database migration skipped: lock held by another run');
            return self::RESULT_ALREADY_RUNNING;
        }

        try {
            $current_version = $this->getCurrentVersion();
            $target_version = self::CURRENT_VERSION;
            
            $this->logger->info('Starting database migration', [
                'current_version' => $current_version,
                'target_version' => $target_version
            ]);
            
            // If already at current version, skip
            if (version_compare($current_version, $target_version, '>=')) {
                $this->logger->info('Database already at current version');
                return self::RESULT_ALREADY_CURRENT;
            }
            
            // Run migrations in order
            $migrations = $this->getMigrations();
            $migrations_applied = false;
            
            foreach ($migrations as $version => $migration) {
                // Skip if already at or past this version
                if (version_compare($current_version, $version, '>=')) {
                    continue;
                }
                
                $this->logger->info("Running migration: {$version}");
                
                try {
                    $result = call_user_func($migration);
                    
                    if ($result === self::RESULT_SKIPPED_UNRECOGNISED_BACKUP) {
                        $this->logger->warning('Migration stopped: unrecognised roster backup table present');
                        return self::RESULT_SKIPPED_UNRECOGNISED_BACKUP;
                    }

                    if ($result === false) {
                        throw new DatabaseException("Migration {$version} failed");
                    }
                    
                    // Update version after successful migration
                    $this->updateVersion($version);
                    $migrations_applied = true;
                    
                    $this->logger->info("Migration {$version} completed successfully");
                    
                } catch (\Exception $e) {
                    $this->logger->error("Migration {$version} failed", [
                        'error' => $e->getMessage()
                    ]);
                    throw $e;
                }
            }
            
            // Set final version
            $this->updateVersion($target_version);
            
            $this->logger->info('All database migrations completed successfully');
            
            return $migrations_applied ? self::RESULT_UPGRADED : self::RESULT_ALREADY_CURRENT;
            
        } catch (\Exception $e) {
            $this->logger->error('Database migration failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return self::RESULT_FAILED;
        } finally {
            $this->releaseMigrationLock();
        }
    }

    /**
     * Acquire migration mutex (stale locks after MIGRATION_LOCK_STALE_SECONDS may be taken over).
     *
     * @return bool
     */
    public function acquireMigrationLock() {
        $existing = get_option(self::MIGRATION_LOCK_OPTION, false);
        if ($existing !== false) {
            $age = time() - (int) $existing;
            if ($age < self::MIGRATION_LOCK_STALE_SECONDS) {
                return false;
            }
            $this->releaseMigrationLock();
        }

        $now = time();
        if (defined('INTERSOCCER_TESTING') && INTERSOCCER_TESTING) {
            if (!isset($GLOBALS['intersoccer_test_option_store']) || !is_array($GLOBALS['intersoccer_test_option_store'])) {
                $GLOBALS['intersoccer_test_option_store'] = [];
            }
            if (array_key_exists(self::MIGRATION_LOCK_OPTION, $GLOBALS['intersoccer_test_option_store'])) {
                return false;
            }
            $GLOBALS['intersoccer_test_option_store'][self::MIGRATION_LOCK_OPTION] = $now;
            return true;
        }

        return add_option(self::MIGRATION_LOCK_OPTION, $now, '', 'no');
    }

    /**
     * Release migration mutex.
     *
     * @return void
     */
    public function releaseMigrationLock() {
        if (defined('INTERSOCCER_TESTING') && INTERSOCCER_TESTING
            && isset($GLOBALS['intersoccer_test_option_store'][self::MIGRATION_LOCK_OPTION])) {
            unset($GLOBALS['intersoccer_test_option_store'][self::MIGRATION_LOCK_OPTION]);
        }
        delete_option(self::MIGRATION_LOCK_OPTION);
    }
    
    /**
     * Get current database version
     * 
     * @return string Current version
     */
    public function getCurrentVersion() {
        return get_option(self::VERSION_OPTION, '1.0.0');
    }
    
    /**
     * Update database version
     * 
     * @param string $version Version to set
     * @return bool Success status
     */
    private function updateVersion($version) {
        return update_option(self::VERSION_OPTION, $version);
    }
    
    /**
     * Get migration functions
     * 
     * @return array Migration functions keyed by version
     */
    private function getMigrations() {
        return [
            '2.0.0' => [$this, 'migrate_2_0_0'],
            '2.1.0' => [$this, 'migrate_2_1_0'],
            '2.2.0' => [$this, 'migrate_2_2_0'],
            '2.3.0' => [$this, 'migrate_2_3_0'],
            '2.4.0' => [$this, 'migrate_2_4_0'],
            '2.5.0' => [$this, 'migrate_2_5_0'],
        ];
    }
    
    /**
     * Migration for version 2.0.0
     * Adds event_signature and is_placeholder columns
     * 
     * @return bool Success status
     */
    private function migrate_2_0_0() {
        $table = $this->wpdb->prefix . 'intersoccer_rosters';
        
        try {
            // Add event_signature column
            if (!$this->columnExists($table, 'event_signature')) {
                $this->logger->info('Adding event_signature column');
                
                $result = $this->wpdb->query(
                    "ALTER TABLE {$table} 
                     ADD COLUMN event_signature varchar(255) DEFAULT '' AFTER girls_only"
                );
                
                if ($result === false) {
                    throw new DatabaseException('Failed to add event_signature column');
                }
                
                // Add index
                $this->addIndex($table, 'idx_event_signature', 'event_signature(100)');
                
                $this->logger->info('event_signature column added successfully');
            }
            
            // Add is_placeholder column
            if (!$this->columnExists($table, 'is_placeholder')) {
                $this->logger->info('Adding is_placeholder column');
                
                $result = $this->wpdb->query(
                    "ALTER TABLE {$table} 
                     ADD COLUMN is_placeholder TINYINT(1) DEFAULT 0 AFTER event_signature"
                );
                
                if ($result === false) {
                    throw new DatabaseException('Failed to add is_placeholder column');
                }
                
                // Add index
                $this->addIndex($table, 'idx_is_placeholder', 'is_placeholder');
                
                $this->logger->info('is_placeholder column added successfully');
            }
            
            return true;
            
        } catch (\Exception $e) {
            $this->logger->error('Migration 2.0.0 failed', [
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }
    
    /**
     * Migration for version 2.1.0
     * Adds event_completed column
     * 
     * @return bool Success status
     */
    private function migrate_2_1_0() {
        $table = $this->wpdb->prefix . 'intersoccer_rosters';
        
        try {
            // Add event_completed column
            if (!$this->columnExists($table, 'event_completed')) {
                $this->logger->info('Adding event_completed column');
                
                $result = $this->wpdb->query(
                    "ALTER TABLE {$table} 
                     ADD COLUMN event_completed TINYINT(1) DEFAULT 0 AFTER is_placeholder"
                );
                
                if ($result === false) {
                    throw new DatabaseException('Failed to add event_completed column');
                }
                
                // Add index
                $this->addIndex($table, 'idx_event_completed', 'event_completed');
                
                $this->logger->info('event_completed column added successfully');
            }
            
            return true;
            
        } catch (\Exception $e) {
            $this->logger->error('Migration 2.1.0 failed', [
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Migration for version 2.2.0
     * start_date / end_date column defaults NULL (no 1970 sentinel on insert omit).
     *
     * @return bool Success status
     */
    private function migrate_2_2_0() {
        $table = $this->wpdb->prefix . 'intersoccer_rosters';

        try {
            $this->logger->info('Setting start_date and end_date DEFAULT NULL');
            $ok_start = $this->wpdb->query("ALTER TABLE {$table} MODIFY start_date date DEFAULT NULL");
            $ok_end = $this->wpdb->query("ALTER TABLE {$table} MODIFY end_date date DEFAULT NULL");
            if ($ok_start === false || $ok_end === false) {
                throw new DatabaseException('Failed to modify start_date/end_date defaults');
            }
            return true;
        } catch (\Exception $e) {
            $this->logger->error('Migration 2.2.0 failed', [
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Migration for version 2.3.0
     * Normalize legacy 1970-01-01 roster dates to NULL (signatures unchanged).
     *
     * @return bool Success status
     */
    private function migrate_2_3_0() {
        $table = $this->wpdb->prefix . 'intersoccer_rosters';

        try {
            $this->logger->info('Normalizing legacy 1970-01-01 roster start/end dates to NULL');
            $ok_start = $this->wpdb->query(
                "UPDATE {$table} SET start_date = NULL WHERE start_date = '1970-01-01'"
            );
            $ok_end = $this->wpdb->query(
                "UPDATE {$table} SET end_date = NULL WHERE end_date = '1970-01-01'"
            );
            if ($ok_start === false || $ok_end === false) {
                throw new DatabaseException('Failed to normalize legacy roster dates');
            }
            return true;
        } catch (\Exception $e) {
            $this->logger->error('Migration 2.3.0 failed', [
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Migration for version 2.4.0
     * Widen event_type, times and camp_times (where present) with verified backup-before-ALTER.
     *
     * @return bool Success status
     */
    private function migrate_2_4_0() {
        $table = $this->wpdb->prefix . 'intersoccer_rosters';
        if (!function_exists('intersoccer_migrate_rosters_schema_2_4_0')) {
            $db_file = dirname(__DIR__, 2) . '/includes/db.php';
            if (is_readable($db_file)) {
                require_once $db_file;
            }
        }
        if (!function_exists('intersoccer_migrate_rosters_schema_2_4_0')) {
            $this->logger->error('Migration 2.4.0 failed: schema helper not loaded');
            return false;
        }
        try {
            $this->logger->info('Running roster schema 2.4.0 varchar widen with backup verification');
            $ok = intersoccer_migrate_rosters_schema_2_4_0($this->wpdb, $table);
            if ($ok === self::RESULT_SKIPPED_UNRECOGNISED_BACKUP) {
                return self::RESULT_SKIPPED_UNRECOGNISED_BACKUP;
            }
            if (!$ok) {
                throw new DatabaseException('Roster schema 2.4.0 migration aborted');
            }
            return true;
        } catch (\Exception $e) {
            $this->logger->error('Migration 2.4.0 failed', [
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Migration for version 2.5.0
     * Add nullable program_year and idx_program_year. Does not backfill row values.
     *
     * @return bool Success status
     */
    private function migrate_2_5_0() {
        $table = $this->wpdb->prefix . 'intersoccer_rosters';
        try {
            if (!function_exists('intersoccer_maybe_backup_rosters_before_schema_2_5_0')) {
                $db_file = dirname(__DIR__, 2) . '/includes/db.php';
                if (is_readable($db_file)) {
                    require_once $db_file;
                }
            }
            if (function_exists('intersoccer_maybe_backup_rosters_before_schema_2_5_0')) {
                intersoccer_maybe_backup_rosters_before_schema_2_5_0($this->wpdb, $table);
            }
            $this->logger->info('Adding nullable program_year column without backfill');
            if (!$this->addColumn($table, 'program_year', 'smallint unsigned DEFAULT NULL', 'season')) {
                throw new DatabaseException('Failed to add program_year column');
            }
            if (!$this->addIndex($table, 'idx_program_year', 'program_year')) {
                throw new DatabaseException('Failed to add idx_program_year');
            }
            return true;
        } catch (\Exception $e) {
            $this->logger->error('Migration 2.5.0 failed', [
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }
    
    /**
     * Check if column exists in table
     * 
     * @param string $table Table name
     * @param string $column Column name
     * @return bool Column exists
     */
    public function columnExists($table, $column) {
        $columns = $this->wpdb->get_col("DESCRIBE {$table}", 0);
        return in_array($column, $columns);
    }
    
    /**
     * Check if index exists on table
     * 
     * @param string $table Table name
     * @param string $index_name Index name
     * @return bool Index exists
     */
    public function indexExists($table, $index_name) {
        $indexes = $this->wpdb->get_results("SHOW INDEX FROM {$table}");
        $index_names = array_column($indexes, 'Key_name');
        return in_array($index_name, $index_names);
    }
    
    /**
     * Add column to table if it doesn't exist
     * 
     * @param string $table Table name
     * @param string $column Column name
     * @param string $definition Column definition
     * @param string $after Add after this column (optional)
     * @return bool Success status
     */
    public function addColumn($table, $column, $definition, $after = null) {
        try {
            if ($this->columnExists($table, $column)) {
                $this->logger->debug("Column {$column} already exists in {$table}");
                return true;
            }
            
            $sql = "ALTER TABLE {$table} ADD COLUMN {$column} {$definition}";
            
            if ($after) {
                $sql .= " AFTER {$after}";
            }
            
            $result = $this->wpdb->query($sql);
            
            if ($result === false) {
                throw new DatabaseException("Failed to add column {$column}: " . $this->wpdb->last_error);
            }
            
            $this->logger->info("Added column {$column} to {$table}");
            
            return true;
            
        } catch (\Exception $e) {
            $this->logger->error("Failed to add column {$column}", [
                'table' => $table,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }
    
    /**
     * Add index to table if it doesn't exist
     * 
     * @param string $table Table name
     * @param string $index_name Index name
     * @param string $columns Columns to index
     * @param string $type Index type (KEY, UNIQUE, FULLTEXT)
     * @return bool Success status
     */
    public function addIndex($table, $index_name, $columns, $type = 'KEY') {
        try {
            if ($this->indexExists($table, $index_name)) {
                $this->logger->debug("Index {$index_name} already exists on {$table}");
                return true;
            }
            
            $sql = "ALTER TABLE {$table} ADD {$type} {$index_name} ({$columns})";
            
            $result = $this->wpdb->query($sql);
            
            if ($result === false) {
                throw new DatabaseException("Failed to add index {$index_name}: " . $this->wpdb->last_error);
            }
            
            $this->logger->info("Added index {$index_name} to {$table}");
            
            return true;
            
        } catch (\Exception $e) {
            $this->logger->error("Failed to add index {$index_name}", [
                'table' => $table,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }
    
    /**
     * Drop column from table if it exists
     * 
     * @param string $table Table name
     * @param string $column Column name
     * @return bool Success status
     */
    public function dropColumn($table, $column) {
        try {
            if (!$this->columnExists($table, $column)) {
                $this->logger->debug("Column {$column} doesn't exist in {$table}");
                return true;
            }
            
            $sql = "ALTER TABLE {$table} DROP COLUMN {$column}";
            
            $result = $this->wpdb->query($sql);
            
            if ($result === false) {
                throw new DatabaseException("Failed to drop column {$column}: " . $this->wpdb->last_error);
            }
            
            $this->logger->info("Dropped column {$column} from {$table}");
            
            return true;
            
        } catch (\Exception $e) {
            $this->logger->error("Failed to drop column {$column}", [
                'table' => $table,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }
    
    /**
     * Rename column in table
     * 
     * @param string $table Table name
     * @param string $old_name Old column name
     * @param string $new_name New column name
     * @param string $definition Column definition
     * @return bool Success status
     */
    public function renameColumn($table, $old_name, $new_name, $definition) {
        try {
            if (!$this->columnExists($table, $old_name)) {
                throw new DatabaseException("Column {$old_name} doesn't exist");
            }
            
            if ($this->columnExists($table, $new_name)) {
                $this->logger->debug("Column {$new_name} already exists");
                return true;
            }
            
            $sql = "ALTER TABLE {$table} CHANGE {$old_name} {$new_name} {$definition}";
            
            $result = $this->wpdb->query($sql);
            
            if ($result === false) {
                throw new DatabaseException("Failed to rename column: " . $this->wpdb->last_error);
            }
            
            $this->logger->info("Renamed column {$old_name} to {$new_name} in {$table}");
            
            return true;
            
        } catch (\Exception $e) {
            $this->logger->error("Failed to rename column", [
                'table' => $table,
                'old_name' => $old_name,
                'new_name' => $new_name,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }
    
    /**
     * Get list of all migrations that have been run
     * 
     * @return array Migration history
     */
    public function getMigrationHistory() {
        return get_option('intersoccer_migration_history', []);
    }
    
    /**
     * Record migration in history
     * 
     * @param string $version Migration version
     * @param bool $success Success status
     * @return bool Update success
     */
    private function recordMigration($version, $success = true) {
        $history = $this->getMigrationHistory();
        
        $history[] = [
            'version' => $version,
            'success' => $success,
            'timestamp' => current_time('mysql'),
            'user_id' => get_current_user_id()
        ];
        
        return update_option('intersoccer_migration_history', $history);
    }
}



