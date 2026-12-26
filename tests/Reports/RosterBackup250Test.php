<?php
/**
 * Schema 2.5.0 roster backup: copy before ALTER, size skip, no overwrite, 14-day retention.
 */

namespace InterSoccer\ReportsRosters\Tests\Reports;

use InterSoccer\ReportsRosters\Core\DatabaseMigrator;
use InterSoccer\ReportsRosters\Core\Logger;
use InterSoccer\ReportsRosters\Tests\TestCase;
use Mockery;

class RosterBackup250Test extends TestCase {
    /** @var mixed */
    private $previous_wpdb;

    /** @var string|false */
    private $previous_error_log;

    /** @var string */
    private $log_file = '';

    protected function setUp(): void {
        parent::setUp();
        global $wpdb;
        $this->previous_wpdb = $wpdb;
        $this->previous_error_log = ini_get('error_log');
        $this->log_file = tempnam(sys_get_temp_dir(), 'rrbak250');
        if ($this->log_file !== false) {
            ini_set('error_log', $this->log_file);
        }
        require_once dirname(__DIR__, 2) . '/includes/db.php';
        $GLOBALS['intersoccer_test_option_store'] = [
            'intersoccer_db_version' => '2.4.0',
        ];
        $GLOBALS['intersoccer_test_current_user_caps'] = ['manage_options' => true];
        unset(
            $GLOBALS['intersoccer_test_apply_filters_callback'],
            $GLOBALS['intersoccer_test_is_admin'],
            $GLOBALS['intersoccer_test_wp_doing_ajax']
        );
    }

    protected function tearDown(): void {
        global $wpdb;
        $wpdb = $this->previous_wpdb;
        if ($this->log_file !== '' && is_file($this->log_file)) {
            unlink($this->log_file);
        }
        if ($this->previous_error_log !== false) {
            ini_set('error_log', (string) $this->previous_error_log);
        }
        unset(
            $GLOBALS['intersoccer_test_option_store'],
            $GLOBALS['intersoccer_test_apply_filters_callback'],
            $GLOBALS['intersoccer_test_is_admin'],
            $GLOBALS['intersoccer_test_current_user_caps'],
            $GLOBALS['intersoccer_test_wp_doing_ajax']
        );
        parent::tearDown();
    }

    public function test_backup_is_created_before_migration_alters_the_table_with_matching_rows(): void {
        $wpdb = $this->makeWpdb();
        $table = 'wp_intersoccer_rosters';
        $backup = $table . '_bak_2_5_0';

        $this->assertTrue(intersoccer_migrate_rosters_schema_2_5_0($wpdb, $table));

        $joined = implode("\n", $wpdb->queries);
        $create_pos = strpos($joined, "CREATE TABLE {$backup} LIKE {$table}");
        $insert_pos = strpos($joined, "INSERT INTO {$backup} SELECT * FROM {$table}");
        $alter_pos = strpos($joined, 'ADD COLUMN program_year');
        $this->assertNotFalse($create_pos);
        $this->assertNotFalse($insert_pos);
        $this->assertNotFalse($alter_pos);
        $this->assertLessThan($insert_pos, $create_pos);
        $this->assertLessThan($alter_pos, $insert_pos);
        $this->assertSame($wpdb->live_count, $wpdb->backup_count);
        $this->assertTrue($wpdb->backup_exists);
        $this->assertGreaterThan(0, (int) ($GLOBALS['intersoccer_test_option_store'][intersoccer_rosters_bak_2_5_0_created_option_name()] ?? 0));
        $this->assertStringNotContainsString('SET program_year', $joined);
    }

    public function test_backup_is_skipped_and_logged_when_over_the_row_limit_and_migration_still_runs(): void {
        $wpdb = $this->makeWpdb();
        $wpdb->live_count = 200001;
        $table = 'wp_intersoccer_rosters';

        $this->assertTrue(intersoccer_migrate_rosters_schema_2_5_0($wpdb, $table));

        $joined = implode("\n", $wpdb->queries);
        $this->assertStringNotContainsString('CREATE TABLE wp_intersoccer_rosters_bak_2_5_0', $joined);
        $this->assertStringContainsString('ADD COLUMN program_year', $joined);
        $this->assertFalse($wpdb->backup_exists);
        $this->assertStringContainsString('row count is over the limit', $this->readLog());
        $this->assertArrayNotHasKey(intersoccer_rosters_bak_2_5_0_created_option_name(), $GLOBALS['intersoccer_test_option_store']);
    }

