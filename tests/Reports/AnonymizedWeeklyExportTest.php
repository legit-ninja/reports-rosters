<?php
/**
 * Anonymized weekly summary export and personal-data guard.
 */

namespace InterSoccer\ReportsRosters\Tests\Reports;

use InterSoccer\ReportsRosters\Commercial\AnonymizedWeeklyExport;
use InterSoccer\ReportsRosters\Commercial\CampOccupancyCalculator;
use InterSoccer\ReportsRosters\Tests\TestCase;

class AnonymizedWeeklyExportTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		require_once dirname(__DIR__, 2) . '/includes/commercial/load.php';
	}

	public function test_aggregation_accuracy_and_allowlist(): void {
		$export = new AnonymizedWeeklyExport();
		$rows = $export->build_rows(
			[$this->schedule()],
			[
				$this->booking(['age_group' => 'U8', 'base_price' => 100, 'discount_amount' => 10, 'final_price' => 90, 'discount_codes' => 'SIBLING']),
				$this->booking(['age_group' => 'U12', 'base_price' => 50, 'discount_amount' => 0, 'final_price' => 50, 'discount_codes' => '']),
			],
			CampOccupancyCalculator::default_settings(),
			'2027-03-20'
		);

		$this->assertCount(2, $rows);
		$by_age = [];
		foreach ($rows as $row) {
			$this->assertSame(AnonymizedWeeklyExport::allowed_keys(), array_keys($row));
			$by_age[$row['age_group']] = $row;
		}
		$this->assertSame(1, $by_age['U8']['booking_count']);
		$this->assertSame(90.0, $by_age['U8']['net_revenue']);
		$this->assertSame(10.0, $by_age['U8']['discount_total']);
		$this->assertSame(1, $by_age['U8']['coupon_redemptions']);
		$this->assertSame(1, $by_age['U12']['booking_count']);
		$this->assertSame(50.0, $by_age['U12']['net_revenue']);
		$this->assertSame(10, $by_age['U8']['capacity']);
		$this->assertSame(20.0, $by_age['U8']['occupancy_pct']);
		$this->assertSame('critical', $by_age['U8']['alert_level']);
		$this->assertSame('Lakeside Camp', $by_age['U8']['season']);
		$this->assertSame('Camp', $by_age['U8']['activity_type']);
	}

	public function test_export_contains_no_personal_data_from_source_records(): void {
		$export = new AnonymizedWeeklyExport();
		$source = $this->booking(
			[
				'player_first_name' => 'Test Child A',
				'player_last_name' => 'Test Child A',
				'player_name' => 'Test Child A',
				'player_dob' => '2014-02-02',
				'parent_first_name' => 'Test Parent A',
				'parent_last_name' => 'Test Parent A',
				'parent_email' => 'child-a@example.invalid',
				'parent_phone' => '+41790001122',
				'player_medical' => 'synthetic-allergy-note',
				'player_dietary' => 'synthetic-dietary-note',
				'order_id' => 880011,
				'customer_id' => 770022,
				'order_item_id' => 660033,
				'notes' => 'free text note',
			]
		);
		$rows = $export->build_rows(
			[$this->schedule()],
			[$source],
			CampOccupancyCalculator::default_settings(),
			'2027-03-20'
		);
		$csv = $export->to_csv($rows);
		$json = $export->to_json($rows);
		$serialized = $csv . "\n" . $json . "\n" . serialize($rows);

		foreach (
			[
				'Test Child A',
				'Test Parent A',
				'child-a@example.invalid',
				'+41790001122',
				'2014-02-02',
				'synthetic-allergy-note',
				'synthetic-dietary-note',
				'880011',
				'770022',
				'660033',
				'free text note',
				'player_first_name',
				'player_dob',
				'parent_email',
				'parent_phone',
				'player_medical',
				'order_id',
				'customer_id',
				'order_item_id',
			] as $forbidden
		) {
			$this->assertStringNotContainsString($forbidden, $serialized);
		}
	}

	public function test_guard_drops_extra_keys_and_refuses_email_in_an_allowed_cell(): void {
		$export = new AnonymizedWeeklyExport();
		$export->set_known_values($this->known_fixture_values());
		$safe = $export->guard_rows(
			[
				[
					'year' => 2027,
					'week_start' => '2027-04-05',
					'week_end' => '2027-04-09',
					'season' => 'Lakeside Camp',
					'activity_type' => 'Camp',
					'region' => 'Geneva',
					'venue' => 'Hall A',
					'age_group' => 'U10',
					'booking_count' => 1,
					'capacity' => 10,
					'occupancy_pct' => 10,
					'remaining_seats' => 9,
					'gross_revenue' => 100,
					'discount_total' => 0,
					'net_revenue' => 100,
					'coupon_redemptions' => 0,
					'alert_level' => 'critical',
					'player_dob' => '2014-02-02',
					'parent_email' => 'child-a@example.invalid',
				],
			]
		);
		$this->assertArrayNotHasKey('player_dob', $safe[0]);
		$this->assertArrayNotHasKey('parent_email', $safe[0]);

		$poisoned = $safe;
		$poisoned[0]['venue'] = 'child-a@example.invalid';
		$download = $export->download_body($poisoned, 'csv');
		$this->assertFalse($download['ok']);
		$this->assertSame('', $download['body']);

		$phone = $safe;
		$phone[0]['region'] = '079 000 11 22';
		$phone_download = $export->download_body($phone, 'json');
		$this->assertFalse($phone_download['ok']);
		$this->assertSame('', $phone_download['body']);
	}

	public function test_empty_week_still_exports_one_aggregated_row(): void {
		$export = new AnonymizedWeeklyExport();
		$rows = $export->build_rows(
			[$this->schedule()],
			[],
			CampOccupancyCalculator::default_settings(),
			'2027-03-20'
		);
		$this->assertCount(1, $rows);
		$this->assertSame(0, $rows[0]['booking_count']);
		$this->assertSame('', $rows[0]['age_group']);
		$csv = $export->to_csv($rows);
		$this->assertStringContainsString('booking_count', $csv);
	}

	/**
	 * @dataProvider planted_text_column_provider
	 */
	public function test_planted_name_in_each_text_column_refuses_csv_and_json($column): void {
		$export = new AnonymizedWeeklyExport();
		$export->set_known_values($this->known_fixture_values());
		$planted = 'Planted Name X';
		$row = $this->safe_export_row();
		$row[$column] = $planted;

		foreach (['csv', 'json'] as $format) {
			$download = $export->download_body([$row], $format);
			$this->assertFalse($download['ok'], $column . ' ' . $format);
			$this->assertSame('', $download['body'], $column . ' ' . $format);
			$this->assertStringContainsString('not on the allowed list', $download['message']);
			$this->assertStringContainsString($column, $download['message']);
			$this->assertStringNotContainsString($planted, $download['message']);
		}
	}

	/**
	 * @return array<int,array<int,string>>
	 */
	public function planted_text_column_provider() {
		return [
			['age_group'],
			['season'],
			['activity_type'],
			['region'],
			['venue'],
			['alert_level'],
		];
	}

	public function test_normal_values_pass_and_produce_csv_and_json(): void {
		$export = new AnonymizedWeeklyExport();
		$rows = $export->build_rows(
			[$this->schedule()],
			[
				$this->booking(['age_group' => '  u10  ']),
				$this->booking(['age_group' => '5-13y (Full Day)', 'order_item_id' => 1002]),
			],
			CampOccupancyCalculator::default_settings(),
			'2027-03-20'
		);

		$this->assertNotEmpty($rows);
		$csv = $export->to_csv($rows);
		$json = $export->to_json($rows);
		$this->assertStringContainsString('Lakeside Camp', $csv);
		$this->assertStringContainsString('Hall A', $csv);
		$this->assertStringContainsString('Geneva', $json);
		$this->assertStringContainsString('5-13y (Full Day)', $json);

		$trimmed = $this->safe_export_row();
		$trimmed['venue'] = '  Hall A  ';
		$trimmed['region'] = ' geneva ';
		$export->set_known_values($this->known_fixture_values());
		$ok = $export->download_body([$trimmed], 'csv');
		$this->assertTrue($ok['ok']);
		$this->assertNotSame('', $ok['body']);
	}

	public function test_blank_age_group_and_blank_region_are_allowed(): void {
		$export = new AnonymizedWeeklyExport();
		$export->set_known_values($this->known_fixture_values());
		$row = $this->safe_export_row();
		$row['age_group'] = '';
		$row['region'] = '';
		$download = $export->download_body([$row], 'json');
		$this->assertTrue($download['ok']);
		$this->assertNotSame('', $download['body']);
	}

	/**
	 * @return array<string,array<int,string>>
	 */
	private function known_fixture_values() {
		return [
			'season' => ['Lakeside Camp'],
			'venue' => ['Hall A'],
			'region' => ['Geneva'],
			'age_group' => ['U8', 'U10', 'U12', '5-13y (Full Day)'],
		];
	}

	/**
	 * @return array<string,mixed>
	 */
	private function safe_export_row() {
		return [
			'year' => 2027,
			'week_start' => '2027-04-05',
			'week_end' => '2027-04-09',
			'season' => 'Lakeside Camp',
			'activity_type' => 'Camp',
			'region' => 'Geneva',
			'venue' => 'Hall A',
			'age_group' => 'U10',
			'booking_count' => 1,
			'capacity' => 10,
			'occupancy_pct' => 10,
			'remaining_seats' => 9,
			'gross_revenue' => 100,
			'discount_total' => 0,
			'net_revenue' => 100,
			'coupon_redemptions' => 0,
			'alert_level' => 'critical',
		];
	}

	/**
	 * @return array<string,mixed>
	 */
	private function schedule() {
		return [
			'venue' => 'Hall A',
			'region' => 'Geneva',
			'camp_name' => 'Lakeside Camp',
			'camp_slug' => 'lakeside-camp',
			'week_start' => '2027-04-05',
			'week_end' => '2027-04-09',
			'capacity' => 10,
			'price' => 100,
			'alert_threshold' => null,
		];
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
				'product_name' => 'Lakeside Camp',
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
