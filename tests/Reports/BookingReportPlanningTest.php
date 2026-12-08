<?php
/**
 * Booking Report planning fields: camp length and type, venue folding and
 * grouping, child keys and unique counts, net after refunds, options, and
 * an unchanged default export.
 */

use PHPUnit\Framework\TestCase;
use PhpOffice\PhpSpreadsheet\IOFactory;

class BookingReportPlanningTest extends TestCase {
    public static function setUpBeforeClass(): void {
        require_once dirname(__DIR__, 2) . '/includes/booking-report-planning.php';
        require_once dirname(__DIR__, 2) . '/includes/reports.php';
    }

    private static function hasher() {
        return static function ($alias) {
            return 'K(' . $alias . ')';
        };
    }

    private static function resolver() {
        $map = [
            'geneve-varembe' => 'Varembé',
            'Genève Varembé' => 'Varembé',
            'Genf Varembé' => 'Varembé',
        ];
        return static function ($raw) use ($map) {
            return $map[$raw] ?? $raw;
        };
    }

    /** Rows shaped like FinancialReportService::getFinancialBookingReport() output. */
    private static function serviceRow(array $overrides) {
        return array_merge([
            'line_quantity' => 1,
            'ref' => '1001-501',
            'booked' => '2026-11-02',
            'base_price' => '500.00',
            'discount_amount' => '0.00',
            'discounts_applied' => 'None',
            'discount_type' => 'none',
            'discount_breakdown' => [],
            'reimbursement' => '0.00',
            'stripe_fee' => '14.80',
            'final_price' => '500.00',
            'discount_codes' => '',
            'class_name' => 'Summer Camp',
            'venue' => 'Varembé',
            'booker_email' => 'parent@example.test',
            'booker_phone' => '000',
            'attendee_name' => 'Kid One',
            'attendee_age' => '7',
            'attendee_gender' => 'male',
            'parent_phone' => '000',
            'selected_days' => 'N/A',
            'age_group' => '5-13y (Full Day)',
            'activity_type' => 'Camp',
            'product_type' => 'Camp',
            'order_id' => 1001,
            'product_id' => 10,
            'variation_id' => 11,
            'order_item_name' => 'Summer Camp',
            'net_ex_vat' => 500.0,
            'base_price_raw' => 500.0,
            'discount_raw' => 0.0,
            'final_price_raw' => 500.0,
            'reimbursement_raw' => 0.0,
            'line_tax_amount' => 0.0,
            'used_created_date' => false,
        ], $overrides);
    }

    private static function fixtureReport() {
        $rows = [
            self::serviceRow([]),
            self::serviceRow([
                'ref' => '1002-502', 'order_id' => 1002, 'booked' => '2026-11-01', 'class_name' => 'Autumn Course',
                'product_type' => 'Course', 'activity_type' => 'Course', 'venue' => 'Genf Varembé',
                'base_price_raw' => 300.0, 'final_price_raw' => 300.0, 'net_ex_vat' => 200.0,
                'reimbursement_raw' => 100.0, 'reimbursement' => '100.00', 'base_price' => '300.00', 'final_price' => '300.00',
            ]),
            self::serviceRow([
                'ref' => '1003-503', 'order_id' => 1003, 'booked' => '2026-10-30', 'age_group' => '3-5y (Half-Day)',
                'attendee_name' => 'Kid Two',
            ]),
        ];
        $totals = [
            'bookings' => 3, 'places' => 3, 'zero_total_buyclub_bookings' => 0,
            'base_price' => 1300.0, 'discount_amount' => 0.0, 'final_price' => 1300.0, 'reimbursement' => 100.0,
        ];
        $revenue = [
            'Course' => ['gross' => 300.0, 'final' => 300.0, 'net' => 200.0, 'count' => 1, 'net_percent' => 16.7],
            'Camp' => ['gross' => 1000.0, 'final' => 1000.0, 'net' => 1000.0, 'count' => 2, 'net_percent' => 83.3],
            'Birthday' => ['gross' => 0.0, 'final' => 0.0, 'net' => 0.0, 'count' => 0, 'net_percent' => 0.0],
            'Tournament' => ['gross' => 0.0, 'final' => 0.0, 'net' => 0.0, 'count' => 0, 'net_percent' => 0.0],
            'Other/Unmapped' => ['gross' => 0.0, 'final' => 0.0, 'net' => 0.0, 'count' => 0, 'net_percent' => 0.0],
        ];
        return ['data' => $rows, 'totals' => $totals, 'revenue_by_type' => $revenue];
    }

    private static function fixtureContext() {
        return [
            'roster' => [
                501 => [
                    'order_item_id' => 501, 'venue' => 'Varembé', 'camp_terms' => 'Week 3: July 6-10 (5 days)',
                    'season' => 'Summer 2026', 'start_date' => '2026-07-06', 'end_date' => '2026-07-10',
                    'age_group' => '5-13y (Full Day)', 'activity_type' => 'Camp', 'times' => '09:00-17:00',
                    'customer_id' => 7, 'player_index' => 0, 'player_first_name' => 'Kid', 'player_last_name' => 'One',
                ],
                502 => [
                    'order_item_id' => 502, 'venue' => 'Genève Varembé', 'course_day' => 'lundi', 'times' => '',
                    'course_times' => '16:30-17:30', 'start_date' => '2026-09-07', 'end_date' => '2026-12-14',
                    'activity_type' => 'Course', 'customer_id' => 7, 'player_index' => 0,
                    'player_first_name' => 'Kid', 'player_last_name' => 'One',
                ],
            ],
            'item_meta' => [
                501 => ['assigned_player_id' => 'uuid-a'],
                503 => ['pa_camp-terms' => 'Week 2: June 29-July 2 (4 days)', 'Season' => 'Summer 2026', 'assigned_player' => '1'],
            ],
            'order_status' => [1001 => 'wc-completed', 1002 => 'wc-refunded', 1003 => 'wc-processing'],
            'order_customer' => [1001 => 7, 1002 => 7, 1003 => 7],
            'item_refund_dates' => [502 => '2026-11-20'],
            'order_refund_dates' => [1002 => '2026-11-21'],
            'venue_groups' => intersoccer_brp_get_venue_groups(['Varembé' => 'Geneva centre']),
            'venue_resolver' => self::resolver(),
            'hasher' => self::hasher(),
        ];
    }

