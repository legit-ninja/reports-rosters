<?php
/**
 * Season-table merge, unrecorded narrative guard, open-window note, and order/line-item labels.
 *
 * @package InterSoccer\ReportsRosters\Tests\Campaign
 */

namespace InterSoccer\ReportsRosters\Tests\Campaign;

use InterSoccer\ReportsRosters\Campaign\Export\CampaignReportSections;
use InterSoccer\ReportsRosters\Campaign\Export\DocxExporter;
use InterSoccer\ReportsRosters\Campaign\Export\ExcelExporter;
use InterSoccer\ReportsRosters\Tests\TestCase;
use PhpOffice\PhpSpreadsheet\IOFactory;

class CampaignSeasonTableTest extends TestCase {

	/**
	 * @param int    $count
	 * @param string $season
	 * @param string $camp_week
	 * @return array<int,array<string,mixed>>
	 */
	private function child_rows($count, $season, $camp_week) {
		$rows = [];
		for ($i = 0; $i < $count; $i++) {
			$rows[] = [
				'season' => $season,
				'camp_week' => $camp_week,
				'order_id' => $i + 1,
			];
		}
		return $rows;
	}

	/**
	 * @param array<string,mixed> $extra
	 * @return array<string,mixed>
	 */
	private function payload(array $extra) {
		$base = [
			'campaign' => [
				'name' => 'Sample promotion',
				'start' => '2026-03-01 00:00:00',
				'end' => '2026-03-31 23:59:59',
			],
			'headline' => [
				'orders' => 10,
				'line_item_bookings' => 0,
				'revenue_order_totals' => 100,
				'avg_order_value' => 10,
			],
			'demand' => ['by_week' => []],
			'child_rows' => [],
			'timing' => [],
			'coupons' => [],
		];
		return array_replace_recursive($base, $extra);
	}

	/**
	 * @param array{headers:string[],rows:array<int,string[]>} $table
	 * @return array<string,array{0:string,1:string,2:string}>
	 */
	private function season_index(array $table) {
		$out = [];
		foreach ($table['rows'] as $row) {
			$out[(string) $row[0]] = $row;
		}
		return $out;
	}

	public function test_season_table_merges_weeks_and_child_rows_without_double_count() {
		$children = array_merge(
			$this->child_rows(100, 'not_recorded', 'course_sunday'),
			$this->child_rows(100, '(not recorded)', 'course_dimanche'),
			$this->child_rows(100, 'Not recorded', 'course_mittwou'),
			$this->child_rows(20, '', 'easter'),
			$this->child_rows(19, 'not_recorded', 'easter_2026')
		);
		$this->assertCount(339, $children);

		$payload = $this->payload([
			'headline' => ['line_item_bookings' => 339],
			'child_rows' => $children,
			'demand' => [
				'by_week' => [
					'course_sunday' => ['key' => 'course_sunday', 'label' => 'course_sunday', 'bookings' => 100, 'revenue' => 10],
					'course_dimanche' => ['key' => 'course_dimanche', 'label' => 'course_dimanche', 'bookings' => 100, 'revenue' => 20],
					'course_mittwou' => ['key' => 'course_mittwou', 'label' => 'course_mittwou', 'bookings' => 100, 'revenue' => 15],
					'easter' => ['key' => 'easter', 'label' => 'easter', 'bookings' => 20, 'revenue' => 1500],
					'holiday_easter' => ['key' => 'holiday_easter', 'label' => 'Easter 2026', 'bookings' => 19, 'revenue' => 250],
				],
			],
		]);

		$model = CampaignReportSections::build($payload);
		$index = $this->season_index($model['season_table']);

		$this->assertSame('339', $index['TOTAL'][1]);
		$this->assertArrayHasKey('Easter', $index);
		$this->assertArrayNotHasKey('Easter 2026', $index);
		$this->assertArrayHasKey('(not recorded)', $index);
		$this->assertArrayNotHasKey('Not recorded', $index);
		$this->assertSame('300', $index['(not recorded)'][1]);
		$this->assertSame('39', $index['Easter'][1]);
		$this->assertSame('1,750.00', $index['Easter'][2]);
		$this->assertNotSame('0.00', $index['Easter'][2]);

		foreach (array_keys($index) as $label) {
			if ($label === 'TOTAL') {
				continue;
			}
			$this->assertDoesNotMatchRegularExpression('/course_/i', $label);
		}
		$this->assertCount(3, $index);
	}

	public function test_display_season_collapses_year_and_not_recorded_aliases() {
		$this->assertSame('Easter', CampaignReportSections::display_season('Easter 2026'));
		$this->assertSame('Easter', CampaignReportSections::display_season('Easter'));
		$this->assertSame(
			CampaignReportSections::display_season('Not recorded'),
			CampaignReportSections::display_season('(not recorded)')
		);
		$this->assertSame(
			CampaignReportSections::display_season('not_recorded'),
			CampaignReportSections::display_season('')
		);
		$this->assertSame('(not recorded)', CampaignReportSections::display_season('course_sunday'));
		$this->assertSame('Easter', CampaignReportSections::week_season_label('easter_2026', 'Easter 2026'));
		$this->assertSame('(not recorded)', CampaignReportSections::week_season_label('course_dimanche', 'course_dimanche'));
	}

