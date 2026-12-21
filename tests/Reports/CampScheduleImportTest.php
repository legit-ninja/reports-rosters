<?php
/**
 * Camp schedule CSV and XLSX ingestion.
 */

namespace InterSoccer\ReportsRosters\Tests\Reports;

use InterSoccer\ReportsRosters\Commercial\CampScheduleSheet;
use InterSoccer\ReportsRosters\Commercial\MemoryCampScheduleStore;
use InterSoccer\ReportsRosters\Commercial\WpdbCampScheduleStore;
use InterSoccer\ReportsRosters\Tests\TestCase;

class CampScheduleImportTest extends TestCase {
	/** @var string[] */
	private $temp_files = [];

	protected function setUp(): void {
		parent::setUp();
		require_once dirname(__DIR__, 2) . '/includes/commercial/load.php';
	}

	protected function tearDown(): void {
		foreach ($this->temp_files as $path) {
			if (is_file($path)) {
				unlink($path);
			}
		}
		$this->temp_files = [];
		parent::tearDown();
	}

	public function test_valid_csv_imports_normalized_rows(): void {
		$csv = "Camp,Venue,Region,Week start,Week end,Capacity,Price,Alert threshold\n"
			. "Lakeside Camp,Hall A,Geneva,2027-04-05,2027-04-09,12,450.50,35\n";
		$store = new MemoryCampScheduleStore();
		$sheet = new CampScheduleSheet();
		$result = $sheet->import_csv($csv, $store, false, '2027-01-15 10:00:00');

		$this->assertTrue($result['ok']);
		$this->assertSame(1, $result['inserted']);
		$rows = $store->all();
		$this->assertCount(1, $rows);
		$this->assertSame('Lakeside Camp', $rows[0]['camp_name']);
		$this->assertSame('lakeside-camp', $rows[0]['camp_slug']);
		$this->assertSame('Hall A', $rows[0]['venue']);
		$this->assertSame('Geneva', $rows[0]['region']);
		$this->assertSame('2027-04-05', $rows[0]['week_start']);
		$this->assertSame('2027-04-09', $rows[0]['week_end']);
		$this->assertSame(12, $rows[0]['capacity']);
		$this->assertSame(450.5, $rows[0]['price']);
		$this->assertSame(35.0, $rows[0]['alert_threshold']);
		$this->assertSame('2027-01-15 10:00:00', $rows[0]['imported_at']);
	}

	public function test_header_aliases_and_normalization(): void {
		$csv = " camp name , VENUE , Region , Start date , End date , Places , Price , threshold \n"
			. "Hill Camp,Hall B,Vaud,05/04/2027,09/04/2027,8,300,\n";
		$store = new MemoryCampScheduleStore();
		$result = (new CampScheduleSheet())->import_csv($csv, $store, false, '2027-01-15 10:00:00');

		$this->assertTrue($result['ok'], json_encode($result['errors']));
		$row = $store->all()[0];
		$this->assertSame('Hill Camp', $row['camp_name']);
		$this->assertSame('2027-04-05', $row['week_start']);
		$this->assertSame(8, $row['capacity']);
		$this->assertNull($row['alert_threshold']);
	}

	public function test_malformed_rows_report_row_numbers_and_do_not_save(): void {
		$csv = "Camp,Venue,Week start,Week end,Capacity,Price\n"
			. "Lakeside Camp,Hall A,not-a-date,2027-04-09,12,450\n"
			. "Lakeside Camp,Hall A,2027-04-12,2027-04-10,12,450\n"
			. "Lakeside Camp,Hall A,2027-04-19,2027-04-23,-3,450\n"
			. "Lakeside Camp,Hall A,2027-04-26,2027-04-30,12,-1\n";
		$store = new MemoryCampScheduleStore();
		$result = (new CampScheduleSheet())->import_csv($csv, $store, false, '2027-01-15 10:00:00');

		$this->assertFalse($result['ok']);
		$this->assertSame([], $store->all());
		$messages = [];
		foreach ($result['errors'] as $error) {
			$messages[$error['row']][] = $error['message'];
		}
		$this->assertArrayHasKey(2, $messages);
		$this->assertArrayHasKey(3, $messages);
		$this->assertArrayHasKey(4, $messages);
		$this->assertArrayHasKey(5, $messages);
		$this->assertStringContainsString('Week start', implode(' ', $messages[2]));
		$this->assertStringContainsString('Week end is before week start', implode(' ', $messages[3]));
		$this->assertStringContainsString('Capacity', implode(' ', $messages[4]));
		$this->assertStringContainsString('Price', implode(' ', $messages[5]));
	}

	public function test_missing_required_column_is_reported(): void {
		$csv = "Camp,Venue,Week start,Week end,Price\n"
			. "Lakeside Camp,Hall A,2027-04-05,2027-04-09,450\n";
		$result = (new CampScheduleSheet())->import_csv($csv, new MemoryCampScheduleStore(), true, '2027-01-15 10:00:00');

		$this->assertFalse($result['ok']);
		$this->assertSame(1, $result['errors'][0]['row']);
		$this->assertStringContainsString('capacity', $result['errors'][0]['message']);
	}