    public function test_camp_type_uses_the_final_reports_rule() {
        $this->assertSame('Mini - Half Day', intersoccer_brp_camp_type_label('3-5y (Half-Day)'));
        $this->assertSame('Mini - Half Day', intersoccer_brp_camp_type_label('4-6y half-day'));
        $this->assertSame('Full Day', intersoccer_brp_camp_type_label('5-13y (Full Day)'));
        $this->assertSame('Full Day', intersoccer_brp_camp_type_label(''));
    }

    public function test_camp_length_from_terms_then_roster_dates() {
        $from_terms = intersoccer_brp_camp_details('Week 1: March 22-25 (4 days)', 'Easter 2026');
        $this->assertSame(4, $from_terms['length']);
        $this->assertSame(1, $from_terms['week']);
        $this->assertSame('2026-03-22', $from_terms['start']);

        // No day count in the term: count weekdays between roster dates.
        $five = intersoccer_brp_camp_details('', '', '2026-07-06', '2026-07-10');
        $this->assertSame(5, $five['length']);
        $four = intersoccer_brp_camp_details('N/A', '', '2026-07-06', '2026-07-09');
        $this->assertSame(4, $four['length']);
        $this->assertNull(intersoccer_brp_camp_details('', '', '', '')['length']);

        // Roster dates win for the start date when present.
        $both = intersoccer_brp_camp_details('Week 1: March 22-25 (4 days)', 'Easter 2026', '2026-03-23', '2026-03-26');
        $this->assertSame('2026-03-23', $both['start']);
        $this->assertSame(4, $both['length']);

        $this->assertSame(5, intersoccer_brp_weekday_count('2026-07-06', '2026-07-12'));
        $this->assertNull(intersoccer_brp_weekday_count('2026-07-10', '2026-07-06'));
        $this->assertSame('Week 3 (2026-07-06)', intersoccer_brp_camp_week_label(3, '2026-07-06'));
        $this->assertSame('Starts 2026-07-06', intersoccer_brp_camp_week_label(null, '2026-07-06'));
    }

    public function test_venue_spellings_fold_and_group() {
        $resolver = self::resolver();
        $this->assertSame('Varembé', intersoccer_brp_fold_venue('Genève Varembé', $resolver));
        $this->assertSame('Varembé', intersoccer_brp_fold_venue('Genf Varembé', $resolver));
        $this->assertSame('', intersoccer_brp_fold_venue('N/A', $resolver));

        $map = intersoccer_brp_get_venue_groups(['Versoix' => 'Versoix area', 'Belle-Idée' => 'Versoix area', 'Empty' => '']);
        $this->assertCount(2, $map);
        $this->assertSame('Versoix area', intersoccer_brp_venue_group_for('Belle-Idée', $map));
        $this->assertSame('Versoix area', intersoccer_brp_venue_group_for('belle idee', $map));
        $this->assertSame('Versoix area', intersoccer_brp_venue_group_for('VERSOIX', $map));
        $this->assertSame('Sismondi', intersoccer_brp_venue_group_for('Sismondi', $map));

        $clean = intersoccer_brp_sanitize_venue_groups(
            ['Versoix', ' Belle-Idée ', 'Sismondi', ''],
            ['Versoix area', 'Versoix area', '', 'Orphan']
        );
        $this->assertSame(['Belle-Idée' => 'Versoix area', 'Versoix' => 'Versoix area'], $clean);
    }

    public function test_child_keys_join_lines_that_share_any_lookup_key() {
        $keys = intersoccer_brp_assign_child_keys([
            'a' => ['uuid:x', 'idx:7:0'],
            'b' => ['idx:7:0', 'name:7:kid|one'],
            'c' => ['name:7:kid|one'],
            'd' => ['idx:8:0'],
            'e' => [],
        ], self::hasher());
        $this->assertSame('K(uuid:x)', $keys['a']);
        $this->assertSame($keys['a'], $keys['b']);
        $this->assertSame($keys['a'], $keys['c']);
        $this->assertSame('K(idx:8:0)', $keys['d']);
        $this->assertSame('', $keys['e']);

        $rows = [
            ['child_key' => $keys['a']], ['child_key' => $keys['b']], ['child_key' => $keys['d']],
            ['child_key' => ''], ['child_key' => ''],
        ];
        $this->assertSame(4, intersoccer_brp_unique_children($rows));
    }

    public function test_default_child_key_hides_ids_and_names() {
        $keys = intersoccer_brp_assign_child_keys([['name:7:kid|one']]);
        $this->assertMatchesRegularExpression('/^C-[0-9a-f]{12}$/', $keys[0]);
        $this->assertStringNotContainsString('kid', $keys[0]);
        $this->assertSame($keys, intersoccer_brp_assign_child_keys([['name:7:kid|one']]));
    }

    public function test_net_uses_line_refunds_and_ignores_cancelled_lines() {
        $this->assertSame(200.0, intersoccer_brp_row_net(['final_price_raw' => 300.0, 'reimbursement_raw' => 100.0]));
        $this->assertSame(70.0, intersoccer_brp_row_net(['final_price_raw' => 100.0, 'reimbursement_raw' => 30.0]));
        $this->assertSame(0.0, intersoccer_brp_row_net(['final_price_raw' => 100.0, 'reimbursement_raw' => 100.0, 'net_ex_vat' => 55.0]));
        $this->assertSame(0.0, intersoccer_brp_row_net(['final_price_raw' => 100.0, 'reimbursement_raw' => 100.0, '_brp_cancelled' => true]));
    }