	public function test_narrative_skips_unrecorded_season_as_a_destination() {
		$payload = $this->payload([
			'headline' => ['orders' => 10, 'line_item_bookings' => 4, 'revenue_order_totals' => 40, 'avg_order_value' => 4],
			'child_rows' => $this->child_rows(4, 'not_recorded', 'course_sunday'),
			'demand' => [
				'by_week' => [
					'course_sunday' => ['key' => 'course_sunday', 'label' => 'course_sunday', 'bookings' => 4, 'revenue' => 40],
				],
			],
		]);
		$model = CampaignReportSections::build($payload);
		$exec = implode(' ', array_column($model['exec_summary'], 'text'));
		$leads = implode(' ', array_column($model['recommendations'], 'lead'));

		$this->assertStringNotContainsStringIgnoringCase('sold into (not recorded)', $exec);
		$this->assertStringNotContainsStringIgnoringCase('sold into not recorded', $exec);
		$this->assertStringNotContainsStringIgnoringCase('Point creative and inventory at (not recorded)', $leads);
		$this->assertStringNotContainsStringIgnoringCase('Point creative and inventory at Not recorded', $leads);
		$this->assertSame('Where the demand went', $model['demand_title']);
	}

	public function test_narrative_names_a_real_top_season() {
		$payload = $this->payload([
			'headline' => ['line_item_bookings' => 5],
			'child_rows' => array_merge(
				$this->child_rows(4, 'Easter 2026', 'easter'),
				$this->child_rows(1, 'not_recorded', 'course_sunday')
			),
			'demand' => [
				'by_week' => [
					'easter' => ['key' => 'easter', 'label' => 'Easter', 'bookings' => 4, 'revenue' => 80],
				],
			],
		]);
		$model = CampaignReportSections::build($payload);
		$exec = implode(' ', array_column($model['exec_summary'], 'text'));
		$leads = implode(' ', array_column($model['recommendations'], 'lead'));
		$this->assertStringContainsString('It sold into Easter', $exec);
		$this->assertStringContainsString('Point creative and inventory at Easter.', $leads);
		$this->assertStringNotContainsStringIgnoringCase('not recorded', $exec);
		$this->assertStringNotContainsStringIgnoringCase('not recorded', $leads);
	}

	public function test_as_of_note_only_while_the_campaign_window_is_still_open() {
		$open = $this->payload([
			'campaign' => [
				'name' => 'Open window',
				'start' => '2099-06-01 00:00:00',
				'end' => '2099-06-30 23:59:59',
			],
			'coupons' => [
				[
					'code' => 'PROMO',
					'orders' => 1,
					'line_items' => 1,
					'revenue' => 10,
					'attach_rate' => 10,
					'date_expires' => '2020-01-15 00:00:00',
				],
			],
		]);
		$open_model = CampaignReportSections::build($open);
		$this->assertStringContainsString('As of', $open_model['as_of_note']);
		$this->assertStringContainsString('still open', $open_model['as_of_note']);
		$this->assertStringContainsString($open_model['as_of_note'], $open_model['window_note']);
		$this->assertStringContainsString('2099', $open_model['subtitle']);
		$this->assertStringNotContainsString('January 2020', $open_model['subtitle']);
		$this->assertStringNotContainsString('2020-01-15', $open_model['subtitle']);

		$closed = $this->payload([
			'campaign' => [
				'name' => 'Closed window',
				'start' => '2020-01-01 00:00:00',
				'end' => '2020-01-02 23:59:59',
			],
			'data_notes' => [
				['topic' => 'Window', 'detail' => 'Campaign window ends 2020-01-02 23:59:59.'],
			],
		]);
		$closed_model = CampaignReportSections::build($closed);
		$this->assertSame('', $closed_model['as_of_note']);
		$this->assertStringNotContainsString('As of', $closed_model['window_note']);
		$this->assertStringContainsString('2020-01-02 23:59:59', $closed_model['window_note']);

		if (!class_exists('ZipArchive')) {
			return;
		}
		$docx = (new DocxExporter())->build($open);
		$text = $this->word_text($docx);
		$this->assertStringContainsString('As of', $text);
		$this->assertStringContainsString('2099', $text);
	}