    public function test_backup_is_skipped_and_logged_when_over_the_size_limit_and_migration_still_runs(): void {
        $wpdb = $this->makeWpdb();
        $wpdb->size_bytes = 536870913;
        $table = 'wp_intersoccer_rosters';

        $this->assertTrue(intersoccer_migrate_rosters_schema_2_5_0($wpdb, $table));

        $joined = implode("\n", $wpdb->queries);
        $this->assertStringNotContainsString('CREATE TABLE wp_intersoccer_rosters_bak_2_5_0', $joined);
        $this->assertStringContainsString('ADD COLUMN program_year', $joined);
        $this->assertFalse($wpdb->backup_exists);
        $this->assertStringContainsString('table size is over the limit', $this->readLog());
    }

    public function test_existing_backup_is_not_overwritten(): void {
        $wpdb = $this->makeWpdb();
        $wpdb->backup_exists = true;
        $wpdb->backup_count = 7;
        $table = 'wp_intersoccer_rosters';
        $backup = $table . '_bak_2_5_0';

        $this->assertTrue(intersoccer_migrate_rosters_schema_2_5_0($wpdb, $table));

        $joined = implode("\n", $wpdb->queries);
        $this->assertStringNotContainsString("CREATE TABLE {$backup}", $joined);
        $this->assertStringNotContainsString("INSERT INTO {$backup}", $joined);
        $this->assertStringNotContainsString("DROP TABLE IF EXISTS {$backup}", $joined);
        $this->assertSame(7, $wpdb->backup_count);
        $this->assertStringContainsString('ADD COLUMN program_year', $joined);
        $this->assertStringContainsString('already exists; kept unchanged', $this->readLog());
    }

    public function test_migration_still_runs_after_backup_success_skip_or_existing_backup(): void {
        $success = $this->makeWpdb();
        $this->assertTrue(intersoccer_migrate_rosters_schema_2_5_0($success, 'wp_intersoccer_rosters'));
        $this->assertStringContainsString('ADD COLUMN program_year', implode("\n", $success->queries));
        $this->assertTrue($success->backup_exists);

        $skip = $this->makeWpdb();
        $skip->live_count = 200001;
        $this->assertTrue(intersoccer_migrate_rosters_schema_2_5_0($skip, 'wp_intersoccer_rosters'));
        $this->assertStringContainsString('ADD COLUMN program_year', implode("\n", $skip->queries));
        $this->assertFalse($skip->backup_exists);

        $existing = $this->makeWpdb();
        $existing->backup_exists = true;
        $this->assertTrue(intersoccer_migrate_rosters_schema_2_5_0($existing, 'wp_intersoccer_rosters'));
        $this->assertStringContainsString('ADD COLUMN program_year', implode("\n", $existing->queries));
        $this->assertTrue($existing->backup_exists);
    }

