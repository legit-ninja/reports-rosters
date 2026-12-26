<?php
/**
 * Seasonal preset resolution for Winter Courses, Spring Courses, and Easter Camps.
 */

namespace InterSoccer\ReportsRosters\Tests\Reports;

use InterSoccer\ReportsRosters\Commercial\SeasonalPresetResolver;
use InterSoccer\ReportsRosters\Tests\TestCase;

class SeasonalPresetResolverTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		require_once dirname(__DIR__, 2) . '/includes/commercial/load.php';
	}

	/**
	 * @dataProvider year_provider
	 */
	public function test_presets_resolve_for_several_years($year): void {
		$resolver = new SeasonalPresetResolver();

		$winter = $resolver->resolve('winter_courses', $year, '2027-08-01');
		$this->assertSame('Course', $winter['activity_type']);
		$this->assertSame('Winter', $winter['season_type']);
		$this->assertSame('Winter Courses ' . $year, $winter['season_label']);
		$this->assertSame($year . '-01-01', $winter['start_date']);
		$this->assertSame($year . '-03-31', $winter['end_date']);

		$spring = $resolver->resolve('spring_courses', $year, '2027-08-01');
		$this->assertSame('Course', $spring['activity_type']);
		$this->assertSame('Spring', $spring['season_type']);
		$this->assertSame('Spring Courses ' . $year, $spring['season_label']);
		$this->assertSame($year . '-04-01', $spring['start_date']);
		$this->assertSame($year . '-06-30', $spring['end_date']);

		$easter = $resolver->resolve('easter_camps', $year, '2027-08-01');
		$this->assertSame('Camp', $easter['activity_type']);
		$this->assertSame('Easter', $easter['season_type']);
		$this->assertSame('Easter Camps ' . $year, $easter['season_label']);
		$this->assertSame($year . '-03-01', $easter['start_date']);
		$this->assertSame($year . '-05-31', $easter['end_date']);
	}

	/**
	 * @return array<int,array<int,int>>
	 */
	public function year_provider() {
		return [[2026], [2027], [2028]];
	}

	public function test_default_year_before_during_and_after_each_season(): void {
		$resolver = new SeasonalPresetResolver();

		$this->assertSame(2027, $resolver->resolve('winter_courses', null, '2026-12-15')['year']);
		$this->assertSame(2027, $resolver->resolve('winter_courses', null, '2027-02-10')['year']);
		$this->assertSame(2027, $resolver->resolve('winter_courses', null, '2027-03-31')['year']);
		$this->assertSame(2028, $resolver->resolve('winter_courses', null, '2027-04-01')['year']);

		$this->assertSame(2027, $resolver->resolve('spring_courses', null, '2027-03-01')['year']);
		$this->assertSame(2027, $resolver->resolve('spring_courses', null, '2027-05-15')['year']);
		$this->assertSame(2027, $resolver->resolve('spring_courses', null, '2027-06-30')['year']);
		$this->assertSame(2028, $resolver->resolve('spring_courses', null, '2027-07-01')['year']);

		$this->assertSame(2027, $resolver->resolve('easter_camps', null, '2027-02-01')['year']);
		$this->assertSame(2027, $resolver->resolve('easter_camps', null, '2027-04-10')['year']);
		$this->assertSame(2027, $resolver->resolve('easter_camps', null, '2027-05-31')['year']);
		$this->assertSame(2028, $resolver->resolve('easter_camps', null, '2027-06-01')['year']);
	}

	public function test_unknown_preset_and_invalid_year_return_null(): void {
		$resolver = new SeasonalPresetResolver();

		$this->assertNull($resolver->resolve('summer_camps', 2027, '2027-01-15'));
		$this->assertNull($resolver->resolve('', 2027, '2027-01-15'));
		$this->assertNull($resolver->resolve('winter_courses', '20x7', '2027-01-15'));
		$this->assertNull($resolver->resolve('winter_courses', 1999, '2027-01-15'));
	}

	public function test_query_args_match_existing_report_parameters(): void {
		$resolver = new SeasonalPresetResolver();
		$winter = $resolver->resolve('winter_courses', 2027, '2027-01-10');

		$this->assertSame(
			[
				'year' => '2027',
				'activity_type' => 'Course',
				'season_type' => 'Winter',
			],
			$resolver->booking_report_query_args($winter)
		);
		$this->assertArrayNotHasKey('start_date', $resolver->booking_report_query_args($winter));
		$this->assertArrayNotHasKey('end_date', $resolver->booking_report_query_args($winter));
		$this->assertSame(
			[
				'year' => '2027',
				'activity_type' => 'Course',
				'season_type' => 'Winter',
			],
			$resolver->final_report_query_args($winter)
		);
	}

	public function test_preset_links_use_english_labels_and_existing_filters(): void {
		ob_start();
		intersoccer_commercial_render_booking_preset_links();
		$booking = (string) ob_get_clean();

		$this->assertStringContainsString('Winter Courses', $booking);
		$this->assertStringContainsString('Spring Courses', $booking);
		$this->assertStringContainsString('Easter Camps', $booking);
		$this->assertStringContainsString('Season presets (opens Final Reports):', $booking);
		$this->assertStringContainsString('page=intersoccer-final-reports', $booking);
		$this->assertStringContainsString('activity_type=Course', $booking);
		$this->assertStringContainsString('season_type=Winter', $booking);
		$this->assertStringContainsString('activity_type=Camp', $booking);
		$this->assertStringContainsString('season_type=Easter', $booking);
		$this->assertStringContainsString('year=', $booking);
		$this->assertStringNotContainsString('start_date=', $booking);
		$this->assertStringNotContainsString('end_date=', $booking);
		$this->assertStringNotContainsString('page=intersoccer-reports', $booking);

		ob_start();
		intersoccer_commercial_render_final_preset_links('intersoccer-final-reports', false);
		$final = (string) ob_get_clean();
		$this->assertStringContainsString('activity_type=Course', $final);
		$this->assertStringContainsString('season_type=Winter', $final);
		$this->assertStringContainsString('activity_type=Camp', $final);
		$this->assertStringContainsString('season_type=Easter', $final);
	}

	public function test_existing_booking_report_signature_is_unchanged(): void {
		$source = (string) file_get_contents(dirname(__DIR__, 2) . '/includes/reporting-discounts.php');
		$this->assertStringContainsString(
			'function intersoccer_get_financial_booking_report($start_date = \'\', $end_date = \'\', $year = \'\', $region = \'\')',
			$source
		);
		$export = (string) file_get_contents(dirname(__DIR__, 2) . '/includes/reports-export.php');
		$this->assertStringContainsString('function intersoccer_office365_generate_final_reports_xlsx', $export);
	}

	public function test_spring_preset_selects_spring_when_data_only_extracts_summer(): void {
		$this->load_season_helpers();
		$resolver = new SeasonalPresetResolver();
		$spring = $resolver->resolve('spring_courses', 2027, '2027-03-01');
		$query = $resolver->final_report_query_args($spring);

		$this->assertSame('2027', $query['year']);
		$this->assertSame('Course', $query['activity_type']);
		$this->assertSame('Spring', $query['season_type']);

		$labels = ['Spring/Summer 2027', 'Winter Courses 2027'];
		$extracted = [];
		foreach ($labels as $label) {
			$type = intersoccer_extract_season_type($label);
			if ($type && !in_array($type, $extracted, true)) {
				$extracted[] = $type;
			}
		}
		sort($extracted);
		$this->assertSame(['Summer', 'Winter'], $extracted);
		$this->assertNotContains('Spring', $extracted);

		$options = SeasonalPresetResolver::ensure_requested_season_type_option($extracted, $query['season_type']);
		$this->assertContains('Spring', $options);
		$this->assertSame('Spring', $this->selected_season_option($options, $query['season_type']));

		$entries = [
			['season' => 'Spring Courses 2027'],
			['season' => 'Spring/Summer 2027'],
			['season' => 'Winter Courses 2027'],
			['season' => 'Summer Courses 2027'],
		];
		$filtered = array_values(
			array_filter(
				$entries,
				static function ($row) {
					return intersoccer_reports_entry_matches_season_type($row, 'Spring');
				}
			)
		);
		$this->assertSame(['Spring Courses 2027', 'Spring/Summer 2027'], array_column($filtered, 'season'));
	}

	public function test_ordinary_final_reports_season_dropdown_is_unchanged_without_a_request(): void {
		$this->load_season_helpers();
		$labels = ['Spring/Summer 2027', 'Winter Courses 2027', 'Easter Camps 2027'];
		$extracted = [];
		foreach ($labels as $label) {
			$type = intersoccer_extract_season_type($label);
			if ($type && !in_array($type, $extracted, true)) {
				$extracted[] = $type;
			}
		}
		sort($extracted);

		$this->assertSame(['Easter', 'Summer', 'Winter'], $extracted);
		$this->assertSame(
			$extracted,
			SeasonalPresetResolver::ensure_requested_season_type_option($extracted, '')
		);
		$this->assertSame('', $this->selected_season_option($extracted, ''));
		$this->assertSame(
			['Summer', 'Winter', 'Autumn', 'Spring', 'Easter', 'Halloween'],
			[
				intersoccer_extract_season_type('Summer Camps 2027'),
				intersoccer_extract_season_type('Winter Courses 2027'),
				intersoccer_extract_season_type('Autumn Courses 2027'),
				intersoccer_extract_season_type('Spring Courses 2027'),
				intersoccer_extract_season_type('Easter Camps 2027'),
				intersoccer_extract_season_type('Halloween Camp 2027'),
			]
		);
		$this->assertSame('Summer', intersoccer_extract_season_type('Spring/Summer 2027'));
	}

	public function test_final_reports_page_uses_the_requested_season_type_option_helper(): void {
		$source = (string) file_get_contents(dirname(__DIR__, 2) . '/includes/reports-ui.php');
		$this->assertStringContainsString(
			'intersoccer_commercial_ensure_final_reports_season_type_option($unique_season_types, $season_type)',
			$source
		);
		$this->assertStringContainsString('$extracted_type = intersoccer_extract_season_type($season);', $source);
	}

	/**
	 * @return void
	 */
	private function load_season_helpers() {
		$includes = dirname(__DIR__, 2) . '/includes';
		if (!function_exists('intersoccer_extract_season_type') && is_readable($includes . '/reports-data.php')) {
			require_once $includes . '/reports-data.php';
		}
		if (!function_exists('intersoccer_reports_entry_matches_season_type') && is_readable($includes . '/final-reports-aggregation.php')) {
			require_once $includes . '/final-reports-aggregation.php';
		}
		$this->assertTrue(function_exists('intersoccer_extract_season_type'));
		$this->assertTrue(function_exists('intersoccer_reports_entry_matches_season_type'));
	}

	/**
	 * Mirror the Final Reports dropdown: a missing option falls back to All.
	 *
	 * @param string[] $options
	 * @param string   $requested
	 * @return string
	 */
	private function selected_season_option(array $options, $requested) {
		$requested = (string) $requested;
		if ($requested !== '' && in_array($requested, $options, true)) {
			return $requested;
		}

		return '';
	}
}