    public function test_net_has_no_zero_floor_when_the_refund_is_larger_than_the_line() {
        // Same rule as Revenue by Type and the refund fix: final minus reimbursement, even below zero.
        $this->assertSame(-30.0, intersoccer_brp_row_net(['final_price_raw' => 100.0, 'reimbursement_raw' => 130.0, 'net_ex_vat' => 0.0]));

        $over = self::serviceRow([
            'ref' => '1006-506', 'order_id' => 1006, 'product_type' => 'Course', 'activity_type' => 'Course',
            'base_price_raw' => 100.0, 'final_price_raw' => 100.0, 'reimbursement_raw' => 130.0, 'net_ex_vat' => 0.0,
            'final_price' => '100.00', 'reimbursement' => '130.00',
        ]);
        $ok = self::serviceRow(['ref' => '1007-507', 'order_id' => 1007, 'product_type' => 'Course', 'activity_type' => 'Course', 'base_price_raw' => 100.0, 'final_price_raw' => 100.0, 'final_price' => '100.00']);

        $recomputed = intersoccer_brp_recompute_totals([$over, $ok], ['Course' => []]);
        $this->assertSame(200.0, $recomputed['totals']['final_price']);
        $this->assertSame(130.0, $recomputed['totals']['reimbursement']);
        $this->assertSame(70.0, $recomputed['revenue_by_type']['Course']['net'], 'Revenue by Type net is the sum of final minus reimbursement');

        $summary = intersoccer_brp_build_summary(intersoccer_brp_enrich_rows([$over, $ok], [
            'roster' => [], 'item_meta' => [], 'order_status' => [], 'order_customer' => [],
            'item_refund_dates' => [], 'order_refund_dates' => [], 'venue_groups' => [],
            'venue_resolver' => self::resolver(), 'hasher' => self::hasher(),
        ]));
        $this->assertSame(70.0, $summary['total'][3], 'Summary net is the sum of the same rows, matching the totals');
        $this->assertSame(70.0, $summary['by_group'][0][4]);

        // The event filter path recomputes totals from the same rows.
        $with_dates = [$over, $ok];
        foreach ($with_dates as $i => $row) {
            $with_dates[$i]['start_date'] = '2026-09-07';
        }
        $filtered = intersoccer_brp_apply(
            ['data' => $with_dates, 'totals' => $recomputed['totals'], 'revenue_by_type' => $recomputed['revenue_by_type']],
            ['event_from' => '2026-09-01'],
            '', '', '2026',
            ['roster' => [506 => ['start_date' => '2026-09-07'], 507 => ['start_date' => '2026-09-08']], 'item_meta' => [], 'order_status' => [], 'order_customer' => [], 'item_refund_dates' => [], 'order_refund_dates' => [], 'venue_groups' => [], 'venue_resolver' => self::resolver(), 'hasher' => self::hasher()]
        );
        $this->assertSame(70.0, $filtered['revenue_by_type']['Course']['net']);
        $this->assertSame(70.0, $filtered['planning_summary']['total'][3]);
    }

    public function test_summary_note_describes_net_with_no_floor() {
        $content = (string) file_get_contents(dirname(__DIR__, 2) . '/includes/booking-report-planning.php');
        $this->assertStringContainsString('with no zero floor', $content);
        $this->assertStringContainsString('A refund larger than the line gives a negative net.', $content);
        $this->assertStringNotContainsString('never below zero', $content);
    }

    public function test_summary_sheet_is_added_only_for_a_planning_column_or_option() {
        $this->assertFalse(intersoccer_brp_wants_planning(['ref', 'booked', 'final_price', 'start_date'], intersoccer_brp_read_options([])));
        $this->assertTrue(intersoccer_brp_wants_planning(['ref', 'course_day'], intersoccer_brp_read_options([])));
        $this->assertTrue(intersoccer_brp_wants_planning(['ref'], intersoccer_brp_read_options(['include_cancelled' => '1'])));
        $this->assertTrue(intersoccer_brp_wants_planning(['ref'], intersoccer_brp_read_options(['event_start_from' => '2027-01-01'])));
        $this->assertTrue(intersoccer_brp_wants_planning(['ref'], intersoccer_brp_read_options(['planning_summary' => '1'])));
        // An invalid date is ignored, so on its own it does not ask for planning.
        $this->assertFalse(intersoccer_brp_wants_planning(['ref'], intersoccer_brp_read_options(['event_start_from' => '2027-02-30'])));

        // The export handler passes this answer as the 'summary' option.
        $report = intersoccer_brp_apply(self::fixtureReport(), [], '', '', '2026', self::fixtureContext());
        $this->assertArrayHasKey('planning_summary', $report);
        $default_columns = ['ref', 'booked', 'final_price', 'start_date'];
        $plain = intersoccer_office365_build_booking_report_xlsx($report, '', '', 2026, $default_columns, [
            'summary' => intersoccer_brp_wants_planning($default_columns, intersoccer_brp_read_options([])),
        ]);
        [$names] = self::sheetCells($plain['content']);
        $this->assertSame(1, count($names), 'Default download has no Summary sheet');

        $planning_columns = ['ref', 'course_day'];
        $with = intersoccer_office365_build_booking_report_xlsx($report, '', '', 2026, $planning_columns, [
            'summary' => intersoccer_brp_wants_planning($planning_columns, intersoccer_brp_read_options([])),
        ]);
        [$names_with] = self::sheetCells($with['content']);
        $this->assertSame('Summary', $names_with[1]);
    }

    public function test_scheduled_export_skips_the_planning_step() {
        $reports = (string) file_get_contents(dirname(__DIR__, 2) . '/includes/reports.php');
        $start = strpos($reports, 'function intersoccer_office365_generate_booking_report_xlsx');
        $end = strpos($reports, 'Build booking report Excel from report data');
        $body = substr($reports, $start, $end - $start);
        $this->assertStringNotContainsString('intersoccer_brp_apply', $body);
        $this->assertStringNotContainsString('summary', $body);
    }

    public function test_venue_groups_view_uses_booking_reports_cap_and_saving_needs_manage_options() {
        $GLOBALS['intersoccer_test_current_user_caps'] = ['manage_options' => false, 'intersoccer_use_booking_reports' => true];
        try {
            $this->assertFalse(intersoccer_brp_user_can_save_venue_groups());
            $GLOBALS['intersoccer_test_current_user_caps'] = ['manage_options' => true];
            $this->assertTrue(intersoccer_brp_user_can_save_venue_groups());
        } finally {
            unset($GLOBALS['intersoccer_test_current_user_caps']);
        }
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/includes/booking-report-planning.php');
        $this->assertStringContainsString("check_admin_referer('intersoccer_brp_venue_groups', 'intersoccer_brp_venue_groups_nonce')", $source);
        $this->assertStringContainsString('wp_safe_redirect(', $source);
        $this->assertStringContainsString("add_action('admin_init', 'intersoccer_brp_handle_venue_groups_save')", $source);
        // The save no longer happens while the page renders (output has started by then).
        $render = substr($source, strpos($source, 'function intersoccer_brp_render_venue_groups_page'));
        $this->assertStringNotContainsString('update_option', $render);
    }