    public function test_failed_backup_copy_drops_only_the_table_created_this_run_and_migration_continues(): void {
        $wpdb = $this->makeWpdb();
        $wpdb->fail_insert = true;
        $table = 'wp_intersoccer_rosters';
        $backup = $table . '_bak_2_5_0';

        $this->assertTrue(intersoccer_migrate_rosters_schema_2_5_0($wpdb, $table));

        $joined = implode("\n", $wpdb->queries);
        $this->assertStringContainsString("CREATE TABLE {$backup}", $joined);
        $this->assertStringContainsString("DROP TABLE IF EXISTS {$backup}", $joined);
        $this->assertStringContainsString('ADD COLUMN program_year', $joined);
        $this->assertFalse($wpdb->backup_exists);
        $this->assertStringContainsString('INSERT for schema 2.5.0 failed; migration continues', $this->readLog());
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_cleanup_keeps_the_new_backup_when_younger_than_fourteen_days_including_first_admin_load(): void {
        global $wpdb;
        $wpdb = $this->makeWpdb();
        $stamp = intersoccer_rosters_bak_2_5_0_created_option_name();

        $this->assertTrue(intersoccer_migrate_rosters_schema_2_5_0($wpdb, 'wp_intersoccer_rosters'));
        $this->assertTrue($wpdb->backup_exists);
        $this->assertGreaterThan(0, (int) $GLOBALS['intersoccer_test_option_store'][$stamp]);

        intersoccer_maybe_cleanup_rosters_bak_2_5_0();
        $this->assertTrue($wpdb->backup_exists);
        $this->assertStringNotContainsString('DROP TABLE IF EXISTS wp_intersoccer_rosters_bak_2_5_0', implode("\n", $wpdb->queries));

        $GLOBALS['intersoccer_test_option_store'][$stamp] = time() - (5 * 86400);
        intersoccer_maybe_cleanup_rosters_bak_2_5_0();
        $this->assertTrue($wpdb->backup_exists);
        $this->assertStringNotContainsString('DROP TABLE IF EXISTS wp_intersoccer_rosters_bak_2_5_0', implode("\n", $wpdb->queries));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_cleanup_drops_the_new_backup_only_after_fourteen_days(): void {
        global $wpdb;
        $wpdb = $this->makeWpdb();
        $wpdb->backup_exists = true;
        $stamp = intersoccer_rosters_bak_2_5_0_created_option_name();
        $GLOBALS['intersoccer_test_option_store'][$stamp] = time() - intersoccer_rosters_bak_2_5_0_retention_seconds() - 1;

        intersoccer_maybe_cleanup_rosters_bak_2_5_0();

        $this->assertFalse($wpdb->backup_exists);
        $this->assertStringContainsString('DROP TABLE IF EXISTS wp_intersoccer_rosters_bak_2_5_0', implode("\n", $wpdb->queries));
        $this->assertStringNotContainsString('bak_2_4_0', implode("\n", $wpdb->queries));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_schema_2_4_0_cleanup_does_not_drop_the_2_5_0_backup(): void {
        global $wpdb;
        $wpdb = $this->makeWpdb();
        $wpdb->backup_exists = true;
        $GLOBALS['intersoccer_test_option_store'][intersoccer_rosters_bak_2_4_0_created_option_name()] = time() - (20 * 86400);
        $GLOBALS['intersoccer_test_option_store'][intersoccer_rosters_bak_2_5_0_created_option_name()] = time();

        intersoccer_maybe_cleanup_rosters_bak_2_4_0();

        $joined = implode("\n", $wpdb->queries);
        $this->assertStringContainsString('DROP TABLE IF EXISTS wp_intersoccer_rosters_bak_2_4_0', $joined);
        $this->assertStringNotContainsString('bak_2_5_0', $joined);
        $this->assertTrue($wpdb->backup_exists);
    }

    public function test_automatic_admin_init_path_creates_the_backup(): void {
        global $wpdb;
        $previous_admin = $GLOBALS['intersoccer_test_is_admin'] ?? null;
        $GLOBALS['intersoccer_test_is_admin'] = true;
        if (function_exists('intersoccer_test_set_user_caps')) {
            intersoccer_test_set_user_caps(['manage_options' => true]);
        } else {
            $GLOBALS['intersoccer_test_current_user_caps'] = ['manage_options' => true];
        }
        $wpdb = $this->makeWpdb();

        intersoccer_maybe_migrate_rosters_schema_2_5_0();

        $joined = implode("\n", $wpdb->queries);
        $create_pos = strpos($joined, 'CREATE TABLE wp_intersoccer_rosters_bak_2_5_0 LIKE wp_intersoccer_rosters');
        $alter_pos = strpos($joined, 'ADD COLUMN program_year');
        $this->assertNotFalse($create_pos);
        $this->assertNotFalse($alter_pos);
        $this->assertLessThan($alter_pos, $create_pos);
        $this->assertTrue($wpdb->backup_exists);
        $this->assertSame('2.5.0', $GLOBALS['intersoccer_test_option_store']['intersoccer_db_version']);

        $query_count = count($wpdb->queries);
        intersoccer_maybe_migrate_rosters_schema_2_5_0();
        $this->assertCount($query_count, $wpdb->queries);

        if ($previous_admin === null) {
            unset($GLOBALS['intersoccer_test_is_admin']);
        } else {
            $GLOBALS['intersoccer_test_is_admin'] = $previous_admin;
        }
    }

    public function test_legacy_migrate_rosters_table_creates_the_backup_before_schema_2_5_0(): void {
        global $wpdb;
        $wpdb = $this->makeWpdb();
        $wpdb->columns = ['event_signature', 'is_placeholder', 'event_completed', 'season'];

        intersoccer_migrate_rosters_table();

        $joined = implode("\n", $wpdb->queries);
        $create_pos = strpos($joined, 'CREATE TABLE wp_intersoccer_rosters_bak_2_5_0 LIKE wp_intersoccer_rosters');
        $alter_pos = strpos($joined, 'ADD COLUMN program_year');
        $this->assertNotFalse($create_pos);
        $this->assertNotFalse($alter_pos);
        $this->assertLessThan($alter_pos, $create_pos);
        $this->assertSame('2.5.0', $GLOBALS['intersoccer_test_option_store']['intersoccer_db_version']);
    }

    public function test_upgrade_database_button_path_creates_the_backup_before_adding_the_column(): void {
        global $wpdb;
        $wpdb = $this->makeWpdb();
        $logger = Mockery::mock(Logger::class);
        $logger->shouldReceive('info')->andReturnNull();
        $logger->shouldReceive('debug')->andReturnNull();
        $logger->shouldReceive('error')->andReturnNull();

        $migrator = new DatabaseMigrator($logger);
        $method = new \ReflectionMethod(DatabaseMigrator::class, 'migrate_2_5_0');
        $method->setAccessible(true);
        $this->assertTrue($method->invoke($migrator));

        $joined = implode("\n", $wpdb->queries);
        $create_pos = strpos($joined, 'CREATE TABLE wp_intersoccer_rosters_bak_2_5_0 LIKE wp_intersoccer_rosters');
        $alter_pos = strpos($joined, 'ADD COLUMN program_year');
        $this->assertNotFalse($create_pos);
        $this->assertNotFalse($alter_pos);
        $this->assertLessThan($alter_pos, $create_pos);
        $this->assertTrue($wpdb->backup_exists);
    }

    public function test_backup_is_not_created_when_stored_schema_is_already_2_5_0(): void {
        $wpdb = $this->makeWpdb();
        $GLOBALS['intersoccer_test_option_store']['intersoccer_db_version'] = '2.5.0';

        intersoccer_maybe_backup_rosters_before_schema_2_5_0($wpdb, 'wp_intersoccer_rosters');

        $this->assertSame([], $wpdb->queries);
        $this->assertFalse($wpdb->backup_exists);
    }

    public function test_unreadable_size_skips_backup_and_migration_continues(): void {
        $wpdb = $this->makeWpdb();
        $wpdb->size_unreadable = true;

        $this->assertTrue(intersoccer_migrate_rosters_schema_2_5_0($wpdb, 'wp_intersoccer_rosters'));
        $joined = implode("\n", $wpdb->queries);
        $this->assertStringNotContainsString('CREATE TABLE wp_intersoccer_rosters_bak_2_5_0', $joined);
        $this->assertStringContainsString('ADD COLUMN program_year', $joined);
        $this->assertStringContainsString('table size could not be read', $this->readLog());
    }

    public function test_default_limits_are_two_hundred_thousand_rows_and_512_mb(): void {
        $this->assertSame(200000, INTERSOCCER_ROSTERS_BAK_2_5_0_MAX_ROWS);
        $this->assertSame(536870912, INTERSOCCER_ROSTERS_BAK_2_5_0_MAX_BYTES);
        $this->assertSame(200000, intersoccer_rosters_bak_2_5_0_max_rows());
        $this->assertSame(536870912, intersoccer_rosters_bak_2_5_0_max_bytes());
        $this->assertSame(14 * 86400, intersoccer_rosters_bak_2_5_0_retention_seconds());
    }

    /**
     * @return RosterBackup250Wpdb
     */
    private function makeWpdb() {
        $wpdb = new RosterBackup250Wpdb();
        $GLOBALS['wpdb'] = $wpdb;
        return $wpdb;
    }

    /**
     * @return string
     */
    private function readLog() {
        if ($this->log_file === '' || !is_file($this->log_file)) {
            return '';
        }
        return (string) file_get_contents($this->log_file);
    }
}

/**
 * In-memory wpdb stand-in for schema 2.5.0 backup tests. No real database.
 */
class RosterBackup250Wpdb {
    /** @var string */
    public $prefix = 'wp_';

    /** @var string */
    public $last_error = '';

    /** @var string[] */
    public $queries = [];

    /** @var string[] */
    public $columns = ['season'];

    /** @var int */
    public $live_count = 4;

    /** @var int */
    public $backup_count = 0;

    /** @var int */
    public $size_bytes = 1024;

    /** @var bool */
    public $size_unreadable = false;

    /** @var bool */
    public $backup_exists = false;

    /** @var bool */
    public $fail_create = false;

    /** @var bool */
    public $fail_insert = false;

    /** @var int */
    public $index_count = 0;

    /**
     * @param string $text
     * @return string
     */
    public function esc_like($text) {
        return addcslashes((string) $text, '_%\\');
    }

    /**
     * @param string $query
     * @param mixed  ...$args
     * @return string
     */
    public function prepare($query, ...$args) {
        $sql = (string) $query;
        foreach ($args as $arg) {
            $sql = preg_replace('/%s/', "'" . addslashes((string) $arg) . "'", $sql, 1);
        }
        return $sql;
    }

    /**
     * @param string|null $query
     * @param int         $x
     * @return string[]
     */
    public function get_col($query = null, $x = 0) {
        $this->queries[] = (string) $query;
        return $this->columns;
    }

    /**
     * @param string|null $query
     * @param int         $x
     * @param int         $y
     * @return string|null
     */
    public function get_var($query = null, $x = 0, $y = 0) {
        $sql = (string) $query;
        $this->queries[] = $sql;
        $normalized = str_replace('\\', '', $sql);
        if (strpos($normalized, 'SHOW TABLES') !== false) {
            if (strpos($normalized, 'bak_2_5_0') !== false) {
                return $this->backup_exists ? 'wp_intersoccer_rosters_bak_2_5_0' : null;
            }
            return null;
        }
        if (strpos($sql, 'information_schema.tables') !== false) {
            return $this->size_unreadable ? null : (string) $this->size_bytes;
        }
        if (strpos($sql, 'INFORMATION_SCHEMA.STATISTICS') !== false || strpos($sql, 'idx_program_year') !== false) {
            return (string) $this->index_count;
        }
        if (strpos($sql, 'COUNT(*)') !== false) {
            if (strpos($sql, 'bak_2_5_0') !== false) {
                return (string) $this->backup_count;
            }
            return (string) $this->live_count;
        }
        return null;
    }

    /**
     * @param string|null $query
     * @param string      $output
     * @return array<int,mixed>
     */
    public function get_results($query = null, $output = 'OBJECT') {
        $sql = (string) $query;
        $this->queries[] = $sql;
        if (strpos($sql, 'SHOW INDEX') !== false) {
            if ($this->index_count > 0) {
                return [(object) ['Key_name' => 'idx_program_year']];
            }
            return [];
        }
        if (strpos($sql, 'DESCRIBE') !== false) {
            $rows = [];
            foreach ($this->columns as $column) {
                $rows[] = ['Field' => $column];
            }
            return $rows;
        }
        return [];
    }

    /**
     * @param string $query
     * @return int|false
     */
    public function query($query) {
        $sql = (string) $query;
        $this->queries[] = $sql;
        if (strpos($sql, 'CREATE TABLE wp_intersoccer_rosters_bak_2_5_0') !== false) {
            if ($this->fail_create) {
                $this->last_error = 'create failed';
                return false;
            }
            $this->backup_exists = true;
            $this->backup_count = 0;
            return 0;
        }
        if (strpos($sql, 'INSERT INTO wp_intersoccer_rosters_bak_2_5_0') !== false) {
            if ($this->fail_insert) {
                $this->last_error = 'insert failed';
                return false;
            }
            $this->backup_count = $this->live_count;
            return $this->live_count;
        }
        if (strpos($sql, 'DROP TABLE IF EXISTS wp_intersoccer_rosters_bak_2_5_0') !== false) {
            $this->backup_exists = false;
            $this->backup_count = 0;
            return 0;
        }
        if (strpos($sql, 'ADD COLUMN program_year') !== false && !in_array('program_year', $this->columns, true)) {
            $this->columns[] = 'program_year';
            return 0;
        }
        if (strpos($sql, 'ADD KEY idx_program_year') !== false || strpos($sql, 'ADD  KEY idx_program_year') !== false) {
            $this->index_count = 1;
            return 0;
        }
        return 0;
    }
}
