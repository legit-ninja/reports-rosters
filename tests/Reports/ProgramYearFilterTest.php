<?php

namespace InterSoccer\ReportsRosters\Tests\Reports;

use InterSoccer\ReportsRosters\Core\Database;
use InterSoccer\ReportsRosters\Core\Logger;
use InterSoccer\ReportsRosters\Data\Models\Player;
use InterSoccer\ReportsRosters\Data\Models\Roster;
use InterSoccer\ReportsRosters\Data\Repositories\RosterRepository;
use InterSoccer\ReportsRosters\Services\RosterBuilder;
use InterSoccer\ReportsRosters\Services\RosterListingService;
use InterSoccer\ReportsRosters\Tests\TestCase;
use Mockery;
use ReflectionMethod;

/**
 * Stored program_year filter: resolver writes, SQL before GROUP BY, list pages, export, admin backfill.
 */
class ProgramYearFilterTest extends TestCase {
    protected function setUp(): void {
        parent::setUp();
        if (!function_exists('sanitize_text_field')) {
            eval('function sanitize_text_field($str) { return trim((string) $str); }');
        }
        if (!function_exists('intersoccer_normalize_season_for_display')) {
            eval('function intersoccer_normalize_season_for_display($season) { return (string) $season; }');
        }
        if (!function_exists('intersoccer_rr_advanced_tools_handle_request')) {
            require_once dirname(__DIR__, 2) . '/includes/advanced-tools-admin.php';
        }
        if (!function_exists('intersoccer_roster_report_prime_program_year_meta_from_rows')) {
            require_once dirname(__DIR__, 2) . '/includes/roster-report-loader.php';
        }
        $GLOBALS['intersoccer_rr_test_program_year_backfill_writes'] = [];
        unset($GLOBALS['intersoccer_test_apply_filters_callback'], $GLOBALS['intersoccer_test_order_item_meta']);
    }

    protected function tearDown(): void {
        unset(
            $GLOBALS['intersoccer_rr_test_program_year_backfill_rows'],
            $GLOBALS['intersoccer_rr_test_program_year_backfill_writes'],
            $GLOBALS['intersoccer_test_apply_filters_callback'],
            $GLOBALS['intersoccer_test_order_item_meta'],
            $GLOBALS['intersoccer_test_is_admin']
        );
        if (class_exists('InterSoccerRRTestMeta')) {
            \InterSoccerRRTestMeta::reset();
        }
        parent::tearDown();
    }

    public function test_storage_helper_uses_resolver_and_ignores_start_date(): void {
        $this->assertSame(
            2027,
            intersoccer_roster_program_year_for_storage(['Year' => '2027'], 0, 0, 'Evergreen')
        );
        $this->assertSame(
            2027,
            intersoccer_roster_program_year_for_storage(
                ['season' => 'Winter 2027', 'start_date' => '2026-11-02'],
                0,
                0,
                'Winter 2027'
            )
        );
        $this->assertNull(
            intersoccer_roster_program_year_for_storage(
                ['season' => 'Evergreen', 'start_date' => '2026-11-02'],
                0,
                0,
                'Evergreen'
            )
        );
        $this->assertSame('unknown', intersoccer_roster_program_year_unknown_value());
    }

    public function test_storage_helper_follows_default_language_post(): void {
        \InterSoccerRRTestMeta::$data[9002]['attribute_pa_program-year'] = '2027';
        $GLOBALS['intersoccer_test_apply_filters_callback'] = static function ($hook, $value, ...$args) {
            if ($hook === 'wpml_default_language') {
                return 'en';
            }
            if ($hook === 'wpml_object_id' && (int) $value === 9001) {
                return 9002;
            }
            return $value;
        };

        $year = intersoccer_roster_program_year_for_storage([], 9001, 0, 'Evergreen');

        $this->assertSame(2027, $year);
    }