	public function test_excel_as_of_note_follows_the_campaign_window() {
		if (!class_exists('ZipArchive')) {
			$this->markTestSkipped('ZipArchive is required to read the workbook.');
		}
		$open = $this->minimal_export_payload('2099-06-01 00:00:00', '2099-06-30 23:59:59');
		$open_sheet = $this->load_workbook($open);
		$bookings = $open_sheet->getSheetByName('Bookings');
		$notes = $open_sheet->getSheetByName('Data Notes');
		$header = (string) $bookings->getCell('A2')->getValue();
		$this->assertStringContainsString('2099-06-01', $header);
		$this->assertStringContainsString('2099-06-30 23:59', $header);
		$this->assertStringContainsString('As of', $header);
		$this->assertStringNotContainsString('2020-01-15', $header);
		$this->assertSame('As of', (string) $notes->getCell('A5')->getValue());
		$this->assertStringContainsString('still open', (string) $notes->getCell('B5')->getValue());

		$closed = $this->minimal_export_payload('2020-01-01 00:00:00', '2020-01-02 23:59:59');
		$closed_sheet = $this->load_workbook($closed);
		$closed_header = (string) $closed_sheet->getSheetByName('Bookings')->getCell('A2')->getValue();
		$this->assertStringContainsString('2020-01-02 23:59', $closed_header);
		$this->assertStringNotContainsString('As of', $closed_header);
		$closed_notes = $closed_sheet->getSheetByName('Data Notes');
		$this->assertNotSame('As of', (string) $closed_notes->getCell('A5')->getValue());
	}

	public function test_coded_orders_and_line_items_stay_separate_labels() {
		$payload = $this->payload([
			'campaign' => [
				'name' => 'Code split',
				'start' => '2020-01-01 00:00:00',
				'end' => '2020-01-02 23:59:59',
			],
			'headline' => [
				'orders' => 278,
				'coded_orders' => 242,
				'uncoded_orders' => 36,
				'line_item_bookings' => 300,
				'revenue_order_totals' => 1000,
				'avg_order_value' => 3.6,
			],
			'coupons' => [
				[
					'code' => 'PROMO',
					'orders' => 242,
					'line_items' => 300,
					'revenue' => 1000,
					'attach_rate' => 87,
				],
			],
		]);
		$model = CampaignReportSections::build($payload);
		$prose = (string) $model['codes_prose'];
		$this->assertStringContainsString('PROMO: 242 orders, 300 line items', $prose);
		$this->assertStringContainsString('Coded vs uncoded orders: 242 / 36.', $prose);
		$this->assertStringNotContainsString('300 orders', $prose);
		$this->assertStringNotContainsString('242 line items', $prose);

		$orders_row = null;
		foreach ($model['headline_rows'] as $row) {
			if (($row[0] ?? '') === 'Orders using a code') {
				$orders_row = $row;
			}
		}
		$this->assertNotNull($orders_row);
		$this->assertStringStartsWith('242', (string) $orders_row[1]);
		$this->assertStringNotContainsString('300', (string) $orders_row[1]);

		if (!class_exists('ZipArchive')) {
			return;
		}
		$wb = $this->load_workbook($payload);
		$summary = $wb->getSheetByName('Summary');
		$this->assertSame('Line items using a code', (string) $summary->getCell('A10')->getValue());
		$this->assertNotSame('Bookings using a code', (string) $summary->getCell('A10')->getValue());
		$by_day = $wb->getSheetByName('By Day');
		$this->assertSame('Orders using a code', (string) $by_day->getCell('E3')->getValue());
		$this->assertSame('Orders', (string) $by_day->getCell('C3')->getValue());
		$this->assertSame('Bookings', (string) $by_day->getCell('D3')->getValue());
	}

	/**
	 * @param string $start
	 * @param string $end
	 * @return array<string,mixed>
	 */
	private function minimal_export_payload($start, $end) {
		return $this->payload([
			'campaign' => [
				'name' => 'Window check',
				'start' => $start,
				'end' => $end,
			],
			'coupons' => [
				[
					'code' => 'PROMO',
					'orders' => 1,
					'line_items' => 2,
					'revenue' => 10,
					'attach_rate' => 50,
					'date_expires' => '2020-01-15 00:00:00',
				],
			],
			'child_rows' => [
				['season' => 'Easter', 'camp_week' => 'easter', 'order_id' => 1, 'booking_timestamp' => '2020-01-01 10:00:00'],
			],
			'headline' => ['orders' => 1, 'line_item_bookings' => 1],
		]);
	}

	/**
	 * @param array<string,mixed> $payload
	 * @return \PhpOffice\PhpSpreadsheet\Spreadsheet
	 */
	private function load_workbook(array $payload) {
		$binary = (new ExcelExporter())->build($payload);
		$this->assertSame('PK', substr($binary, 0, 2));
		$tmp = tempnam(sys_get_temp_dir(), 'campseas');
		file_put_contents($tmp, $binary);
		$wb = IOFactory::load($tmp);
		@unlink($tmp);
		return $wb;
	}

	/**
	 * @param array{mime:string,ext:string,body:string} $file
	 * @return string
	 */
	private function word_text(array $file) {
		if ($file['ext'] !== 'docx') {
			return $file['body'];
		}
		$tmp = tempnam(sys_get_temp_dir(), 'campseas');
		file_put_contents($tmp, $file['body']);
		$zip = new \ZipArchive();
		$this->assertTrue($zip->open($tmp) === true);
		$xml = (string) $zip->getFromName('word/document.xml');
		$zip->close();
		@unlink($tmp);
		return $xml;
	}
}