    public function test_event_dates_must_be_real_calendar_days() {
        $opts = intersoccer_brp_read_options(['event_start_from' => '2027-02-30', 'event_start_to' => '2026-13-01']);
        $this->assertSame('', $opts['event_from']);
        $this->assertSame('', $opts['event_to']);
        $this->assertSame('2028-02-29', intersoccer_brp_read_options(['event_start_from' => '2028-02-29'])['event_from']);
        $this->assertSame('', intersoccer_brp_read_options(['event_start_from' => '2027-01-01x'])['event_from']);

        // Options that did not come through read_options are checked the same way.
        $this->assertSame('', intersoccer_brp_event_filter_note([], ['event_from' => '2027-02-30', 'event_to' => 'soon']));
        $note = intersoccer_brp_event_filter_note([], ['event_from' => '2027-02-30', 'event_to' => '2027-06-30']);
        $this->assertStringContainsString('up to 2027-06-30', $note);
        $this->assertStringNotContainsString('2027-02-30', $note);

        $report = self::fixtureReport();
        $out = intersoccer_brp_apply($report, ['event_from' => '2027-02-30', 'event_to' => 'bad'], '', '', '2026', self::fixtureContext());
        $this->assertCount(3, $out['data'], 'An invalid date filters nothing');
        $this->assertArrayNotHasKey('event_filter_dropped_no_date', $out['planning_summary']);
    }

    public function test_cut_text_counts_characters_with_or_without_mbstring() {
        $text = str_repeat('é', 200);
        $cut = intersoccer_brp_cut_text($text, 191);
        $this->assertSame(191, mb_strlen($cut, 'UTF-8'));
        $this->assertSame($cut, intersoccer_brp_cut_text($text, 191, false), 'Fallback gives the same text and no broken character');
        $this->assertSame(1, preg_match('//u', intersoccer_brp_cut_text($text, 191, false)));
        $this->assertSame('abc', intersoccer_brp_cut_text('abcdef', 3, false));
        $this->assertSame('abc', intersoccer_brp_cut_text('abcdef', 3));
        $long = str_repeat('Genève ', 40);
        $clean = intersoccer_brp_sanitize_venue_groups([$long], [$long]);
        $venue = (string) array_key_first($clean);
        $this->assertLessThanOrEqual(191, mb_strlen($venue, 'UTF-8'));
        $this->assertGreaterThan(185, mb_strlen($venue, 'UTF-8'));
        $this->assertSame(1, preg_match('//u', $venue));
    }

    public function test_context_loads_order_customers_in_one_batch_not_per_row() {
        global $wpdb;
        $saved = $wpdb ?? null;
        $fake = new class {
            public $prefix = 'wp_';
            public $posts = 'wp_posts';
            public $postmeta = 'wp_postmeta';
            public $queries = [];
            public function get_col($sql, $x = 0) { $this->queries[] = $sql; return []; }
            public function get_results($sql, $out = OBJECT) { $this->queries[] = $sql; return []; }
            public function get_var($sql) { $this->queries[] = $sql; return null; }
            public function prepare($sql, ...$args) {
                $args = isset($args[0]) && is_array($args[0]) ? $args[0] : $args;
                return vsprintf(str_replace('%d', '%s', $sql), array_map('strval', $args));
            }
            public function esc_like($t) { return $t; }
        };
        $wpdb = $fake;
        try {
            $count_for = static function (int $rows) use ($fake) {
                $fake->queries = [];
                $report_rows = [];
                for ($i = 0; $i < $rows; $i++) {
                    $report_rows[] = self::serviceRow(['ref' => (9500 + $i + $rows * 100) . '-1', 'order_id' => 9500 + $i + $rows * 100, 'order_item_id' => 70000 + $i + $rows * 100]);
                }
                $context = intersoccer_brp_load_context($report_rows);
                $context['hasher'] = self::hasher();
                $after_load = count($fake->queries);
                intersoccer_brp_enrich_rows($report_rows, $context);
                return [$after_load, count($fake->queries)];
            };
            [$load_small, $total_small] = $count_for(3);
            [$load_big, $total_big] = $count_for(30);
            $this->assertSame($load_small, $total_small, 'Enriching 3 lines runs no query of its own');
            $this->assertSame($load_big, $total_big, 'Enriching 30 lines runs no query of its own');
            $this->assertSame($load_small, $load_big, 'The number of queries does not grow with the number of lines');
        } finally {
            $wpdb = $saved;
        }
    }

    public function test_enrich_keeps_every_existing_value_except_event_start_date() {
        $report = self::fixtureReport();
        $rows = intersoccer_brp_enrich_rows($report['data'], self::fixtureContext());

        foreach ($report['data'] as $i => $original) {
            foreach ($original as $key => $value) {
                if ($key === 'start_date') {
                    continue;
                }
                $this->assertSame($value, $rows[$i][$key], "row $i key $key");
            }
        }

        // Camp with roster row.
        $this->assertSame('2026-07-06', $rows[0]['start_date']);
        $this->assertSame('Week 3 (2026-07-06)', $rows[0]['camp_week']);
        $this->assertSame(5, $rows[0]['camp_length']);
        $this->assertSame('Full Day', $rows[0]['camp_type']);
        $this->assertSame('09:00-17:00', $rows[0]['time_slot']);
        $this->assertSame('Geneva centre', $rows[0]['venue_group']);
        $this->assertSame('Completed', $rows[0]['order_status']);
        $this->assertSame('', $rows[0]['refund_date']);
        $this->assertSame('', $rows[0]['course_day']);

        // Course: FR day folded to English, times fall back to course_times, FR venue folded.
        $this->assertSame('Monday', $rows[1]['course_day']);
        $this->assertSame('16:30-17:30', $rows[1]['time_slot']);
        $this->assertSame('2026-09-07', $rows[1]['start_date']);
        $this->assertSame('Geneva centre', $rows[1]['venue_group']);
        $this->assertSame('Refunded', $rows[1]['order_status']);
        $this->assertSame('2026-11-20', $rows[1]['refund_date']);
        $this->assertSame('', $rows[1]['camp_week']);

        // Camp with no roster row: terms from line meta.
        $this->assertSame('2026-06-29', $rows[2]['start_date']);
        $this->assertSame(4, $rows[2]['camp_length']);
        $this->assertSame('Mini - Half Day', $rows[2]['camp_type']);

        // Same child (uuid + idx 7:0) on lines 0 and 1; line 2 is another child (idx 7:1).
        $this->assertSame($rows[0]['child_key'], $rows[1]['child_key']);
        $this->assertNotSame($rows[0]['child_key'], $rows[2]['child_key']);
        $this->assertNotSame('', $rows[2]['child_key']);
    }

    public function test_apply_with_no_options_keeps_rows_and_totals() {
        $report = self::fixtureReport();
        $out = intersoccer_brp_apply($report, [], '', '', '2026', self::fixtureContext());
        $this->assertCount(3, $out['data']);
        $this->assertSame($report['totals'], $out['totals']);
        $this->assertSame($report['revenue_by_type'], $out['revenue_by_type']);
        $this->assertSame(array_column($report['data'], 'ref'), array_column($out['data'], 'ref'));

        $summary = $out['planning_summary'];
        $this->assertSame([2, 3, 0, 1200.0], $summary['total']);
        $this->assertSame([['Geneva centre', 2, 3, 0, 1200.0]], $summary['by_group']);
        $this->assertCount(1, $summary['courses']);
        $this->assertSame(['Varembé', 'Monday', '16:30', 1, 1, 0, 200.0], $summary['courses'][0]);
        $this->assertCount(2, $summary['camps']);
    }