    public function test_builder_stores_resolved_year_not_start_date_year(): void {
        $builder = new RosterBuilder(new Logger());
        $player = new Player([
            'first_name' => 'Fixture',
            'last_name' => 'Player',
            'player_index' => 0,
        ]);
        $method = new ReflectionMethod(RosterBuilder::class, 'buildRosterData');
        $method->setAccessible(true);

        $cross_year = $method->invoke($builder, [
            'order_id' => 1001,
            'order_item_id' => 1002,
            'product_id' => 4242,
            'variation_id' => 0,
            'customer_id' => 7,
            'activity_type' => 'Course',
            'venue' => 'geneva-venue',
            'season' => 'Winter 2027',
            'Year' => '2027',
            'start_date' => '2026-11-02',
            'program_year' => 2026,
        ], $player, [
            'email' => 'guardian@example.test',
            'phone' => '000',
            'first_name' => 'Guardian',
            'last_name' => 'Fixture',
            'emergency_contact' => '',
            'emergency_phone' => '',
        ]);
        $this->assertSame(2027, $cross_year['program_year']);

        $unresolved = $method->invoke($builder, [
            'order_id' => 1001,
            'order_item_id' => 1003,
            'product_id' => 4242,
            'variation_id' => 0,
            'customer_id' => 7,
            'activity_type' => 'Course',
            'venue' => 'geneva-venue',
            'season' => 'Evergreen',
            'start_date' => '2026-11-02',
        ], $player, [
            'email' => 'guardian@example.test',
            'phone' => '000',
            'first_name' => 'Guardian',
            'last_name' => 'Fixture',
            'emergency_contact' => '',
            'emergency_phone' => '',
        ]);
        $this->assertNull($unresolved['program_year']);
    }

    public function test_model_accepts_program_year(): void {
        $roster = new Roster(['program_year' => 2027, 'season' => 'Evergreen']);
        $this->assertSame(2027, $roster->program_year);
        $blank = new Roster(['program_year' => null]);
        $this->assertNull($blank->program_year);
    }

    public function test_listing_sql_filters_year_before_group_by(): void {
        $captured = $this->captureListingSql([
            'activity_type' => ['Course'],
            'program_year' => '2027',
        ]);
        $year_at = strpos($captured['sql'], 'r.program_year = %d');
        $group_at = strpos($captured['sql'], 'GROUP BY');
        $this->assertNotFalse($year_at);
        $this->assertNotFalse($group_at);
        $this->assertLessThan($group_at, $year_at);
        $this->assertContains(2027, $captured['values']);
        $this->assertNotContains('unknown', $captured['values']);
        $this->assertStringNotContainsString("program_year = ''", $captured['sql']);
        $this->assertStringNotContainsString('program_year = %s', $captured['sql']);

        $unknown = $this->captureListingSql([
            'activity_type' => ['Camp'],
            'program_year' => 'unknown',
        ]);
        $null_at = strpos($unknown['sql'], 'r.program_year IS NULL');
        $unknown_group = strpos($unknown['sql'], 'GROUP BY');
        $this->assertNotFalse($null_at);
        $this->assertNotFalse($unknown_group);
        $this->assertLessThan($unknown_group, $null_at);
        $this->assertNotContains('unknown', $unknown['values']);

        $distinct = $this->captureListingSql([
            'activity_type' => ['Tournament'],
            'venue' => 'geneva-venue',
        ], ['distinct_program_year' => true]);
        $this->assertStringContainsString('SELECT DISTINCT r.program_year', $distinct['sql']);
        $this->assertStringNotContainsString('GROUP BY', $distinct['sql']);
        $this->assertStringNotContainsString('program_year =', $distinct['sql']);
    }

