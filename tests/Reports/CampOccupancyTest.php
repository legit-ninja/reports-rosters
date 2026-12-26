<?php
/**
 * Weekly camp occupancy and under-booked alerts.
 */

namespace InterSoccer\ReportsRosters\Tests\Reports;

use InterSoccer\ReportsRosters\Commercial\CampOccupancyCalculator;
use InterSoccer\ReportsRosters\Commercial\CampOccupancyExcel;
use InterSoccer\ReportsRosters\Tests\TestCase;

class CampOccupancyTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		require_once dirname(__DIR__, 2) . '/includes/commercial/load.php';
	}

	public function test_zero_partial_full_and_over_capacity(): void {
		$calculator = new CampOccupancyCalculator();
		$settings = CampOccupancyCalculator::default_settings();
		$schedule = [$this->schedule_row(10, 100)];

		$zero = $calculator->calculate($schedule, [], $settings, '2027-03-20')[0];
		$this->assertSame(0, $zero['booked_count']);
		$this->assertSame(0.0, $zero['occupancy_pct']);
		$this->assertSame(10, $zero['remaining_seats']);
		$this->assertSame('critical', $zero['alert_level']);

		$partial = $calculator->calculate($schedule, $this->bookings(4), $settings, '2027-03-20')[0];
		$this->assertSame(4, $partial['booked_count']);
		$this->assertSame(40.0, $partial['occupancy_pct']);
		$this->assertSame(6, $partial['remaining_seats']);
		$this->assertSame(400.0, $partial['estimated_revenue']);
		$this->assertSame('critical', $partial['alert_level']);

		$full = $calculator->calculate($schedule, $this->bookings(10), $settings, '2027-03-20')[0];
		$this->assertSame(10, $full['booked_count']);
		$this->assertSame(100.0, $full['occupancy_pct']);
		$this->assertSame(0, $full['remaining_seats']);
		$this->assertSame('ok', $full['alert_level']);

		$over = $calculator->calculate($schedule, $this->bookings(12), $settings, '2027-03-20')[0];
		$this->assertSame(12, $over['booked_count']);
		$this->assertSame(120.0, $over['occupancy_pct']);
		$this->assertSame(-2, $over['remaining_seats']);
		$this->assertSame('over_capacity', $over['alert_level']);
	}

	public function test_capacity_zero_is_guarded(): void {
		$calculator = new CampOccupancyCalculator();
		$settings = CampOccupancyCalculator::default_settings();
		$empty = $calculator->calculate([$this->schedule_row(0, 100)], [], $settings, '2027-03-20')[0];
		$this->assertNull($empty['occupancy_pct']);
		$this->assertSame('capacity_unset', $empty['alert_level']);

		$booked = $calculator->calculate([$this->schedule_row(0, 100)], $this->bookings(2), $settings, '2027-03-20')[0];
		$this->assertNull($booked['occupancy_pct']);
		$this->assertSame('over_capacity', $booked['alert_level']);
	}

	public function test_cancelled_refunded_failed_and_placeholders_are_excluded(): void {
		$calculator = new CampOccupancyCalculator();
		$rosters = [
			$this->booking(['order_status' => 'wc-completed', 'final_price' => 90, 'base_price' => 100, 'discount_amount' => 10, 'discount_codes' => 'SIBLING']),
			$this->booking(['order_status' => 'processing', 'final_price' => 80, 'base_price' => 80, 'discount_amount' => 0, 'discount_codes' => '']),
			$this->booking(['order_status' => 'wc-cancelled']),
			$this->booking(['order_status' => 'wc-refunded']),
			$this->booking(['order_status' => 'wc-failed']),
			$this->booking(['order_status' => 'wc-completed', 'is_placeholder' => 1]),
			$this->booking(['order_status' => 'wc-completed', 'order_item_id' => 0]),
			$this->booking(['order_status' => 'wc-completed', 'venue' => 'Other Hall']),
			$this->booking(['order_status' => 'wc-completed', 'activity_type' => 'course']),
			$this->booking(['order_status' => 'wc-completed', 'start_date' => '2027-05-01', 'end_date' => '2027-05-05']),
			$this->booking(['order_status' => 'wc-completed', 'season' => 'Other Camp', 'product_name' => 'Other Camp', 'camp_name' => 'Other Camp']),
		];
		$row = $calculator->calculate([$this->schedule_row(10, 100)], $rosters, CampOccupancyCalculator::default_settings(), '2027-03-20')[0];

		$this->assertSame(2, $row['booked_count']);
		$this->assertSame(170.0, $row['actual_revenue']);
		$this->assertSame(180.0, $row['gross_revenue']);
		$this->assertSame(10.0, $row['discount_total']);
		$this->assertSame(1, $row['coupon_redemptions']);
		$this->assertSame(200.0, $row['estimated_revenue']);
	}

	public function test_alert_boundaries_lead_time_past_and_custom_thresholds(): void {
		$calculator = new CampOccupancyCalculator();
		$defaults = CampOccupancyCalculator::default_settings();

		$this->assertSame('critical', $calculator->classify(40.0, 4, 10, '2027-04-05', '2027-04-09', '2027-03-20', $defaults));
		$this->assertSame('warning', $calculator->classify(40.1, 5, 10, '2027-04-05', '2027-04-09', '2027-03-20', $defaults));
		$this->assertSame('warning', $calculator->classify(60.0, 6, 10, '2027-04-05', '2027-04-09', '2027-03-20', $defaults));
		$this->assertSame('ok', $calculator->classify(60.1, 7, 10, '2027-04-05', '2027-04-09', '2027-03-20', $defaults));

		$open = $calculator->window_open('2027-04-05', 6);
		$this->assertSame('2027-02-22', $open);
		$this->assertSame('not_yet', $calculator->classify(10.0, 1, 10, '2027-04-05', '2027-04-09', '2027-02-21', $defaults));
		$this->assertSame('critical', $calculator->classify(10.0, 1, 10, '2027-04-05', '2027-04-09', '2027-02-22', $defaults));
		$this->assertSame('critical', $calculator->classify(10.0, 1, 10, '2027-04-05', '2027-04-09', '2027-04-09', $defaults));
		$this->assertSame('past', $calculator->classify(10.0, 1, 10, '2027-04-05', '2027-04-09', '2027-04-10', $defaults));

		$custom = [
			'critical_occupancy_pct' => 20,
			'warning_occupancy_pct' => 30,
			'lead_time_weeks' => 6,
		];
		$this->assertSame('critical', $calculator->classify(20.0, 2, 10, '2027-04-05', '2027-04-09', '2027-03-20', $custom));
		$this->assertSame('warning', $calculator->classify(25.0, 3, 10, '2027-04-05', '2027-04-09', '2027-03-20', $custom));
		$this->assertSame('ok', $calculator->classify(31.0, 4, 10, '2027-04-05', '2027-04-09', '2027-03-20', $custom));

		$this->assertSame('warning', $calculator->classify(15.0, 2, 10, '2027-04-05', '2027-04-09', '2027-03-20', $defaults, 10));
		$this->assertSame('critical', $calculator->classify(70.0, 7, 10, '2027-04-05', '2027-04-09', '2027-03-20', $defaults, 80));
		$this->assertSame('ok', $calculator->classify(85.0, 9, 10, '2027-04-05', '2027-04-09', '2027-03-20', $defaults, 80));
	}

	public function test_row_threshold_from_schedule_overrides_critical_band(): void {
		$calculator = new CampOccupancyCalculator();
		$schedule = $this->schedule_row(10, 100);
		$schedule['alert_threshold'] = 10;
		$row = $calculator->calculate([$schedule], $this->bookings(2), CampOccupancyCalculator::default_settings(), '2027-03-20')[0];
		$this->assertSame(20.0, $row['occupancy_pct']);
		$this->assertSame('warning', $row['alert_level']);
	}

	public function test_settings_reject_critical_not_below_warning(): void {
		$result = CampOccupancyCalculator::sanitize_settings(
			[
				'critical_occupancy_pct' => 60,
				'warning_occupancy_pct' => 40,
				'lead_time_weeks' => 6,
			]
		);
		$this->assertFalse($result['ok']);
	}

	public function test_excel_export_contains_alert_level_and_no_personal_columns(): void {
		if (!CampOccupancyExcel::available()) {
			require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
		}
		if (!CampOccupancyExcel::available()) {
			$this->markTestSkipped('PhpSpreadsheet is not available.');
		}
		$calculator = new CampOccupancyCalculator();
		$rows = $calculator->calculate([$this->schedule_row(10, 100)], $this->bookings(4), CampOccupancyCalculator::default_settings(), '2027-03-20');
		$binary = (new CampOccupancyExcel())->build_binary($rows);
		$path = sys_get_temp_dir() . '/rr-2027-cc-' . uniqid('', true) . '.xlsx';
		file_put_contents($path, $binary);
		try {
			$spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
			$sheet = $spreadsheet->getActiveSheet();
			$this->assertSame('Alert level', $sheet->getCell('N1')->getValue());
			$this->assertSame('critical', $sheet->getCell('N2')->getValue());
			$this->assertSame('Lakeside Camp', $sheet->getCell('D2')->getValue());
			$headers = [];
			foreach (range('A', 'N') as $column) {
				$headers[] = (string) $sheet->getCell($column . '1')->getValue();
			}
			$joined = strtolower(implode(' ', $headers));
			$this->assertStringNotContainsString('email', $joined);
			$this->assertStringNotContainsString('phone', $joined);
			$this->assertStringNotContainsString('child', $joined);
		} finally {
			if (is_file($path)) {
				unlink($path);
			}
		}
	}

	public function test_one_week_roster_rows_count_only_in_their_own_week(): void {
		$calculator = new CampOccupancyCalculator();
		$week_one = $this->schedule_row(10, 100);
		$week_two = $this->schedule_row(10, 100);
		$week_two['week_start'] = '2027-04-12';
		$week_two['week_end'] = '2027-04-16';
		$rosters = [
			$this->booking(
				[
					'order_item_id' => 1001,
					'camp_terms' => 'Week 1',
					'selected_days' => 'Monday, Tuesday, Wednesday, Thursday, Friday',
					'start_date' => '2027-04-05',
					'end_date' => '2027-04-09',
				]
			),
			$this->booking(
				[
					'order_item_id' => 1002,
					'camp_terms' => 'Week 2',
					'selected_days' => 'Monday, Tuesday, Wednesday, Thursday, Friday',
					'start_date' => '2027-04-12',
					'end_date' => '2027-04-16',
				]
			),
		];
		$rows = $calculator->calculate([$week_one, $week_two], $rosters, CampOccupancyCalculator::default_settings(), '2027-03-20');

		$this->assertSame(1, $rows[0]['booked_count']);
		$this->assertSame(1, $rows[1]['booked_count']);
		$this->assertTrue($calculator->matches($week_one, $rosters[0]));
		$this->assertFalse($calculator->matches($week_two, $rosters[0]));
		$this->assertFalse($calculator->matches($week_one, $rosters[1]));
		$this->assertTrue($calculator->matches($week_two, $rosters[1]));
	}

	public function test_roster_reader_uses_hpos_safe_live_order_status_helper(): void {
		$source = (string) file_get_contents(dirname(__DIR__, 2) . '/includes/commercial/class-camp-occupancy.php');
		$this->assertStringContainsString('intersoccer_roster_report_batch_load_live_order_statuses', $source);
		$this->assertStringNotContainsString('INNER JOIN {$wpdb->posts}', $source);
	}

	public function test_capability_matches_booking_reports_fallback(): void {
		$GLOBALS['intersoccer_test_current_user_caps'] = [];
		$this->assertFalse(intersoccer_commercial_current_user_can());
		$GLOBALS['intersoccer_test_current_user_caps'] = ['manage_woocommerce' => true];
		$this->assertTrue(intersoccer_commercial_current_user_can());
		unset($GLOBALS['intersoccer_test_current_user_caps']);
	}

	/**
	 * @param int   $capacity
	 * @param float $price
	 * @return array<string,mixed>
	 */
	private function schedule_row($capacity, $price) {
		return [
			'venue' => 'Hall A',
			'region' => 'Geneva',
			'camp_name' => 'Lakeside Camp',
			'camp_slug' => 'lakeside-camp',
			'week_start' => '2027-04-05',
			'week_end' => '2027-04-09',
			'capacity' => $capacity,
			'price' => $price,
			'alert_threshold' => null,
		];
	}

	/**
	 * @param int $count
	 * @return array<int,array<string,mixed>>
	 */
	private function bookings($count) {
		$rows = [];
		for ($i = 0; $i < $count; $i++) {
			$rows[] = $this->booking(['order_item_id' => 1000 + $i]);
		}

		return $rows;
	}

	/**
	 * @param array<string,mixed> $overrides
	 * @return array<string,mixed>
	 */
	private function booking(array $overrides = []) {
		return array_merge(
			[
				'venue' => 'Hall A',
				'season' => 'Lakeside Camp 2027',
				'camp_name' => '',
				'product_name' => 'Lakeside Camp',
				'camp_terms' => '',
				'activity_type' => 'Camp',
				'age_group' => 'U10',
				'start_date' => '2027-04-05',
				'end_date' => '2027-04-09',
				'base_price' => 100,
				'discount_amount' => 0,
				'final_price' => 100,
				'discount_codes' => '',
				'is_placeholder' => 0,
				'order_item_id' => 1001,
				'order_status' => 'wc-completed',
			],
			$overrides
		);
	}
}