    public function test_event_date_filter_and_cancelled_rows_change_rows_and_totals_only_when_asked() {
        $report = self::fixtureReport();
        $cancelled = [self::serviceRow([
            'ref' => '1004-504', 'order_id' => 1004, 'booked' => '2026-11-01', 'attendee_name' => 'Kid Three',
        ])];
        $out = intersoccer_brp_apply(
            $report,
            ['include_cancelled' => true, '_cancelled_rows' => $cancelled],
            '', '', '2026',
            self::fixtureContext()
        );
        $this->assertSame(['1001-501', '1004-504', '1002-502', '1003-503'], array_column($out['data'], 'ref'));
        $this->assertSame('Cancelled', $out['data'][1]['order_status']);
        // Total Bookings counts the listed cancelled line; money totals do not.
        $expected_totals = $report['totals'];
        $expected_totals['bookings'] += 1;
        $expected_totals['cancelled_listed'] = 1;
        $this->assertSame($expected_totals, $out['totals'], 'Cancelled lines reach only the Total Bookings count');
        $this->assertSame([2, 3, 1, 1200.0], $out['planning_summary']['total']);

        $filtered = intersoccer_brp_apply(
            $report,
            ['event_from' => '2026-07-01', 'event_to' => '2026-07-31'],
            '', '', '2026',
            self::fixtureContext()
        );
        $this->assertSame(['1001-501'], array_column($filtered['data'], 'ref'));
        $this->assertSame(1, $filtered['totals']['bookings']);
        $this->assertSame(500.0, $filtered['totals']['final_price']);
        $this->assertSame(0.0, $filtered['totals']['reimbursement']);
        $this->assertSame(500.0, $filtered['revenue_by_type']['Camp']['net']);
        $this->assertSame(0, $filtered['revenue_by_type']['Course']['count']);
    }

    public function test_recomputed_totals_match_the_service_totals_for_the_same_rows() {
        $report = self::fixtureReport();
        $recomputed = intersoccer_brp_recompute_totals($report['data'], $report['revenue_by_type']);
        foreach (['bookings', 'places', 'base_price', 'discount_amount', 'final_price', 'reimbursement'] as $key) {
            $this->assertEquals($report['totals'][$key], $recomputed['totals'][$key], $key);
        }
        $this->assertSame($report['revenue_by_type'], $recomputed['revenue_by_type']);
    }

    public function test_read_options_are_off_by_default() {
        $this->assertSame(
            ['include_cancelled' => false, 'event_from' => '', 'event_to' => '', 'planning_summary' => false],
            intersoccer_brp_read_options([])
        );
        $on = intersoccer_brp_read_options(['include_cancelled' => '1', 'event_start_from' => '2027-01-01', 'event_start_to' => 'bad', 'planning_summary' => '1']);
        $this->assertTrue($on['include_cancelled']);
        $this->assertSame('2027-01-01', $on['event_from']);
        $this->assertSame('', $on['event_to']);
    }

    private static function sheetCells($content, $index = 0) {
        if (!class_exists('ZipArchive')) {
            self::markTestSkipped('Reading .xlsx back needs the zip extension.');
        }
        $file = tempnam(sys_get_temp_dir(), 'brp');
        file_put_contents($file, $content);
        $book = IOFactory::load($file);
        unlink($file);
        $names = $book->getSheetNames();
        $cells = $book->getSheet($index)->toArray(null, false, false, false);
        return [$names, $cells];
    }

    public function test_default_export_is_unchanged_except_event_start_date() {
        $report = self::fixtureReport();
        $default_columns = [
            'ref', 'booked', 'base_price', 'discount_amount', 'reimbursement', 'stripe_fee', 'final_price', 'discount_codes',
            'class_name', 'start_date', 'venue', 'booker_email', 'attendee_name', 'attendee_age', 'attendee_gender', 'parent_phone',
        ];
        $before = intersoccer_office365_build_booking_report_xlsx($report, '', '', 2026, $default_columns);
        $enriched = intersoccer_brp_apply($report, [], '', '', '2026', self::fixtureContext());
        $after = intersoccer_office365_build_booking_report_xlsx($enriched, '', '', 2026, $default_columns);

        [$names_before, $cells_before] = self::sheetCells($before['content']);
        [$names_after, $cells_after] = self::sheetCells($after['content']);
        $this->assertSame($names_before, $names_after);
        $this->assertCount(1, $names_after);
        $this->assertCount(count($cells_before), $cells_after);

        $start_col = array_search('start_date', $default_columns, true);
        foreach ($cells_before as $r => $row) {
            foreach ($row as $c => $value) {
                if (is_string($value) && strpos($value, 'Enhanced Report Generated:') === 0) {
                    continue; // timestamp
                }
                if ($c === $start_col && $r >= 1 && $r <= 3) {
                    continue;
                }
                $this->assertSame($value, $cells_after[$r][$c], "cell r$r c$c");
            }
        }
        $this->assertSame('Event Start Date', $cells_after[0][$start_col]);
        $this->assertSame(['2026-07-06', '2026-09-07', '2026-06-29'], [
            $cells_after[1][$start_col], $cells_after[2][$start_col], $cells_after[3][$start_col],
        ]);
    }

    public function test_export_with_planning_columns_and_summary_sheet() {
        $report = intersoccer_brp_apply(self::fixtureReport(), [], '', '', '2026', self::fixtureContext());
        $columns = array_merge(['ref', 'booked', 'final_price'], array_keys(intersoccer_brp_planning_columns()));
        $built = intersoccer_office365_build_booking_report_xlsx($report, '', '', 2026, $columns, ['summary' => true]);
        [$names, $cells] = self::sheetCells($built['content']);
        $this->assertSame('Summary', $names[1]);
        $this->assertSame('Course Day', $cells[0][3]);
        $this->assertSame('Child Key', $cells[0][11]);
        $this->assertSame('Monday', $cells[2][3]);

        [, $summary] = self::sheetCells($built['content'], 1);
        $flat = [];
        foreach ($summary as $row) {
            foreach ($row as $value) {
                if ($value !== null && $value !== '') {
                    $flat[] = (string) $value;
                }
            }
        }
        $this->assertContains('Pitch-side payments are not recorded by the plugins and are not included.', $flat);
        $this->assertContains('By venue group', $flat);
        $this->assertContains('Camps by week', $flat);
        $this->assertContains('Geneva centre', $flat);
        $this->assertContains('Refunds are counted against the original booking\'s period, matching the Reimbursement figure; see the Refund date column for refunds made after the selected end date.', $flat);
    }