    public function test_listing_service_forwards_program_year_for_each_page_and_consolidated_view(): void {
        $repository = Mockery::mock(RosterRepository::class);
        $captured = [];
        $repository->shouldReceive('getListingAggregates')
            ->andReturnUsing(function ($criteria, $options = []) use (&$captured) {
                $captured[] = ['criteria' => $criteria, 'options' => $options];
                if (!empty($options['distinct_program_year'])) {
                    return [
                        ['program_year' => 2027],
                        ['program_year' => 2026],
                        ['program_year' => null],
                    ];
                }
                $year = (string) ($criteria['program_year'] ?? '');
                $activity = $criteria['activity_type'] ?? 'Course';
                if (is_array($activity)) {
                    $activity = (string) reset($activity);
                }
                $row_for = function ($signature, $program_year, $order_item_id) use ($activity) {
                    $row = $this->listingRow($signature, $program_year, $order_item_id);
                    $row['activity_type'] = $activity;
                    if (stripos($activity, 'camp') !== false) {
                        $row['camp_terms'] = 'summer-week-1';
                        $row['course_day'] = '';
                    } elseif (stripos($activity, 'tournament') !== false) {
                        $row['camp_terms'] = '';
                        $row['course_day'] = '';
                    }
                    return $row;
                };
                if ($year === '2027') {
                    return [$row_for('shared-signature', 2027, 701)];
                }
                if ($year === 'unknown') {
                    return [$row_for('shared-signature', null, 700)];
                }
                return [
                    $row_for('shared-signature', 2027, 701),
                    $row_for('shared-signature', 2026, 700),
                ];
            });

        $service = new RosterListingService(null, $repository);
        $filters = ['program_year' => '2027', 'season' => 'Winter 2027'];

        foreach ([true, false] as $consolidated) {
            $camps = $service->getCampListings($filters, [], false, $consolidated);
            $this->assertNotEmpty($camps['display_groups']);
            $this->assertSame(2027, $camps['display_groups'][0]['program_year']);
            $this->assertNotContains(700, $camps['display_groups'][0]['order_item_ids']);
            $this->assertContains(2026, $camps['filters']['program_years']);

            $courses = $service->getCourseListings($filters, [], false, $consolidated);
            $this->assertNotEmpty($courses['display_groups']);
            $this->assertSame(2027, $courses['display_groups'][0]['program_year']);
        }

        $girls = $service->getGirlsOnlyListings($filters);
        $this->assertArrayHasKey('program_years', $girls['filters']);
        $tournaments = $service->getTournamentListings($filters);
        $this->assertArrayHasKey('program_years', $tournaments['filters']);

        $unknown = $service->getCampListings(['program_year' => 'unknown'], [], false, true);
        $this->assertNotEmpty($unknown['display_groups']);
        $this->assertNull($unknown['display_groups'][0]['program_year']);

        $main = array_values(array_filter($captured, static function ($call) {
            return empty($call['options']['distinct_program_year']);
        }));
        $this->assertNotEmpty($main);
        foreach ($main as $call) {
            $this->assertArrayHasKey('program_year', $call['criteria']);
            $this->assertContains($call['criteria']['program_year'], ['2027', 'unknown']);
            $this->assertArrayNotHasKey('season', $call['criteria']);
        }
        $distinct = array_values(array_filter($captured, static function ($call) {
            return !empty($call['options']['distinct_program_year']);
        }));
        $this->assertNotEmpty($distinct);
        foreach ($distinct as $call) {
            $this->assertArrayNotHasKey('program_year', $call['criteria']);
            $this->assertTrue((bool) $call['options']['skip_cache']);
        }
    }

    public function test_list_pages_and_export_keep_program_year(): void {
        $root = dirname(__DIR__, 2);
        $rosters = (string) file_get_contents($root . '/includes/rosters.php');
        $this->assertNotFalse(strpos($rosters, "['season', 'venue', 'camp_terms', 'age_group', 'city', 'status', 'girls_only_mode', 'program_year']"));
        $this->assertNotFalse(strpos($rosters, "['season', 'venue', 'course_day', 'age_group', 'city', 'status', 'girls_only_mode', 'program_year']"));
        $this->assertNotFalse(strpos($rosters, "['season', 'type', 'venue', 'camp_terms', 'course_day', 'age_group', 'city', 'status', 'program_year']"));
        $this->assertNotFalse(strpos($rosters, "['season', 'venue', 'age_group', 'city', 'times', 'program_year']"));

        $parsed = intersoccer_roster_export_parse_filter_post([
            'program_year' => '2027',
            'season' => 'Winter 2027',
            'venue' => 'geneva-venue',
        ]);
        $this->assertSame('2027', $parsed['program_year']);
        foreach (['camps', 'courses', 'girls_only', 'tournaments'] as $type) {
            $filters = intersoccer_roster_export_listing_filters($type, $parsed);
            $this->assertSame('2027', $filters['program_year']);
        }
        $this->assertSame([], intersoccer_roster_export_listing_filters('all', $parsed));
        $this->assertSame([], intersoccer_roster_export_listing_filters('other', $parsed));
    }

