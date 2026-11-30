<?php

namespace InterSoccer\ReportsRosters\Tests\Reports;

use InterSoccer\ReportsRosters\Core\Database;
use InterSoccer\ReportsRosters\Core\Logger;
use InterSoccer\ReportsRosters\Data\Models\Player;
use InterSoccer\ReportsRosters\Data\Models\Roster;
use InterSoccer\ReportsRosters\Data\Repositories\RosterRepository;
use InterSoccer\ReportsRosters\Services\RosterBuilder;
use InterSoccer\ReportsRosters\Services\RosterExportService;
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
            $GLOBALS['intersoccer_rr_test_program_year_backfill_fail_ids'],
            $GLOBALS['intersoccer_test_apply_filters_callback'],
            $GLOBALS['intersoccer_test_order_item_meta'],
            $GLOBALS['intersoccer_test_wc_order_item_meta'],
            $GLOBALS['intersoccer_test_program_year_attr_definition'],
            $GLOBALS['intersoccer_rosters_program_year_column_override'],
            $GLOBALS['intersoccer_test_current_user_caps'],
            $GLOBALS['intersoccer_test_current_user'],
            $GLOBALS['intersoccer_test_is_admin'],
            $GLOBALS['intersoccer_test_option_store']
        );
        if (function_exists('intersoccer_rosters_program_year_column_exists')) {
            intersoccer_rosters_program_year_column_exists(true);
        }
        if (function_exists('intersoccer_roster_report_reset_order_item_meta_cache')) {
            intersoccer_roster_report_reset_order_item_meta_cache();
        }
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
        $this->assertStringContainsString(
            'The Other Events export and the All Rosters export ignore the Program Year filter.',
            $rosters
        );
    }

    /**
     * Regression: a Program Year selection by itself must show Clear Filters.
     * All Years (empty or "all") must not. Other Events does not use this filter.
     */
    public function test_program_year_alone_counts_as_an_active_list_filter(): void {
        $this->loadRosterListPages();

        $this->assertFalse(intersoccer_rosters_program_year_filter_is_active(''));
        $this->assertFalse(intersoccer_rosters_program_year_filter_is_active('all'));
        $this->assertFalse(intersoccer_rosters_program_year_filter_is_active('ALL'));
        $this->assertTrue(intersoccer_rosters_program_year_filter_is_active('2027'));
        $unknown = intersoccer_roster_program_year_unknown_value();
        $this->assertTrue(intersoccer_rosters_program_year_filter_is_active($unknown));
        $this->assertSame('', intersoccer_rosters_program_year_active_filter_label(''));
        $this->assertSame('', intersoccer_rosters_program_year_active_filter_label('all'));
        $this->assertSame('Program Year: 2027', intersoccer_rosters_program_year_active_filter_label('2027'));
        $this->assertSame('Program Year: No Year', intersoccer_rosters_program_year_active_filter_label($unknown));

        foreach ([
            'intersoccer_render_camps_page',
            'intersoccer_render_courses_page',
            'intersoccer_render_girls_only_page',
            'intersoccer_render_tournaments_page',
        ] as $function) {
            $this->assertPageTreatsProgramYearAsClearableFilter($function);
        }

        $other = $this->rosterPageFunctionBody('intersoccer_render_other_events_page');
        $this->assertStringNotContainsString('intersoccer_rosters_program_year_filter_is_active', $other);
        $this->assertStringNotContainsString('$selected_program_year', $other);
        $this->assertMatchesRegularExpression(
            '/\$has_active_filters\s*=\s*\$selected_season\s*\|\|\s*\$selected_product_name\s*;/',
            $other
        );
    }

    /**
     * Regression: Clear Filters deletes a saved program_year and does not copy it back onto the next request.
     */
    public function test_clear_filters_removes_persisted_program_year_and_does_not_restore_it(): void {
        $this->loadRosterListPages();
        $this->ensureListFilterPersistenceStubs();

        $previous_get = $_GET;
        $previous_request = $_REQUEST;
        $previous_admin = $GLOBALS['intersoccer_test_is_admin'] ?? null;
        $previous_meta = $GLOBALS['intersoccer_test_user_meta'] ?? null;
        $previous_headers = $GLOBALS['intersoccer_test_headers_sent'] ?? null;

        $uid = get_current_user_id();
        $meta_key = intersoccer_rosters_filter_meta_key('camps');
        $keys = ['season', 'venue', 'camp_terms', 'age_group', 'city', 'status', 'girls_only_mode', 'program_year'];

        try {
            $GLOBALS['intersoccer_test_is_admin'] = true;
            $GLOBALS['intersoccer_test_headers_sent'] = true;
            $GLOBALS['intersoccer_test_user_meta'][(int) $uid][$meta_key] = ['program_year' => '2027'];

            $_GET = ['page' => 'intersoccer-camps'];
            $_REQUEST = $_GET;
            intersoccer_rosters_bootstrap_saved_list_filters('camps', $keys, true);
            $this->assertSame('2027', $_GET['program_year'] ?? null);

            $_GET = ['page' => 'intersoccer-camps', 'clear_isrr_filters' => '1'];
            $_REQUEST = $_GET;
            intersoccer_rosters_bootstrap_saved_list_filters('camps', $keys, true);
            $stored = $GLOBALS['intersoccer_test_user_meta'][(int) $uid] ?? [];
            $this->assertArrayNotHasKey($meta_key, $stored);

            $_GET = ['page' => 'intersoccer-camps'];
            $_REQUEST = $_GET;
            intersoccer_rosters_bootstrap_saved_list_filters('camps', $keys, true);
            $this->assertArrayNotHasKey('program_year', $_GET);
        } finally {
            $_GET = $previous_get;
            $_REQUEST = $previous_request;
            if ($previous_admin === null) {
                unset($GLOBALS['intersoccer_test_is_admin']);
            } else {
                $GLOBALS['intersoccer_test_is_admin'] = $previous_admin;
            }
            if ($previous_meta === null) {
                unset($GLOBALS['intersoccer_test_user_meta']);
            } else {
                $GLOBALS['intersoccer_test_user_meta'] = $previous_meta;
            }
            if ($previous_headers === null) {
                unset($GLOBALS['intersoccer_test_headers_sent']);
            } else {
                $GLOBALS['intersoccer_test_headers_sent'] = $previous_headers;
            }
        }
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
            $this->fail('Repair capability stub is unavailable.');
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

    public function test_item_meta_beats_variation_product_and_season_including_localized_keys(): void {
        $this->useProgramYearRegistryLabel('Programme Catalogue Year');
        \InterSoccerRRTestMeta::$data[8801]['attribute_pa_program-year'] = '2027';
        \InterSoccerRRTestMeta::$data[8802]['attribute_pa_program-year'] = '2027';
        $keys = ['Year', 'Program Year', 'Année', 'Jahr', 'Programme Catalogue Year'];
        foreach ($keys as $index => $key) {
            $item_id = 5000 + $index;
            $GLOBALS['intersoccer_test_wc_order_item_meta'] = [
                $item_id => [$key => '2026'],
            ];
            $year = intersoccer_roster_program_year_for_storage(
                [
                    'order_item_id' => $item_id,
                    'season' => 'Winter 2027',
                    'start_date' => '2026-11-02',
                ],
                8801,
                8802,
                'Winter 2027'
            );
            $this->assertSame(2026, $year, $key);
        }
    }

    public function test_backfill_primer_reads_localized_keys_ahead_of_a_later_term(): void {
        $this->useProgramYearRegistryLabel('Programme Catalogue Year');
        if (function_exists('intersoccer_roster_report_reset_order_item_meta_cache')) {
            intersoccer_roster_report_reset_order_item_meta_cache();
        }
        \InterSoccerRRTestMeta::$data[8801]['attribute_pa_program-year'] = '2027';
        $GLOBALS['intersoccer_test_order_item_meta'] = [
            77 => [
                'Jahr' => '2026',
                'Programme Catalogue Year' => '2026',
            ],
        ];
        $primed = intersoccer_roster_report_prime_program_year_meta_from_rows([
            [
                'id' => 8,
                'order_item_id' => 77,
                'variation_id' => 8801,
                'product_id' => 8802,
                'season' => 'Winter 2027',
                'program_year' => null,
            ],
        ]);
        $this->assertSame('2026', $primed[0]['Jahr']);
        $this->assertSame('2026', $primed[0]['Programme Catalogue Year']);

        $GLOBALS['intersoccer_rr_test_program_year_backfill_rows'] = [[
            'id' => 8,
            'order_item_id' => 77,
            'variation_id' => 8801,
            'product_id' => 8802,
            'season' => 'Winter 2027',
            'program_year' => null,
            'start_date' => '2026-11-02',
        ]];
        $GLOBALS['intersoccer_rr_test_program_year_backfill_writes'] = [];
        $applied = intersoccer_rr_tool_program_year_backfill(false, ['id_from' => '8', 'id_to' => '8']);
        $this->assertSame(1, $applied['counts']['updated']);
        $this->assertSame(2026, $GLOBALS['intersoccer_rr_test_program_year_backfill_writes'][0]['program_year']);
    }

    public function test_lists_and_inserts_omit_program_year_sql_when_the_column_is_missing(): void {
        global $wpdb;
        $previous = $wpdb;
        $probe = new ProgramYearColumnProbe();
        $probe->columns = ['id', 'order_id', 'order_item_id', 'season'];
        $wpdb = $probe;
        intersoccer_rosters_program_year_column_exists(true);

        $logger = Mockery::mock(Logger::class);
        $logger->shouldIgnoreMissing();
        $db = new Database($logger);
        $listed = $db->get_roster_listing_aggregates([
            'activity_type' => ['Camp'],
            'program_year' => '2027',
        ]);
        $distinct = $db->get_roster_listing_aggregates(
            ['activity_type' => ['Camp']],
            ['distinct_program_year' => true]
        );
        $inserted_id = $db->insert_roster_entry([
            'order_id' => 10,
            'order_item_id' => 20,
            'product_id' => 30,
            'customer_id' => 40,
            'player_index' => 0,
            'program_year' => 2027,
            'first_name' => 'Fixture',
        ]);
        $updated = $db->update_roster_entry([
            'id' => 9,
            'order_id' => 10,
            'order_item_id' => 20,
            'product_id' => 30,
            'customer_id' => 40,
            'program_year' => null,
            'first_name' => 'Fixture',
        ]);
        $persisted = intersoccer_roster_persist_program_year_for_order_item(20, 2026);

        $wpdb = $previous;
        intersoccer_rosters_program_year_column_exists(true);

        $blob = implode("\n", $probe->queries);
        $this->assertIsArray($listed);
        $this->assertSame([], $distinct);
        $this->assertSame(1, $inserted_id);
        $this->assertTrue($updated);
        $this->assertFalse($persisted);
        $this->assertStringNotContainsString('program_year', strtolower($blob));
        $this->assertIsArray($probe->inserted);
        $this->assertArrayNotHasKey('program_year', $probe->inserted);
        $this->assertSame(10, $probe->inserted['order_id']);
        $this->assertStringContainsString('GROUP BY', $blob);
    }

    public function test_admin_init_adds_program_year_column_without_backfill_or_skipping_2_4_0(): void {
        $root = dirname(__DIR__, 2);
        $utils = (string) file_get_contents($root . '/includes/utils.php');
        $this->assertStringContainsString(
            "add_action('admin_init', 'intersoccer_maybe_migrate_rosters_schema_2_5_0', 1);",
            $utils
        );
        require_once $root . '/includes/db.php';

        $previous_admin = $GLOBALS['intersoccer_test_is_admin'] ?? null;
        $previous_options = $GLOBALS['intersoccer_test_option_store'] ?? null;
        global $wpdb;
        $previous_wpdb = $wpdb;

        $GLOBALS['intersoccer_test_is_admin'] = false;
        $GLOBALS['intersoccer_test_option_store'] = ['intersoccer_db_version' => '2.4.0'];
        $front = new ProgramYearColumnProbe();
        $wpdb = $front;
        intersoccer_rosters_program_year_column_exists(true);
        intersoccer_maybe_migrate_rosters_schema_2_5_0();
        $this->assertSame('2.4.0', $GLOBALS['intersoccer_test_option_store']['intersoccer_db_version']);
        $this->assertSame([], $front->queries);

        if (!function_exists('intersoccer_test_set_user_caps')) {
            $this->fail('Capability stub is unavailable.');
        }
        $GLOBALS['intersoccer_test_is_admin'] = true;
        $GLOBALS['intersoccer_test_option_store'] = ['intersoccer_db_version' => '2.4.0'];
        intersoccer_test_set_user_caps([]);
        $GLOBALS['intersoccer_test_current_user']->ID = 0;
        $anonymous = new ProgramYearColumnProbe();
        $wpdb = $anonymous;
        intersoccer_rosters_program_year_column_exists(true);
        intersoccer_maybe_migrate_rosters_schema_2_5_0();
        $this->assertSame('2.4.0', $GLOBALS['intersoccer_test_option_store']['intersoccer_db_version']);
        $this->assertSame([], $anonymous->queries);

        intersoccer_test_set_user_caps(['read' => true]);
        $denied = new ProgramYearColumnProbe();
        $wpdb = $denied;
        intersoccer_rosters_program_year_column_exists(true);
        intersoccer_maybe_migrate_rosters_schema_2_5_0();
        $this->assertSame('2.4.0', $GLOBALS['intersoccer_test_option_store']['intersoccer_db_version']);
        $this->assertSame([], $denied->queries);

        intersoccer_test_set_user_caps(['manage_options' => true]);
        $GLOBALS['intersoccer_test_is_admin'] = true;
        $GLOBALS['intersoccer_test_option_store'] = ['intersoccer_db_version' => '2.3.0'];
        $older = new ProgramYearColumnProbe();
        $wpdb = $older;
        intersoccer_rosters_program_year_column_exists(true);
        intersoccer_maybe_migrate_rosters_schema_2_5_0();
        $older_sql = implode("\n", $older->queries);
        $this->assertSame('2.3.0', $GLOBALS['intersoccer_test_option_store']['intersoccer_db_version']);
        $this->assertStringContainsString('ADD COLUMN program_year', $older_sql);
        $this->assertStringContainsString('ADD KEY idx_program_year', $older_sql);
        $this->assertStringNotContainsString('UPDATE', $older_sql);
        $this->assertStringNotContainsString('SET program_year', $older_sql);

        $GLOBALS['intersoccer_test_option_store'] = ['intersoccer_db_version' => '2.4.0'];
        $ready = new ProgramYearColumnProbe();
        $wpdb = $ready;
        intersoccer_rosters_program_year_column_exists(true);
        intersoccer_maybe_migrate_rosters_schema_2_5_0();
        $ready_sql = implode("\n", $ready->queries);
        $this->assertSame('2.5.0', $GLOBALS['intersoccer_test_option_store']['intersoccer_db_version']);
        $this->assertStringContainsString('ADD COLUMN program_year', $ready_sql);
        $query_count = count($ready->queries);
        intersoccer_maybe_migrate_rosters_schema_2_5_0();
        $this->assertCount($query_count, $ready->queries);
        $this->assertSame('2.5.0', $GLOBALS['intersoccer_test_option_store']['intersoccer_db_version']);
        $this->assertStringNotContainsString('UPDATE', $ready_sql);
        $this->assertStringNotContainsString('SET program_year', $ready_sql);

        $wpdb = $previous_wpdb;
        intersoccer_rosters_program_year_column_exists(true);
        if ($previous_options === null) {
            unset($GLOBALS['intersoccer_test_option_store']);
        } else {
            $GLOBALS['intersoccer_test_option_store'] = $previous_options;
        }
        if ($previous_admin === null) {
            unset($GLOBALS['intersoccer_test_is_admin']);
        } else {
            $GLOBALS['intersoccer_test_is_admin'] = $previous_admin;
        }
    }

    public function test_apply_does_not_store_null_or_count_a_failed_write(): void {
        $GLOBALS['intersoccer_test_order_item_meta'] = [
            21 => ['Year' => '2027'],
        ];
        $GLOBALS['intersoccer_rr_test_program_year_backfill_rows'] = [
            [
                'id' => 10,
                'order_item_id' => 20,
                'variation_id' => 0,
                'product_id' => 0,
                'season' => 'Evergreen',
                'program_year' => 2026,
                'start_date' => '2026-11-02',
            ],
            [
                'id' => 11,
                'order_item_id' => 21,
                'variation_id' => 0,
                'product_id' => 0,
                'season' => 'Evergreen',
                'program_year' => null,
            ],
        ];
        $GLOBALS['intersoccer_rr_test_program_year_backfill_writes'] = [];
        $GLOBALS['intersoccer_rr_test_program_year_backfill_fail_ids'] = [11];

        $applied = intersoccer_rr_tool_program_year_backfill(false, ['id_from' => '10', 'id_to' => '11']);

        $this->assertSame([], $GLOBALS['intersoccer_rr_test_program_year_backfill_writes']);
        $this->assertSame(0, $applied['counts']['updated']);
        $this->assertSame(1, $applied['counts']['unresolved']);
        $this->assertFalse($applied['wrote']);
    }

    public function test_program_year_backfill_batch_reports_next_start_and_remaining(): void {
        $this->seedBackfillRows();
        $first = intersoccer_rr_tool_program_year_backfill(true, ['limit' => 2]);
        $this->assertSame(2, $first['counts']['scanned']);
        $this->assertSame(2, $first['remaining']);
        $this->assertSame(3, $first['next_start_id']);
        $this->assertStringContainsString('Continue from roster id 3', $first['summary']);

        $second = intersoccer_rr_tool_program_year_backfill(true, [
            'limit' => 2,
            'id_from' => (string) $first['next_start_id'],
        ]);
        $this->assertSame(2, $second['counts']['scanned']);
        $this->assertSame(0, $second['remaining']);
        $this->assertSame(0, $second['next_start_id']);
        $this->assertStringContainsString('No rows remain in this scope.', $second['summary']);
    }

    public function test_null_roster_year_is_not_treated_as_set_when_item_meta_uses_the_same_key(): void {
        if (function_exists('intersoccer_roster_report_reset_order_item_meta_cache')) {
            intersoccer_roster_report_reset_order_item_meta_cache();
        }
        $GLOBALS['intersoccer_test_order_item_meta'] = [
            31 => ['program_year' => '2026'],
        ];
        $GLOBALS['intersoccer_rr_test_program_year_backfill_rows'] = [[
            'id' => 31,
            'order_item_id' => 31,
            'variation_id' => 0,
            'product_id' => 0,
            'season' => 'Evergreen',
            'program_year' => null,
        ]];
        $GLOBALS['intersoccer_rr_test_program_year_backfill_writes'] = [];

        $preview = intersoccer_rr_tool_program_year_backfill(true, ['id_from' => '31', 'id_to' => '31']);
        $this->assertSame([], $GLOBALS['intersoccer_rr_test_program_year_backfill_writes']);
        $this->assertSame(0, $preview['counts']['already_set']);
        $this->assertSame(1, $preview['counts']['updated']);
        $this->assertSame(0, $preview['counts']['unresolved']);

        $applied = intersoccer_rr_tool_program_year_backfill(false, ['id_from' => '31', 'id_to' => '31']);
        $this->assertSame(1, $applied['counts']['updated']);
        $this->assertSame(0, $applied['counts']['already_set']);
        $this->assertCount(1, $GLOBALS['intersoccer_rr_test_program_year_backfill_writes']);
        $this->assertSame(31, $GLOBALS['intersoccer_rr_test_program_year_backfill_writes'][0]['id']);
        $this->assertSame(2026, $GLOBALS['intersoccer_rr_test_program_year_backfill_writes'][0]['program_year']);
    }

    public function test_blank_id_to_is_shop_wide_and_a_finite_range_is_not(): void {
        $this->assertTrue(intersoccer_rr_scope_is_shop_wide('program_year_backfill', [
            'id_from' => '12',
            'id_to' => '',
        ]));
        $this->assertTrue(intersoccer_rr_scope_is_shop_wide('program_year_backfill', [
            'id_from' => '12',
        ]));
        $this->assertTrue(intersoccer_rr_scope_is_shop_wide('program_year_backfill', [
            'id_from' => '12',
            'id_to' => '0',
        ]));
        $this->assertFalse(intersoccer_rr_scope_is_shop_wide('program_year_backfill', [
            'id_from' => '1',
            'id_to' => '40',
        ]));

        if (!function_exists('intersoccer_test_set_user_caps')) {
            $this->fail('Repair capability stub is unavailable.');
        }
        intersoccer_test_set_user_caps([
            'intersoccer_run_repairs' => true,
            'manage_options' => true,
        ]);
        $this->seedBackfillRows();
        $continuation = $this->postBackfill('preview', [
            'id_from' => '3',
            'id_to' => '',
        ]);
        $this->assertNotSame('error', $continuation['type']);
        $this->assertTrue($continuation['result']['shop_wide']);

        $refused = $this->postBackfill('apply', [
            'id_from' => '3',
            'id_to' => '',
            'intersoccer_rr_repair_phrase' => 'APPLY',
        ]);
        $this->assertSame('error', $refused['type']);
        $this->assertStringContainsString('GLOBAL', $refused['message']);
        $this->assertSame([], $GLOBALS['intersoccer_rr_test_program_year_backfill_writes']);

        $finite = $this->postBackfill('preview', [
            'id_from' => '1',
            'id_to' => '2',
        ]);
        $this->assertNotSame('error', $finite['type']);
        $this->assertFalse($finite['result']['shop_wide']);
    }

    public function test_program_year_backfill_batch_size_is_honoured_and_capped_at_2000(): void {
        $definitions = intersoccer_rr_advanced_tools_definitions();
        $names = array_column($definitions['program_year_backfill']['fields'], 'name');
        $this->assertContains('batch_size', $names);

        $this->assertSame(200, intersoccer_rr_tool_program_year_backfill_batch_cap([]));
        $this->assertSame(200, intersoccer_rr_tool_program_year_backfill_batch_cap(['batch_size' => '']));
        $this->assertSame(50, intersoccer_rr_tool_program_year_backfill_batch_cap(['batch_size' => '50']));
        $this->assertSame(2000, intersoccer_rr_tool_program_year_backfill_batch_cap(['batch_size' => '2000']));
        $this->assertSame(2000, intersoccer_rr_tool_program_year_backfill_batch_cap(['batch_size' => '5000']));
        $this->assertSame(2, intersoccer_rr_tool_program_year_backfill_batch_cap([
            'batch_size' => '5000',
            'limit' => 2,
        ]));

        $this->seedBackfillRows();
        $limited = intersoccer_rr_tool_program_year_backfill(true, ['batch_size' => '2']);
        $this->assertSame(2, $limited['counts']['scanned']);
        $this->assertSame(2, $limited['remaining']);
        $this->assertSame(3, $limited['next_start_id']);
        $this->assertSame([], $GLOBALS['intersoccer_rr_test_program_year_backfill_writes']);

        $capped = intersoccer_rr_tool_program_year_backfill(true, ['batch_size' => '5000']);
        $this->assertSame(4, $capped['counts']['scanned']);
        $this->assertSame(0, $capped['remaining']);
        $this->assertSame(0, $capped['next_start_id']);
    }

    private function useProgramYearRegistryLabel(string $label): void {
        if (!function_exists('\\intersoccer_attr_definition')) {
            eval('namespace { function intersoccer_attr_definition($slug) { if ($slug === \'program-year\' && isset($GLOBALS[\'intersoccer_test_program_year_attr_definition\']) && is_array($GLOBALS[\'intersoccer_test_program_year_attr_definition\'])) { return $GLOBALS[\'intersoccer_test_program_year_attr_definition\']; } return null; } }');
        }
        if (!function_exists('\\intersoccer_attr_definition')) {
            $this->fail('Program year registry stub is unavailable.');
        }
        $GLOBALS['intersoccer_test_program_year_attr_definition'] = [
            'order_meta_label' => $label,
        ];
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

    private function loadRosterListPages(): void {
        if (!function_exists('intersoccer_rosters_program_year_filter_is_active')) {
            require_once dirname(__DIR__, 2) . '/includes/rosters.php';
        }
    }

    private function ensureListFilterPersistenceStubs(): void {
        if (!function_exists('is_user_logged_in')) {
            eval('function is_user_logged_in() { return !array_key_exists("intersoccer_test_user_logged_in", $GLOBALS) || (bool) $GLOBALS["intersoccer_test_user_logged_in"]; }');
        }
        if (!function_exists('headers_sent')) {
            eval('function headers_sent(&$file = null, &$line = null) { return !empty($GLOBALS["intersoccer_test_headers_sent"]); }');
        }
        if (!function_exists('delete_user_meta')) {
            eval('function delete_user_meta($user_id, $meta_key, $meta_value = "") { unset($GLOBALS["intersoccer_test_user_meta"][(int) $user_id][$meta_key]); return true; }');
        }
    }

    private function rosterPageFunctionBody(string $function): string {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/includes/rosters.php');
        $needle = 'function ' . $function . '(';
        $start = strpos($src, $needle);
        $this->assertNotFalse($start, $function);
        $next = strpos($src, "\nfunction ", $start + strlen($needle));

        return $next === false ? substr($src, $start) : substr($src, $start, $next - $start);
    }

    private function assertPageTreatsProgramYearAsClearableFilter(string $function): void {
        $body = $this->rosterPageFunctionBody($function);
        $this->assertStringContainsString(
            'intersoccer_rosters_program_year_filter_is_active($selected_program_year)',
            $body,
            $function
        );
        $this->assertStringContainsString(
            'intersoccer_rosters_program_year_active_filter_label($selected_program_year)',
            $body,
            $function
        );
        $this->assertMatchesRegularExpression(
            '/\$has_active_filters\s*=\s*[^;]*\$program_year_filter_active\s*;/',
            $body,
            $function
        );
        $button_at = strpos($body, 'Clear Filters');
        $this->assertNotFalse($button_at, $function);
        $prefix = substr($body, 0, $button_at);
        $if_at = strrpos($prefix, 'if (');
        $this->assertNotFalse($if_at, $function);
        $condition = substr($prefix, $if_at, $button_at - $if_at);
        $this->assertStringContainsString('$program_year_filter_active', $condition, $function);
    }

    /**
     * Regression: one event signature can hold rows from more than one program year.
     * A year-filtered list export must return only that year's rows. No year filter
     * returns every row of the signature. A missing program_year column adds no predicate.
     *
     * @return void
     */
    public function test_signature_export_keeps_program_year_on_each_row(): void {
        $signature = 'sig-mixed-year';
        $fixtures = [
            ['player_name' => 'Fixture Player 2026', 'program_year' => 2026],
            ['player_name' => 'Fixture Player 2027', 'program_year' => 2027],
            ['player_name' => 'Fixture Player No Year', 'program_year' => null],
        ];
        $all_names = ['Fixture Player 2026', 'Fixture Player 2027', 'Fixture Player No Year'];

        $GLOBALS['intersoccer_rosters_program_year_column_override'] = true;

        $year_2026 = $this->exportRowsForSignatureYear($signature, $fixtures, '2026');
        $this->assertSame(['Fixture Player 2026'], array_column($year_2026['rows'], 'player_name'));
        $this->assertStringContainsString('event_signature IN', $year_2026['sql']);
        $this->assertStringContainsString('program_year = %d', $year_2026['sql']);
        $this->assertContains(2026, $year_2026['params']);
        $this->assertNotContains(2027, $year_2026['params']);

        $year_2027 = $this->exportRowsForSignatureYear($signature, $fixtures, '2027');
        $this->assertSame(['Fixture Player 2027'], array_column($year_2027['rows'], 'player_name'));
        $this->assertContains(2027, $year_2027['params']);
        $this->assertNotContains(2026, $year_2027['params']);

        $unfiltered = $this->exportRowsForSignatureYear($signature, $fixtures, null);
        $this->assertSame($all_names, array_column($unfiltered['rows'], 'player_name'));
        $this->assertStringNotContainsString('program_year', $unfiltered['sql']);

        foreach (['', 'all', 'ALL'] as $open) {
            $open_year = $this->exportRowsForSignatureYear($signature, $fixtures, $open);
            $this->assertSame($all_names, array_column($open_year['rows'], 'player_name'), $open === '' ? 'empty' : $open);
            $this->assertStringNotContainsString('program_year', $open_year['sql']);
        }

        $unknown = $this->exportRowsForSignatureYear($signature, $fixtures, 'unknown');
        $this->assertSame(['Fixture Player No Year'], array_column($unknown['rows'], 'player_name'));
        $this->assertStringContainsString('program_year IS NULL', $unknown['sql']);
        $this->assertStringNotContainsString('program_year =', $unknown['sql']);

        $by_signature = $this->exportRowsForSignatureYear($signature, $fixtures, '2026', false);
        $this->assertSame(['Fixture Player 2026'], array_column($by_signature['rows'], 'player_name'));
        $this->assertStringContainsString('event_signature = %s', $by_signature['sql']);
        $this->assertStringContainsString('program_year = %d', $by_signature['sql']);
        $this->assertContains(2026, $by_signature['params']);

        $GLOBALS['intersoccer_rosters_program_year_column_override'] = false;
        $missing_column = $this->exportRowsForSignatureYear($signature, $fixtures, '2026');
        $this->assertSame($all_names, array_column($missing_column['rows'], 'player_name'));
        $this->assertStringNotContainsString('program_year', strtolower($missing_column['sql']));
    }

    /**
     * Camps, courses (including Consolidated), girls-only, and tournaments pass Program Year
     * into the shared signature reload. Other Events and All Rosters do not.
     *
     * @return void
     */
    public function test_year_honoring_exports_pass_program_year_and_other_exports_do_not(): void {
        $filter = ['program_year' => '2026', 'season' => 'Winter'];
        foreach (['camps', 'courses', 'girls_only', 'tournaments'] as $type) {
            $year = intersoccer_roster_export_program_year_for_row_query($type, $filter);
            $this->assertSame('2026', $year, $type);
            $row_filters = intersoccer_export_signature_row_filters(['sig-mixed-year'], $year);
            $this->assertSame('2026', $row_filters['program_year'], $type);
            $this->assertTrue($row_filters['use_fields'], $type);
            $this->assertSame(['sig-mixed-year'], $row_filters['event_signatures'], $type);
        }

        $this->assertSame('', intersoccer_roster_export_program_year_for_row_query('camps', []));
        $open = intersoccer_export_signature_row_filters(['sig-mixed-year'], '');
        $this->assertSame('', $open['program_year']);

        foreach (['other', 'all'] as $type) {
            $this->assertNull(intersoccer_roster_export_program_year_for_row_query($type, $filter), $type);
        }
        $ignored = intersoccer_export_signature_row_filters(['sig-mixed-year'], null);
        $this->assertArrayNotHasKey('program_year', $ignored);
        $this->assertSame(['sig-mixed-year'], $ignored['event_signatures']);

        $handler = (string) file_get_contents(dirname(__DIR__, 2) . '/includes/roster-export-all-handler.php');
        $this->assertSame(2, substr_count($handler, 'intersoccer_roster_export_program_year_for_row_query'));
        $this->assertSame(2, substr_count($handler, 'intersoccer_export_signature_row_filters'));
        $this->assertSame(1, preg_match_all(
            '/intersoccer_export_stream_csv_from_signatures\(\s*\$signatures,\s*\$export_type,\s*intersoccer_roster_export_program_year_for_row_query\(\$export_type,\s*\$filter\)\s*\)/',
            $handler
        ));
        $this->assertStringContainsString("intersoccer_export_stream_csv_from_signatures(\$signatures, 'other')", $handler);
        $this->assertStringContainsString("intersoccer_export_stream_csv_from_signatures(\$signatures, 'all')", $handler);
        $this->assertDoesNotMatchRegularExpression(
            "/intersoccer_export_stream_csv_from_signatures\\(\\\$signatures, '(other|all)',/",
            $handler
        );
    }

    /**
     * @param array<int,array<string,mixed>> $fixtures
     * @param mixed                          $program_year Null omits the filter.
     * @param bool                           $use_fields   False uses the variation signature path.
     * @return array{rows:array<int,array<string,mixed>>,sql:string,params:array<int,mixed>}
     */
    private function exportRowsForSignatureYear(string $signature, array $fixtures, $program_year, bool $use_fields = true): array {
        global $wpdb;
        $previous = $wpdb;
        $captured_sql = '';
        $captured_params = [];

        $wpdb = Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->last_error = '';
        $wpdb->shouldReceive('esc_like')->andReturnUsing(static function ($value) {
            return (string) $value;
        });
        $wpdb->shouldReceive('prepare')->andReturnUsing(function ($sql, ...$args) use (&$captured_sql, &$captured_params) {
            $captured_sql = (string) $sql;
            $flat = [];
            foreach ($args as $arg) {
                if (is_array($arg)) {
                    foreach ($arg as $item) {
                        $flat[] = $item;
                    }
                    continue;
                }
                $flat[] = $arg;
            }
            $captured_params = $flat;
            $index = 0;

            return (string) preg_replace_callback('/%[dfs]/', static function ($match) use (&$flat, &$index) {
                $value = $flat[$index] ?? '';
                $index++;
                if ($match[0] === '%d') {
                    return (string) (int) $value;
                }
                if ($match[0] === '%f') {
                    return (string) (float) $value;
                }

                return "'" . str_replace("'", "''", (string) $value) . "'";
            }, (string) $sql);
        });
        $wpdb->shouldReceive('get_results')->andReturnUsing(function ($sql) use ($fixtures) {
            $sql = (string) $sql;
            $matched = $fixtures;
            if (preg_match('/program_year\s+IS\s+NULL/', $sql)) {
                $matched = array_values(array_filter($matched, static function ($row) {
                    return !array_key_exists('program_year', $row) || $row['program_year'] === null || $row['program_year'] === '';
                }));
            } elseif (preg_match('/program_year\s*=\s*(\d+)/', $sql, $found)) {
                $year = (int) $found[1];
                $matched = array_values(array_filter($matched, static function ($row) use ($year) {
                    return array_key_exists('program_year', $row) && $row['program_year'] !== null && (int) $row['program_year'] === $year;
                }));
            }

            return array_map(static function ($row) {
                return ['player_name' => (string) ($row['player_name'] ?? '')];
            }, $matched);
        });

        try {
            $database = Mockery::mock(Database::class);
            $database->shouldReceive('get_wpdb')->andReturn($wpdb);
            $service = new RosterExportService(new Logger(), $database);
            if ($use_fields) {
                $filters = intersoccer_export_signature_row_filters([$signature], $program_year);
            } else {
                $filters = [
                    'use_fields' => false,
                    'event_signature' => $signature,
                ];
                if ($program_year !== null) {
                    $filters['program_year'] = $program_year;
                }
            }

            return [
                'rows' => $service->getExportRows($filters),
                'sql' => $captured_sql,
                'params' => $captured_params,
            ];
        } finally {
            $wpdb = $previous;
        }
    }
}

/**
 * Records SQL and reports a roster table without program_year until an ALTER adds it.
 */
class ProgramYearColumnProbe extends \InterSoccerTestWpdb {
    /** @var string[] */
    public $columns = [];

    /** @var int */
    public $indexCount = 0;

    /** @var string[] */
    public $queries = [];

    /** @var array<string,mixed>|null */
    public $inserted = null;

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
     * @return string
     */
    public function get_var($query = null, $x = 0, $y = 0) {
        $this->queries[] = (string) $query;
        return (string) $this->indexCount;
    }

    /**
     * @param string $query
     * @return bool
     */
    public function query($query) {
        $sql = (string) $query;
        $this->queries[] = $sql;
        if (strpos($sql, 'ADD COLUMN program_year') !== false && !in_array('program_year', $this->columns, true)) {
            $this->columns[] = 'program_year';
        }
        if (strpos($sql, 'ADD KEY idx_program_year') !== false) {
            $this->indexCount = 1;
        }
        return true;
    }

    /**
     * @param string $query
     * @param mixed  ...$args
     * @return string|null
     */
    public function prepare($query, ...$args) {
        $prepared = parent::prepare($query, ...$args);
        $this->queries[] = (string) $prepared;
        return $prepared;
    }

    /**
     * @param string               $table
     * @param array<string,mixed>  $data
     * @param mixed                $format
     * @return int
     */
    public function insert($table, $data, $format = null) {
        $this->inserted = is_array($data) ? $data : [];
        $this->queries[] = 'INSERT ' . implode(',', array_keys($this->inserted));
        return 1;
    }

    /**
     * @param string               $table
     * @param array<string,mixed>  $data
     * @param array<string,mixed>  $where
     * @param mixed                $format
     * @param mixed                $where_format
     * @return int
     */
    public function update($table, $data, $where, $format = null, $where_format = null) {
        $keys = is_array($data) ? array_keys($data) : [];
        $this->queries[] = 'UPDATE ' . implode(',', $keys);
        return 1;
    }

    /**
     * @param string|null $query
     * @param string      $output
     * @return array<int,mixed>
     */
    public function get_results($query = null, $output = OBJECT) {
        $this->queries[] = (string) $query;
        return [];
    }
}