    public function test_shared_mini_camp_helper_matches_half_day_variants() {
        foreach (['half day', 'Half Day', 'half-day', 'Half-Day', 'HALF-DAY', 'halfday', 'HalfDay', '3-5y', '3-5Y', '3-5y (Half-Day)', '4-6y half day'] as $age_group) {
            $this->assertTrue(intersoccer_reports_is_mini_camp($age_group), $age_group);
        }
        foreach (['5-13y (Full Day)', 'full day', '5-8y', '', 'N/A', null] as $age_group) {
            $this->assertFalse(intersoccer_reports_is_mini_camp($age_group), (string) $age_group);
        }
    }

    public function test_planning_camp_type_uses_the_shared_helper() {
        $this->assertSame('Mini - Half Day', intersoccer_brp_camp_type_label('5-8y Half Day'));
        $this->assertSame('Mini - Half Day', intersoccer_brp_camp_type_label('halfday'));
        $this->assertSame('Full Day', intersoccer_brp_camp_type_label('5-13y (Full Day)'));
    }

    public function test_event_filter_reports_lines_dropped_for_no_event_date() {
        $report = self::fixtureReport();
        $report['data'][] = self::serviceRow(['ref' => '1005-505', 'order_id' => 1005, 'product_type' => 'Birthday', 'class_name' => 'Birthday']);
        $out = intersoccer_brp_apply(
            $report,
            ['event_from' => '2026-01-01', 'event_to' => '2026-12-31'],
            '', '', '2026',
            self::fixtureContext()
        );
        $this->assertArrayHasKey('event_filter_dropped_no_date', $out['planning_summary']);
        $dropped = $out['planning_summary']['event_filter_dropped_no_date'];
        $this->assertGreaterThanOrEqual(1, $dropped);

        $note = intersoccer_brp_event_filter_note($out['planning_summary'], ['event_from' => '2026-01-01', 'event_to' => '2026-12-31']);
        $this->assertStringContainsString('no event date', $note);
        $this->assertStringContainsString((string) $dropped, $note);
        $this->assertStringContainsString($note, intersoccer_brp_render_summary_html($out['planning_summary'], ['event_from' => '2026-01-01', 'event_to' => '2026-12-31']));
        $this->assertSame('', intersoccer_brp_event_filter_note($out['planning_summary'], []));
    }

    /** Enriched rows shaped as the summary sees them. */
    private static function slotRows(array $lines) {
        $rows = [];
        foreach ($lines as $line) {
            $rows[] = array_merge([
                '_brp_activity' => 'course',
                '_brp_venue' => 'Sismondi',
                'venue_group' => 'Sismondi',
                'course_day' => 'Sunday',
                'time_slot' => '09:30-10:30',
                'child_key' => '',
                'final_price_raw' => 100.0,
                'reimbursement_raw' => 0.0,
            ], $line);
        }
        return $rows;
    }

    public function test_start_time_is_normalised() {
        $this->assertSame('09:30', intersoccer_brp_start_time('09:30-10:30'));
        $this->assertSame('09:30', intersoccer_brp_start_time('9h30'));
        $this->assertSame('09:30', intersoccer_brp_start_time('9:30'));
        $this->assertSame('09:00', intersoccer_brp_start_time('9h'));
        $this->assertSame('09:30', intersoccer_brp_start_time('9:30 am - 10:30 am'));
        $this->assertSame('14:30', intersoccer_brp_start_time('2:30pm'));
        $this->assertSame('', intersoccer_brp_start_time('N/A'));
    }

    public function test_girls_course_folds_into_main_course_at_the_same_slot() {
        $summary = intersoccer_brp_build_summary(self::slotRows([
            ['class_name' => 'Football Course', 'child_key' => 'C-main'],
            ['class_name' => 'Girls Only Football Course', 'activity_type' => 'Course, Girls Only', 'child_key' => 'C-girls'],
        ]));
        $this->assertCount(1, $summary['courses']);
        $this->assertSame(['Sismondi', 'Sunday', '09:30', 2, 2, 0, 200.0], $summary['courses'][0]);
    }

    public function test_different_start_times_at_same_venue_and_day_stay_separate() {
        $summary = intersoccer_brp_build_summary(self::slotRows([
            ['time_slot' => '09:30-10:30'],
            ['time_slot' => '10h30'],
        ]));
        $this->assertCount(2, $summary['courses']);
        $this->assertSame('09:30', $summary['courses'][0][2]);
        $this->assertSame('10:30', $summary['courses'][1][2]);
    }

    public function test_same_time_on_different_days_stays_separate_and_sorts_by_weekday() {
        $summary = intersoccer_brp_build_summary(self::slotRows([
            ['course_day' => 'Sunday'],
            ['course_day' => 'dimanche'],
            ['course_day' => 'Wednesday'],
            ['_brp_venue' => 'Belle-Idée', 'course_day' => 'Monday'],
        ]));
        $this->assertSame(
            [['Belle-Idée', 'Monday', '09:30'], ['Sismondi', 'Wednesday', '09:30'], ['Sismondi', 'Sunday', '09:30']],
            array_map(static function ($line) {
                return array_slice($line, 0, 3);
            }, $summary['courses'])
        );
        $this->assertSame(2, $summary['courses'][2][4], 'FR "dimanche" folds into Sunday');
    }

    public function test_empty_or_missing_venue_group_setting_means_no_grouping() {
        $this->assertSame([], intersoccer_brp_get_venue_groups([]));
        $this->assertSame([], intersoccer_brp_get_venue_groups(['Versoix' => '', 'Belle-Idée' => '   ']));

        $rows = [];
        foreach (['Versoix', 'Belle-Idée'] as $i => $venue) {
            $rows[] = [
                'ref' => '200' . $i . '-60' . $i, 'order_id' => 2000 + $i, 'product_type' => 'Camp',
                'venue' => $venue, 'net_ex_vat' => 50.0, 'final_price_raw' => 50.0, 'reimbursement_raw' => 0.0,
            ];
        }
        $context = [
            'venue_groups' => intersoccer_brp_get_venue_groups(['Versoix' => '', 'Belle-Idée' => '']),
            'venue_resolver' => static function ($raw) { return $raw; },
            'hasher' => self::hasher(),
        ];
        $enriched = intersoccer_brp_enrich_rows($rows, $context);
        $this->assertSame('Versoix', $enriched[0]['venue_group']);
        $this->assertSame('Belle-Idée', $enriched[1]['venue_group']);
        $summary = intersoccer_brp_build_summary($enriched);
        $this->assertSame([['Belle-Idée', 1, 1, 0, 50.0], ['Versoix', 1, 1, 0, 50.0]], $summary['by_group']);
    }