    public function test_schema_migration_adds_column_without_backfill(): void {
        $root = dirname(__DIR__, 2);
        $db = (string) file_get_contents($root . '/includes/db.php');
        $this->assertNotFalse(strpos($db, 'program_year smallint unsigned DEFAULT NULL'));
        $this->assertNotFalse(strpos($db, 'KEY idx_program_year (program_year)'));
        $this->assertNotFalse(strpos($db, 'function intersoccer_migrate_rosters_schema_2_5_0'));
        $start = strpos($db, 'function intersoccer_migrate_rosters_schema_2_5_0');
        $body = substr($db, $start, 1200);
        $this->assertStringNotContainsString('SET program_year', $body);
        $migrator = (string) file_get_contents($root . '/classes/Core/database-migrator.php');
        $this->assertNotFalse(strpos($migrator, "const CURRENT_VERSION = '2.5.0'"));
        $this->assertStringContainsString('without backfill', $migrator);
    }

    public function test_program_year_backfill_preview_writes_nothing_and_apply_updates_only_the_column(): void {
        $this->seedBackfillRows();
        $preview = intersoccer_rr_tool_program_year_backfill(true, ['id_from' => '1', 'id_to' => '4']);
        $this->assertSame([], $GLOBALS['intersoccer_rr_test_program_year_backfill_writes']);
        $this->assertSame(4, $preview['counts']['scanned']);
        $this->assertSame(2, $preview['counts']['updated']);
        $this->assertSame(2, $preview['counts']['changed']);
        $this->assertSame(2, $preview['counts']['already_set']);
        $this->assertSame(1, $preview['counts']['unresolved']);
        $this->assertSame([], $preview['rows']);
        $this->assertFalse($preview['wrote']);

        $only_null = intersoccer_rr_tool_program_year_backfill(true, [
            'id_from' => '1',
            'id_to' => '4',
            'only_null' => 'yes',
        ]);
        $this->assertSame(2, $only_null['counts']['scanned']);
        $this->assertSame(1, $only_null['counts']['updated']);

        $applied = intersoccer_rr_tool_program_year_backfill(false, ['id_from' => '1', 'id_to' => '4']);
        $this->assertTrue($applied['wrote']);
        $this->assertCount(2, $GLOBALS['intersoccer_rr_test_program_year_backfill_writes']);
        foreach ($GLOBALS['intersoccer_rr_test_program_year_backfill_writes'] as $write) {
            $this->assertSame(['id', 'program_year'], array_keys($write));
            $this->assertSame(2027, $write['program_year']);
        }
    }

    public function test_program_year_backfill_contract_gates_capability_and_shop_wide_apply(): void {
        if (!function_exists('intersoccer_test_set_user_caps')) {
            $this->markTestSkipped('Repair capability stub is unavailable.');
        }
        intersoccer_test_set_user_caps(['manage_options' => true]);
        try {
            $this->postBackfill('preview');
            $this->fail('Missing repair capability should stop the request.');
        } catch (\Exception $e) {
            $this->assertStringContainsString('permission', strtolower($e->getMessage()));
        }

        intersoccer_test_set_user_caps([
            'intersoccer_run_repairs' => true,
            'manage_options' => true,
        ]);
        $this->seedBackfillRows();
        $GLOBALS['intersoccer_rr_test_program_year_backfill_writes'] = [];
        $preview = $this->postBackfill('preview');
        $this->assertSame([], $GLOBALS['intersoccer_rr_test_program_year_backfill_writes']);
        $this->assertNotSame('error', $preview['type']);

        $refused = $this->postBackfill('apply', [
            'intersoccer_rr_repair_phrase' => 'APPLY',
        ]);
        $this->assertSame('error', $refused['type']);
        $this->assertStringContainsString('GLOBAL', $refused['message']);
        $this->assertSame([], $GLOBALS['intersoccer_rr_test_program_year_backfill_writes']);

        $applied = $this->postBackfill('apply', [
            'intersoccer_rr_repair_phrase' => 'APPLY',
            'intersoccer_rr_repair_global' => 'GLOBAL',
        ]);
        $this->assertNotSame('error', $applied['type']);
        $this->assertNotEmpty($GLOBALS['intersoccer_rr_test_program_year_backfill_writes']);
    }