	public function test_reimport_updates_instead_of_duplicating(): void {
		$store = new MemoryCampScheduleStore();
		$sheet = new CampScheduleSheet();
		$first = "Camp,Venue,Week start,Week end,Capacity,Price\n"
			. "Lakeside Camp,Hall  A,2027-04-05,2027-04-09,12,450\n";
		$second = "Camp,Venue,Week start,Week end,Capacity,Price\n"
			. "Lakeside Camp,hall a,2027-04-05,2027-04-09,15,475\n";

		$sheet->import_csv($first, $store, false, '2027-01-15 10:00:00');
		$result = $sheet->import_csv($second, $store, false, '2027-02-01 10:00:00');

		$this->assertSame(0, $result['inserted']);
		$this->assertSame(1, $result['updated']);
		$rows = $store->all();
		$this->assertCount(1, $rows);
		$this->assertSame(15, $rows[0]['capacity']);
		$this->assertSame(475.0, $rows[0]['price']);
		$this->assertSame('2027-02-01 10:00:00', $rows[0]['imported_at']);
	}

	public function test_dry_run_does_not_write(): void {
		$csv = "Camp,Venue,Week start,Week end,Capacity,Price\n"
			. "Lakeside Camp,Hall A,2027-04-05,2027-04-09,12,450\n";
		$store = new MemoryCampScheduleStore();
		$result = (new CampScheduleSheet())->import_csv($csv, $store, true, '2027-01-15 10:00:00');

		$this->assertTrue($result['ok']);
		$this->assertTrue($result['dry_run']);
		$this->assertCount(1, $result['rows']);
		$this->assertSame([], $store->all());
	}

	public function test_xlsx_import_when_reader_is_available(): void {
		if (!CampScheduleSheet::xlsx_supported() || !class_exists('\\PhpOffice\\PhpSpreadsheet\\Spreadsheet')) {
			$this->markTestSkipped('PhpSpreadsheet XLSX reader is not available.');
		}

		$spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
		$sheet = $spreadsheet->getActiveSheet();
		$sheet->fromArray(
			[
				['Camp', 'Venue', 'Week start', 'Week end', 'Capacity', 'Price'],
				['Lakeside Camp', 'Hall A', '2027-04-05', '2027-04-09', 12, 450],
			],
			null,
			'A1'
		);
		$path = sys_get_temp_dir() . '/rr-2027-cc-' . uniqid('', true) . '.xlsx';
		$this->temp_files[] = $path;
		$writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
		$writer->save($path);

		$store = new MemoryCampScheduleStore();
		$result = (new CampScheduleSheet())->import_xlsx($path, $store, false, '2027-01-15 10:00:00');
		$this->assertTrue($result['ok'], json_encode($result['errors']));
		$this->assertCount(1, $store->all());
		$this->assertSame(12, $store->all()[0]['capacity']);
	}

	public function test_schema_sql_uses_camp_venue_week_unique_key_and_does_not_alter_rosters(): void {
		$sql = WpdbCampScheduleStore::schema_sql('wp_', 'DEFAULT CHARSET=utf8mb4');
		$this->assertStringContainsString('CREATE TABLE wp_intersoccer_camp_schedule', $sql);
		$this->assertStringContainsString('UNIQUE KEY camp_venue_week (camp_slug,venue,week_start)', $sql);
		$this->assertStringContainsString('alert_threshold', $sql);
		$this->assertStringContainsString('imported_at', $sql);
		$this->assertStringNotContainsString('intersoccer_rosters', $sql);
		$this->assertStringNotContainsString('ALTER TABLE', $sql);
	}

	public function test_maybe_install_does_not_record_schema_version_when_install_cannot_run(): void {
		$GLOBALS['intersoccer_test_option_store'] = [];
		global $wpdb;
		$previous = $wpdb;
		$wpdb = null;
		WpdbCampScheduleStore::maybe_install();
		$this->assertFalse(WpdbCampScheduleStore::install());
		$this->assertArrayNotHasKey(WpdbCampScheduleStore::SCHEMA_OPTION, $GLOBALS['intersoccer_test_option_store']);
		$wpdb = $previous;
	}

	public function test_maybe_install_does_not_record_schema_version_when_the_table_was_not_created(): void {
		$GLOBALS['intersoccer_test_option_store'] = [];
		WpdbCampScheduleStore::maybe_install();
		$this->assertFalse(WpdbCampScheduleStore::install());
		$this->assertArrayNotHasKey(WpdbCampScheduleStore::SCHEMA_OPTION, $GLOBALS['intersoccer_test_option_store']);
	}

	public function test_wpdb_insert_sql_stores_null_threshold_without_a_quoted_null(): void {
		$store = new WpdbCampScheduleStore();
		$built = $store->insert_sql(
			[
				'venue' => 'Hall A',
				'region' => 'Geneva',
				'camp_name' => 'Lakeside Camp',
				'camp_slug' => 'lakeside-camp',
				'week_start' => '2027-04-05',
				'week_end' => '2027-04-09',
				'capacity' => 12,
				'price' => 450,
				'alert_threshold' => null,
				'imported_at' => '2027-01-15 10:00:00',
			]
		);
		$this->assertStringContainsString('NULL', $built['sql']);
		$this->assertStringNotContainsString('%f, %s)', str_replace("\n", ' ', $built['sql']));
	}
}