    private static function courseLine(string $ref, array $row, array $roster, array $meta = []) {
        return [
            'report' => self::serviceRow(array_merge([
                'ref' => $ref,
                'order_id' => (int) explode('-', $ref)[0],
                'product_type' => 'Course',
                'activity_type' => 'Course',
            ], $row)),
            'item' => (int) explode('-', $ref)[1],
            'roster' => $roster,
            'meta' => $meta,
        ];
    }

    private static function courseContext(array $lines) {
        $context = [
            'roster' => [], 'item_meta' => [], 'order_status' => [], 'order_customer' => [],
            'item_refund_dates' => [], 'order_refund_dates' => [],
            'venue_groups' => [],
            'venue_resolver' => static function ($raw) {
                $map = ['geneve-montbrillant' => 'Montbrillant', 'Genève Montbrillant' => 'Montbrillant'];
                return $map[$raw] ?? $raw;
            },
            'hasher' => self::hasher(),
        ];
        foreach ($lines as $line) {
            $context['roster'][$line['item']] = $line['roster'];
            $context['item_meta'][$line['item']] = $line['meta'];
        }
        return $context;
    }

    public function test_girls_only_flag_without_girls_in_name_folds_into_matching_main_slot() {
        $lines = [
            self::courseLine('3001-701', ['class_name' => 'Montbrillant Course', 'venue' => 'Montbrillant'], [
                'order_item_id' => 701, 'venue' => 'Montbrillant', 'course_day' => 'Saturday', 'times' => '09:30-10:30',
                'activity_type' => 'Course', 'girls_only' => 0,
            ]),
            self::courseLine('3002-702', ['class_name' => 'Montbrillant Stars', 'venue' => 'Genève Montbrillant'], [
                'order_item_id' => 702, 'venue' => 'Genève Montbrillant', 'course_day' => 'samedi', 'times' => '9h30',
                'activity_type' => 'Course', 'girls_only' => 1,
            ]),
        ];
        $rows = array_column($lines, 'report');
        $enriched = intersoccer_brp_enrich_rows($rows, self::courseContext($lines));
        $this->assertFalse($enriched[0]['_brp_girls_only']);
        $this->assertTrue($enriched[1]['_brp_girls_only'], 'roster girls_only flag marks the girls course');

        $summary = intersoccer_brp_build_summary($enriched);
        $this->assertCount(1, $summary['courses']);
        $this->assertSame(['Montbrillant', 'Saturday', '09:30'], array_slice($summary['courses'][0], 0, 3));
        $this->assertSame(2, $summary['courses'][0][4]);
    }

    public function test_girls_only_flag_at_a_different_start_time_stays_separate() {
        $lines = [
            self::courseLine('3001-701', ['class_name' => 'Montbrillant Course'], [
                'order_item_id' => 701, 'venue' => 'Montbrillant', 'course_day' => 'Saturday', 'times' => '09:30-10:30',
                'activity_type' => 'Course', 'girls_only' => 0,
            ]),
            self::courseLine('3002-702', ['class_name' => 'Montbrillant Stars'], [
                'order_item_id' => 702, 'venue' => 'Montbrillant', 'course_day' => 'Saturday', 'times' => '10:30-11:30',
                'activity_type' => 'Course', 'girls_only' => 1,
            ]),
        ];
        $enriched = intersoccer_brp_enrich_rows(array_column($lines, 'report'), self::courseContext($lines));
        $summary = intersoccer_brp_build_summary($enriched);
        $this->assertCount(2, $summary['courses']);
        $this->assertSame(['09:30', '10:30'], [$summary['courses'][0][2], $summary['courses'][1][2]]);
    }

    public function test_girls_detection_prefers_flag_and_falls_back_to_name() {
        $row = ['class_name' => 'Montbrillant Course'];
        $this->assertTrue(intersoccer_brp_row_is_girls_only($row, ['girls_only' => 1], []));
        $this->assertTrue(intersoccer_brp_row_is_girls_only($row, [], ['_intersoccer_canonical_girls_only' => 'yes']));
        $this->assertTrue(intersoccer_brp_row_is_girls_only($row, ['girls_only' => 0], ['pa_girls-only' => 'girls-only']));
        $this->assertTrue(intersoccer_brp_row_is_girls_only(['class_name' => 'Girls Only Course'], [], []));
        $this->assertFalse(intersoccer_brp_row_is_girls_only($row, ['girls_only' => 0], []));
        // An explicit "No" flag wins over a girls wording in the name.
        $this->assertFalse(intersoccer_brp_row_is_girls_only(['class_name' => 'Girls Only Course'], [], ['pa_girls-only' => 'no']));
    }

    public function test_every_start_time_format_normalises_and_folds() {
        $formats = [
            '16h00-17h00', '1600-1700', '16:00-17:00', '16.00-17.00', '4:00 PM - 5:00 PM',
            '16h-17h', '16h00 - 17h00', '16:00 – 17:00', '1600', '4pm', '16H00-17H00',
        ];
        foreach ($formats as $format) {
            $this->assertSame('16:00', intersoccer_brp_start_time($format), $format);
        }
        $this->assertSame('09:30', intersoccer_brp_start_time('0930-1030'));
        $this->assertSame('12:15', intersoccer_brp_start_time('12:15 PM'));

        $rows = [];
        foreach ($formats as $i => $format) {
            $rows[] = [
                '_brp_activity' => 'course', '_brp_venue' => 'Montbrillant', 'course_day' => 'Wednesday',
                'time_slot' => $format, 'child_key' => 'C-' . $i, 'net_ex_vat' => 10.0,
            ];
        }
        $summary = intersoccer_brp_build_summary($rows);
        $this->assertCount(1, $summary['courses']);
        $this->assertSame(['Montbrillant', 'Wednesday', '16:00'], array_slice($summary['courses'][0], 0, 3));
        $this->assertSame(count($formats), $summary['courses'][0][4]);
    }