    /**
     * @param array<string,mixed> $filters
     * @param array<string,mixed> $options
     * @return array{sql:string,values:array<int,mixed>}
     */
    private function captureListingSql(array $filters, array $options = []): array {
        global $wpdb;
        $previous = $wpdb;
        $logger = Mockery::mock(Logger::class);
        $logger->shouldReceive('debug')->andReturnNull();
        $logger->shouldReceive('error')->andReturnNull();
        $logger->shouldReceive('info')->andReturnNull();

        $mock = Mockery::mock('wpdb');
        $mock->prefix = 'wp_';
        $mock->posts = 'wp_posts';
        $mock->last_error = '';
        $captured_sql = '';
        $captured_values = [];
        $mock->shouldReceive('query')->andReturn(true);
        $mock->shouldReceive('prepare')->andReturnUsing(function ($sql, ...$args) use (&$captured_sql, &$captured_values) {
            $captured_sql = (string) $sql;
            $captured_values = (count($args) === 1 && is_array($args[0])) ? $args[0] : $args;
            return $sql;
        });
        $mock->shouldReceive('get_results')->andReturn([]);
        $wpdb = $mock;

        $db = new Database($logger);
        $db->get_roster_listing_aggregates($filters, $options);
        $wpdb = $previous;

        return ['sql' => $captured_sql, 'values' => $captured_values];
    }

    /**
     * @return array<string,mixed>
     */
    private function listingRow(string $signature, $year, int $order_item_id): array {
        return [
            'event_signature' => $signature,
            'order_item_id' => $order_item_id,
            'order_item_ids_csv' => (string) $order_item_id,
            'order_id' => 42,
            'product_id' => 0,
            'variation_id' => 0,
            'product_name' => 'Synthetic Course',
            'venue' => 'geneva-venue',
            'city' => 'geneva',
            'age_group' => '5-12',
            'camp_terms' => '',
            'course_day' => 'monday',
            'times' => '0900-1200',
            'season' => 'Winter 2027',
            'program_year' => $year,
            'activity_type' => 'Course',
            'start_date' => '2026-11-02',
            'end_date' => '',
            'event_completed' => 0,
            'girls_only' => 1,
        ];
    }

    private function seedBackfillRows(): void {
        $GLOBALS['intersoccer_test_order_item_meta'] = [
            11 => ['Year' => '2027'],
            12 => ['Year' => '2027'],
            14 => ['Year' => '2027'],
        ];
        $GLOBALS['intersoccer_rr_test_program_year_backfill_rows'] = [
            [
                'id' => 1,
                'order_item_id' => 11,
                'variation_id' => 0,
                'product_id' => 4242,
                'season' => 'Evergreen',
                'program_year' => null,
                'start_date' => '2026-11-02',
            ],
            [
                'id' => 2,
                'order_item_id' => 12,
                'variation_id' => 0,
                'product_id' => 4242,
                'season' => 'Evergreen',
                'program_year' => 2027,
                'start_date' => '2026-11-02',
            ],
            [
                'id' => 3,
                'order_item_id' => 13,
                'variation_id' => 0,
                'product_id' => 4242,
                'season' => 'Evergreen',
                'program_year' => null,
                'start_date' => '2026-11-02',
            ],
            [
                'id' => 4,
                'order_item_id' => 14,
                'variation_id' => 0,
                'product_id' => 4242,
                'season' => 'Evergreen',
                'program_year' => 2026,
                'start_date' => '2026-11-02',
            ],
        ];
        $GLOBALS['intersoccer_rr_test_program_year_backfill_writes'] = [];
    }

    /**
     * @param array<string,mixed> $extra
     * @return array<string,mixed>
     */
    private function postBackfill(string $mode, array $extra = []): array {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = array_merge([
            'intersoccer_rr_repair_tool' => 'program_year_backfill',
            'intersoccer_rr_repair_mode' => $mode,
            '_wpnonce' => 'test-nonce',
            'intersoccer_rr_repair_phrase' => '',
            'intersoccer_rr_repair_global' => '',
            'intersoccer_rr_repair_delete' => '',
        ], $extra);
        return intersoccer_rr_advanced_tools_handle_request();
    }
}