    public function test_total_bookings_counts_listed_cancelled_lines_with_a_note() {
        $report = self::fixtureReport();
        $cancelled = [
            self::serviceRow(['ref' => '1004-504', 'order_id' => 1004, 'booked' => '2026-11-01']),
            self::serviceRow(['ref' => '1005-505', 'order_id' => 1005, 'booked' => '2026-10-29']),
        ];
        $out = intersoccer_brp_apply($report, ['include_cancelled' => true, '_cancelled_rows' => $cancelled], '', '', '2026', self::fixtureContext());
        $this->assertCount(5, $out['data']);
        $this->assertSame(5, $out['totals']['bookings'], 'Total Bookings matches the lines listed');
        $this->assertSame(2, $out['totals']['cancelled_listed']);
        $this->assertSame(' (incl. 2 cancelled)', intersoccer_brp_cancelled_included_note($out['totals']));

        $plain = intersoccer_brp_apply($report, [], '', '', '2026', self::fixtureContext());
        $this->assertSame($report['totals'], $plain['totals']);
        $this->assertSame('', intersoccer_brp_cancelled_included_note($plain['totals']));
    }

    public function test_footer_money_totals_unchanged_when_cancelled_lines_included() {
        $report = self::fixtureReport();
        $cancelled = [
            self::serviceRow([
                'ref' => '1004-504', 'order_id' => 1004, 'booked' => '2026-11-01',
                'discount_amount' => '72.00', 'discount_type' => 'coupon', 'discount_codes' => 'COUPON',
                'base_price_raw' => 200.0, 'discount_raw' => 72.0, 'final_price_raw' => 128.0,
            ]),
        ];
        $plain = intersoccer_brp_apply($report, [], '', '', '2026', self::fixtureContext());
        $with = intersoccer_brp_apply($report, ['include_cancelled' => true, '_cancelled_rows' => $cancelled], '', '', '2026', self::fixtureContext());

        foreach (['base_price', 'discount_amount', 'final_price', 'reimbursement'] as $key) {
            $this->assertEquals($plain['totals'][$key], $with['totals'][$key], $key);
        }
        $this->assertSame($plain['revenue_by_type'], $with['revenue_by_type']);

        $plain_types = intersoccer_calculate_discount_type_breakdown(intersoccer_brp_rows_for_money_totals($plain['data']));
        $with_types = intersoccer_calculate_discount_type_breakdown(intersoccer_brp_rows_for_money_totals($with['data']));
        $this->assertSame($plain_types, $with_types);
        $raw_with_types = intersoccer_calculate_discount_type_breakdown($with['data']);
        $this->assertEquals($plain_types['coupon'] + 72.0, $raw_with_types['coupon'], 'without the filter the cancelled coupon would count');

        $this->assertSame($plain['planning_summary']['total'][3], $with['planning_summary']['total'][3], 'summary net');
    }

    public function test_cancelled_marker_goes_in_reference_unless_order_status_is_shown() {
        $cancelled = ['ref' => '1004-504', '_brp_cancelled' => true];
        $this->assertTrue(intersoccer_brp_row_needs_cancelled_marker($cancelled, ['ref', 'booked']));
        $this->assertFalse(intersoccer_brp_row_needs_cancelled_marker($cancelled, ['ref', 'order_status']));
        $this->assertFalse(intersoccer_brp_row_needs_cancelled_marker(['ref' => '1001-501'], ['ref']));
        $this->assertSame('ref', intersoccer_brp_cancelled_marker_column(['booked', 'ref']));
        $this->assertSame('booked', intersoccer_brp_cancelled_marker_column(['booked', 'venue']));
        $this->assertSame('[Cancelled] 1004-504', intersoccer_brp_cancelled_marker_text('1004-504'));
    }

    public function test_open_ended_event_filter_note_uses_real_wording() {
        $only_from = intersoccer_brp_event_filter_note([], ['event_from' => '2027-01-01', 'event_to' => '']);
        $this->assertStringContainsString('from 2027-01-01 onwards', $only_from);
        $only_to = intersoccer_brp_event_filter_note([], ['event_from' => '', 'event_to' => '2027-06-30']);
        $this->assertStringContainsString('up to 2027-06-30', $only_to);
        $both = intersoccer_brp_event_filter_note([], ['event_from' => '2027-01-01', 'event_to' => '2027-06-30']);
        $this->assertStringContainsString('2027-01-01 to 2027-06-30', $both);
        foreach ([$only_from, $only_to, $both] as $note) {
            $this->assertStringNotContainsString('…', $note);
        }
    }

    public function test_average_order_value_divides_by_live_bookings_only() {
        $report = self::fixtureReport();
        $cancelled = [
            self::serviceRow(['ref' => '1004-504', 'order_id' => 1004, 'booked' => '2026-11-01']),
            self::serviceRow(['ref' => '1005-505', 'order_id' => 1005, 'booked' => '2026-10-29']),
        ];
        $plain = intersoccer_brp_apply($report, [], '', '', '2026', self::fixtureContext());
        $with = intersoccer_brp_apply($report, ['include_cancelled' => true, '_cancelled_rows' => $cancelled], '', '', '2026', self::fixtureContext());

        $this->assertSame(3, intersoccer_brp_live_booking_count($plain['totals']));
        $this->assertSame(5, $with['totals']['bookings']);
        $this->assertSame(3, intersoccer_brp_live_booking_count($with['totals']));
        $this->assertEqualsWithDelta(1300.0 / 3, intersoccer_brp_average_order_value($plain['totals']), 0.0001);
        $this->assertEqualsWithDelta(
            intersoccer_brp_average_order_value($plain['totals']),
            intersoccer_brp_average_order_value($with['totals']),
            0.0001,
            'AOV is the same with cancelled lines included and excluded'
        );
        $this->assertSame(0.0, intersoccer_brp_average_order_value(['bookings' => 2, 'cancelled_listed' => 2, 'final_price' => 50.0]));

        // The Excel footer uses the same average.
        $columns = ['ref', 'booked', 'final_price'];
        $built_plain = intersoccer_office365_build_booking_report_xlsx($plain, '', '', 2026, $columns);
        $built_with = intersoccer_office365_build_booking_report_xlsx($with, '', '', 2026, $columns);
        [, $cells_plain] = self::sheetCells($built_plain['content']);
        [, $cells_with] = self::sheetCells($built_with['content']);
        $aov = static function (array $cells) {
            foreach ($cells as $row) {
                if (($row[0] ?? null) === 'Average Order Value:') {
                    return round((float) $row[1], 4);
                }
            }
            return null;
        };
        if (class_exists('ZipArchive')) {
            $this->assertNotNull($aov($cells_plain));
            $this->assertSame($aov($cells_plain), $aov($cells_with));
        }
    }
}
