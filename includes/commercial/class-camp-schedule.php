<?php
/**
 * Camp schedule sheet parsing, validation, and storage.
 *
 * Upsert key: camp slug + venue + week start.
 * Venue is trimmed and internal whitespace is collapsed. Matching is
 * case-insensitive. Camp slug is the lowercase camp name with non-alphanumeric
 * runs turned into hyphens. Re-importing the same key updates the row.
 *
 * @package InterSoccer\ReportsRosters\Commercial
 */

namespace InterSoccer\ReportsRosters\Commercial;

defined('ABSPATH') or die('No script kiddies please!');

interface CampScheduleStore {
	/**
	 * @param array<string,mixed> $row Normalized schedule row.
	 * @return string inserted|updated
	 */
	public function upsert(array $row);

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function all();
}

class MemoryCampScheduleStore implements CampScheduleStore {
	/** @var array<string,array<string,mixed>> */
	private $rows = [];

	/**
	 * @param array<string,mixed> $row
	 * @return string
	 */
	public function upsert(array $row) {
		$key = CampScheduleSheet::upsert_key($row['camp_slug'], $row['venue'], $row['week_start']);
		$action = isset($this->rows[$key]) ? 'updated' : 'inserted';
		$this->rows[$key] = $row;

		return $action;
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function all() {
		$rows = array_values($this->rows);
		usort(
			$rows,
			static function ($left, $right) {
				$start = strcmp((string) $left['week_start'], (string) $right['week_start']);
				if ($start !== 0) {
					return $start;
				}
				$venue = strcasecmp((string) $left['venue'], (string) $right['venue']);
				if ($venue !== 0) {
					return $venue;
				}

				return strcasecmp((string) $left['camp_name'], (string) $right['camp_name']);
			}
		);

		return $rows;
	}
}

class WpdbCampScheduleStore implements CampScheduleStore {
	const SCHEMA_VERSION = '1';
	const SCHEMA_OPTION = 'intersoccer_camp_schedule_schema_version';

	/**
	 * @return string
	 */
	public function table_name() {
		global $wpdb;

		return $wpdb->prefix . 'intersoccer_camp_schedule';
	}

	/**
	 * CREATE TABLE SQL for dbDelta.
	 *
	 * @param string $prefix  Table prefix.
	 * @param string $charset Charset clause.
	 * @return string
	 */
	public static function schema_sql($prefix, $charset) {
		$table = $prefix . 'intersoccer_camp_schedule';

		return "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  venue varchar(100) NOT NULL DEFAULT '',
  region varchar(100) NOT NULL DEFAULT '',
  camp_name varchar(191) NOT NULL DEFAULT '',
  camp_slug varchar(80) NOT NULL DEFAULT '',
  week_start date NOT NULL,
  week_end date NOT NULL,
  capacity int(10) unsigned NOT NULL DEFAULT 0,
  price decimal(10,2) NOT NULL DEFAULT 0.00,
  alert_threshold decimal(5,2) DEFAULT NULL,
  imported_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY camp_venue_week (camp_slug,venue,week_start),
  KEY week_start (week_start),
  KEY region (region)
) {$charset};";
	}

	/**
	 * Create the schedule table when the stored schema version is behind.
	 *
	 * @return void
	 */
	public static function maybe_install() {
		if ((string) get_option(self::SCHEMA_OPTION, '') === self::SCHEMA_VERSION) {
			return;
		}
		if (!self::install()) {
			return;
		}
		update_option(self::SCHEMA_OPTION, self::SCHEMA_VERSION);
	}

	/**
	 * Create the schedule table. Returns false when WordPress database helpers
	 * are not available, so the schema version is not recorded too early.
	 *
	 * @return bool
	 */
	public static function install() {
		global $wpdb;
		if (!isset($wpdb) || !is_object($wpdb)) {
			return false;
		}
		$upgrade = ABSPATH . 'wp-admin/includes/upgrade.php';
		if (is_readable($upgrade)) {
			require_once $upgrade;
		}
		if (!function_exists('dbDelta')) {
			return false;
		}
		$charset = method_exists($wpdb, 'get_charset_collate') ? $wpdb->get_charset_collate() : '';
		dbDelta(self::schema_sql($wpdb->prefix, $charset));
		if (!method_exists($wpdb, 'get_var')) {
			return true;
		}
		$table = $wpdb->prefix . 'intersoccer_camp_schedule';
		$like = method_exists($wpdb, 'esc_like') ? $wpdb->esc_like($table) : $table;
		$found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $like));

		return (string) $found === $table;
	}

	/**
	 * @param array<string,mixed> $row
	 * @return string
	 */
	public function upsert(array $row) {
		global $wpdb;
		$table = $this->table_name();
		$existing_id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE camp_slug = %s AND venue = %s AND week_start = %s LIMIT 1",
				$row['camp_slug'],
				$row['venue'],
				$row['week_start']
			)
		);
		$built = $existing_id
			? $this->update_sql($row, (int) $existing_id)
			: $this->insert_sql($row);
		$wpdb->query($wpdb->prepare($built['sql'], $built['args']));

		return $existing_id ? 'updated' : 'inserted';
	}

	/**
	 * @param array<string,mixed> $row
	 * @return array{sql:string,args:array<int,mixed>}
	 */
	public function insert_sql(array $row) {
		$table = $this->table_name();
		$threshold_sql = $row['alert_threshold'] === null ? 'NULL' : '%f';
		$sql = "INSERT INTO {$table} (venue, region, camp_name, camp_slug, week_start, week_end, capacity, price, alert_threshold, imported_at)
			VALUES (%s, %s, %s, %s, %s, %s, %d, %f, {$threshold_sql}, %s)";
		$args = [
			$row['venue'],
			$row['region'],
			$row['camp_name'],
			$row['camp_slug'],
			$row['week_start'],
			$row['week_end'],
			(int) $row['capacity'],
			(float) $row['price'],
		];
		if ($row['alert_threshold'] !== null) {
			$args[] = (float) $row['alert_threshold'];
		}
		$args[] = $row['imported_at'];

		return ['sql' => $sql, 'args' => $args];
	}

	/**
	 * @param array<string,mixed> $row
	 * @param int                 $id
	 * @return array{sql:string,args:array<int,mixed>}
	 */
	public function update_sql(array $row, $id) {
		$table = $this->table_name();
		$threshold_sql = $row['alert_threshold'] === null ? 'NULL' : '%f';
		$sql = "UPDATE {$table} SET region = %s, camp_name = %s, week_end = %s, capacity = %d, price = %f, alert_threshold = {$threshold_sql}, imported_at = %s WHERE id = %d";
		$args = [
			$row['region'],
			$row['camp_name'],
			$row['week_end'],
			(int) $row['capacity'],
			(float) $row['price'],
		];
		if ($row['alert_threshold'] !== null) {
			$args[] = (float) $row['alert_threshold'];
		}
		$args[] = $row['imported_at'];
		$args[] = (int) $id;

		return ['sql' => $sql, 'args' => $args];
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function all() {
		global $wpdb;
		$table = $this->table_name();
		$results = $wpdb->get_results(
			"SELECT venue, region, camp_name, camp_slug, week_start, week_end, capacity, price, alert_threshold, imported_at
			FROM {$table}
			ORDER BY week_start ASC, venue ASC, camp_name ASC",
			ARRAY_A
		);
		if (!is_array($results)) {
			return [];
		}
		$rows = [];
		foreach ($results as $result) {
			if (!is_array($result)) {
				continue;
			}
			$threshold = $result['alert_threshold'];
			$rows[] = [
				'venue' => (string) $result['venue'],
				'region' => (string) $result['region'],
				'camp_name' => (string) $result['camp_name'],
				'camp_slug' => (string) $result['camp_slug'],
				'week_start' => substr((string) $result['week_start'], 0, 10),
				'week_end' => substr((string) $result['week_end'], 0, 10),
				'capacity' => (int) $result['capacity'],
				'price' => (float) $result['price'],
				'alert_threshold' => ($threshold === null || $threshold === '') ? null : (float) $threshold,
				'imported_at' => (string) $result['imported_at'],
			];
		}

		return $rows;
	}
}

class CampScheduleSheet {
	/**
	 * @return string[]
	 */
	public static function required_fields() {
		return ['camp_name', 'venue', 'week_start', 'week_end', 'capacity', 'price'];
	}

	/**
	 * @param string $header Raw header cell.
	 * @return string
	 */
	public static function normalize_header($header) {
		$header = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header);
		$header = strtolower(trim($header));
		$header = str_replace(['-', ' '], '_', $header);
		$header = preg_replace('/_+/', '_', $header);

		return trim((string) $header, '_');
	}

	/**
	 * @param string $normalized Normalized header.
	 * @return string|null Canonical field name.
	 */
	public static function canonical_field($normalized) {
		$map = [
			'camp' => 'camp_name',
			'camp_name' => 'camp_name',
			'campname' => 'camp_name',
			'name' => 'camp_name',
			'venue' => 'venue',
			'location' => 'venue',
			'region' => 'region',
			'canton' => 'region',
			'canton_region' => 'region',
			'week_start' => 'week_start',
			'start_date' => 'week_start',
			'start' => 'week_start',
			'week_end' => 'week_end',
			'end_date' => 'week_end',
			'end' => 'week_end',
			'capacity' => 'capacity',
			'places' => 'capacity',
			'seats' => 'capacity',
			'price' => 'price',
			'sheet_price' => 'price',
			'alert_threshold' => 'alert_threshold',
			'threshold' => 'alert_threshold',
			'alert' => 'alert_threshold',
		];

		return isset($map[$normalized]) ? $map[$normalized] : null;
	}

	/**
	 * @param string $name Camp name.
	 * @return string
	 */
	public static function slugify($name) {
		$name = strtolower(trim((string) $name));
		$name = preg_replace('/[^a-z0-9]+/', '-', $name);

		return trim((string) $name, '-');
	}

	/**
	 * @param string $venue Venue label.
	 * @return string
	 */
	public static function normalize_venue($venue) {
		$venue = trim((string) $venue);
		$venue = preg_replace('/\s+/', ' ', $venue);

		return (string) $venue;
	}

	/**
	 * Stable upsert key: camp slug, venue, week start.
	 *
	 * @param string $camp_slug
	 * @param string $venue
	 * @param string $week_start
	 * @return string
	 */
	public static function upsert_key($camp_slug, $venue, $week_start) {
		return strtolower((string) $camp_slug) . '|' . strtolower(self::normalize_venue($venue)) . '|' . (string) $week_start;
	}

	/**
	 * @return bool
	 */
	public static function xlsx_supported() {
		return class_exists('\\PhpOffice\\PhpSpreadsheet\\IOFactory')
			&& class_exists('\\PhpOffice\\PhpSpreadsheet\\Reader\\Xlsx');
	}

	/**
	 * Parse CSV text into a matrix of cells. First non-empty row is the header.
	 *
	 * @param string $csv CSV text.
	 * @return array{matrix:array<int,array<int,string>>,row_numbers:array<int,int>,error:string}
	 */
	public function parse_csv($csv) {
		$csv = (string) $csv;
		$csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv);
		$first_line = strtok($csv, "\r\n");
		if ($first_line === false) {
			$first_line = '';
		}
		$delimiter = substr_count($first_line, ';') > substr_count($first_line, ',') ? ';' : ',';

		$handle = fopen('php://temp', 'r+');
		if ($handle === false) {
			return ['matrix' => [], 'row_numbers' => [], 'error' => __('Could not read the CSV text.', 'intersoccer-reports-rosters')];
		}
		fwrite($handle, $csv);
		rewind($handle);

		$matrix = [];
		$row_numbers = [];
		$line = 0;
		while (($row = fgetcsv($handle, 1048576, $delimiter)) !== false) {
			$line++;
			if ($row === [null] || $this->row_is_empty($row)) {
				continue;
			}
			$cells = [];
			foreach ($row as $cell) {
				$cells[] = $cell === null ? '' : (string) $cell;
			}
			$matrix[] = $cells;
			$row_numbers[] = $line;
		}
		fclose($handle);

		if ($matrix === []) {
			return ['matrix' => [], 'row_numbers' => [], 'error' => __('The sheet is empty.', 'intersoccer-reports-rosters')];
		}

		return ['matrix' => $matrix, 'row_numbers' => $row_numbers, 'error' => ''];
	}

	/**
	 * Read the first worksheet of an XLSX file into a matrix.
	 *
	 * @param string $path Filesystem path.
	 * @return array{matrix:array<int,array<int,string>>,row_numbers:array<int,int>,error:string}
	 */
	public function parse_xlsx($path) {
		if (!self::xlsx_supported()) {
			return [
				'matrix' => [],
				'row_numbers' => [],
				'error' => __('XLSX import is unavailable. Use a CSV file.', 'intersoccer-reports-rosters'),
			];
		}
		try {
			$spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
			$sheet = $spreadsheet->getActiveSheet();
			$raw = $sheet->toArray(null, true, false, false);
		} catch (\Throwable $e) {
			return ['matrix' => [], 'row_numbers' => [], 'error' => __('The XLSX file could not be read.', 'intersoccer-reports-rosters')];
		}

		$matrix = [];
		$row_numbers = [];
		foreach ($raw as $index => $row) {
			if (!is_array($row) || $this->row_is_empty($row)) {
				continue;
			}
			$cells = [];
			foreach ($row as $cell) {
				$cells[] = $this->cell_to_string($cell);
			}
			$matrix[] = $cells;
			$row_numbers[] = ((int) $index) + 1;
		}
		if ($matrix === []) {
			return ['matrix' => [], 'row_numbers' => [], 'error' => __('The sheet is empty.', 'intersoccer-reports-rosters')];
		}

		return ['matrix' => $matrix, 'row_numbers' => $row_numbers, 'error' => ''];
	}

	/**
	 * Validate a matrix. Row numbers follow the source sheet, with the header as row 1 when it is the first row.
	 *
	 * @param array<int,array<int,string>> $matrix
	 * @param array<int,int>               $row_numbers
	 * @return array{rows:array<int,array<string,mixed>>,errors:array<int,array{row:int,message:string}>,warnings:array<int,array{row:int,message:string}>}
	 */
	public function validate_matrix(array $matrix, array $row_numbers) {
		$errors = [];
		$warnings = [];
		$rows = [];
		if ($matrix === []) {
			return [
				'rows' => [],
				'errors' => [['row' => 1, 'message' => __('The sheet is empty.', 'intersoccer-reports-rosters')]],
				'warnings' => [],
			];
		}

		$header_row_number = isset($row_numbers[0]) ? (int) $row_numbers[0] : 1;
		$columns = [];
		foreach ($matrix[0] as $index => $header) {
			$field = self::canonical_field(self::normalize_header($header));
			if ($field !== null && !isset($columns[$field])) {
				$columns[$field] = (int) $index;
			}
		}
		foreach (self::required_fields() as $field) {
			if (!isset($columns[$field])) {
				$errors[] = [
					'row' => $header_row_number,
					'message' => sprintf(
						/* translators: %s: required column field name */
						__('Missing required column: %s.', 'intersoccer-reports-rosters'),
						$field
					),
				];
			}
		}
		if ($errors !== []) {
			return ['rows' => [], 'errors' => $errors, 'warnings' => []];
		}

		$seen = [];
		$count = count($matrix);
		for ($i = 1; $i < $count; $i++) {
			$row_number = isset($row_numbers[$i]) ? (int) $row_numbers[$i] : ($i + 1);
			$raw = $matrix[$i];
			$parsed = $this->validate_row($raw, $columns, $row_number);
			if ($parsed['errors'] !== []) {
				foreach ($parsed['errors'] as $error) {
					$errors[] = $error;
				}
				continue;
			}
			$key = self::upsert_key($parsed['row']['camp_slug'], $parsed['row']['venue'], $parsed['row']['week_start']);
			if (isset($seen[$key])) {
				$warnings[] = [
					'row' => $row_number,
					'message' => __('This row replaces an earlier row with the same camp, venue, and week start.', 'intersoccer-reports-rosters'),
				];
			}
			$seen[$key] = $parsed['row'];
		}

		foreach ($seen as $row) {
			$rows[] = $row;
		}

		return ['rows' => $rows, 'errors' => $errors, 'warnings' => $warnings];
	}

	/**
	 * Import CSV text. Any validation error leaves the store unchanged.
	 *
	 * @param string            $csv
	 * @param CampScheduleStore $store
	 * @param bool              $dry_run
	 * @param string            $imported_at
	 * @return array<string,mixed>
	 */
	public function import_csv($csv, CampScheduleStore $store, $dry_run, $imported_at) {
		$parsed = $this->parse_csv($csv);
		if ($parsed['error'] !== '') {
			return $this->failed_import($parsed['error']);
		}

		return $this->import_matrix($parsed['matrix'], $parsed['row_numbers'], $store, $dry_run, $imported_at);
	}

	/**
	 * Import an XLSX file. Any validation error leaves the store unchanged.
	 *
	 * @param string            $path
	 * @param CampScheduleStore $store
	 * @param bool              $dry_run
	 * @param string            $imported_at
	 * @return array<string,mixed>
	 */
	public function import_xlsx($path, CampScheduleStore $store, $dry_run, $imported_at) {
		$parsed = $this->parse_xlsx($path);
		if ($parsed['error'] !== '') {
			return $this->failed_import($parsed['error']);
		}

		return $this->import_matrix($parsed['matrix'], $parsed['row_numbers'], $store, $dry_run, $imported_at);
	}

	/**
	 * @param array<int,array<int,string>> $matrix
	 * @param array<int,int>               $row_numbers
	 * @param CampScheduleStore            $store
	 * @param bool                         $dry_run
	 * @param string                       $imported_at
	 * @return array<string,mixed>
	 */
	public function import_matrix(array $matrix, array $row_numbers, CampScheduleStore $store, $dry_run, $imported_at) {
		$validated = $this->validate_matrix($matrix, $row_numbers);
		$result = [
			'ok' => $validated['errors'] === [],
			'dry_run' => (bool) $dry_run,
			'rows' => $validated['rows'],
			'errors' => $validated['errors'],
			'warnings' => $validated['warnings'],
			'inserted' => 0,
			'updated' => 0,
		];
		if ($validated['errors'] !== [] || $dry_run) {
			return $result;
		}

		foreach ($validated['rows'] as $row) {
			$row['imported_at'] = (string) $imported_at;
			$action = $store->upsert($row);
			if ($action === 'updated') {
				$result['updated']++;
			} else {
				$result['inserted']++;
			}
		}

		return $result;
	}

	/**
	 * @param string $message
	 * @return array<string,mixed>
	 */
	private function failed_import($message) {
		return [
			'ok' => false,
			'dry_run' => true,
			'rows' => [],
			'errors' => [['row' => 1, 'message' => (string) $message]],
			'warnings' => [],
			'inserted' => 0,
			'updated' => 0,
		];
	}

	/**
	 * @param array<int,mixed>     $raw
	 * @param array<string,int>    $columns
	 * @param int                  $row_number
	 * @return array{row:array<string,mixed>,errors:array<int,array{row:int,message:string}>}
	 */
	private function validate_row(array $raw, array $columns, $row_number) {
		$errors = [];
		$camp_name = $this->cell($raw, $columns, 'camp_name');
		$venue = self::normalize_venue($this->cell($raw, $columns, 'venue'));
		$region = trim($this->cell($raw, $columns, 'region'));
		$week_start_raw = $this->cell($raw, $columns, 'week_start');
		$week_end_raw = $this->cell($raw, $columns, 'week_end');
		$capacity_raw = $this->cell($raw, $columns, 'capacity');
		$price_raw = $this->cell($raw, $columns, 'price');
		$threshold_raw = $this->cell($raw, $columns, 'alert_threshold');

		if ($camp_name === '') {
			$errors[] = ['row' => $row_number, 'message' => __('Camp name is required.', 'intersoccer-reports-rosters')];
		}
		if ($venue === '') {
			$errors[] = ['row' => $row_number, 'message' => __('Venue is required.', 'intersoccer-reports-rosters')];
		}

		$week_start = $this->parse_date($week_start_raw);
		$week_end = $this->parse_date($week_end_raw);
		if ($week_start === null) {
			$errors[] = ['row' => $row_number, 'message' => __('Week start is not a valid date.', 'intersoccer-reports-rosters')];
		}
		if ($week_end === null) {
			$errors[] = ['row' => $row_number, 'message' => __('Week end is not a valid date.', 'intersoccer-reports-rosters')];
		}
		if ($week_start !== null && $week_end !== null && $week_end < $week_start) {
			$errors[] = ['row' => $row_number, 'message' => __('Week end is before week start.', 'intersoccer-reports-rosters')];
		}

		$capacity = null;
		if (!preg_match('/^\d+$/', $capacity_raw)) {
			$errors[] = ['row' => $row_number, 'message' => __('Capacity must be a non-negative integer.', 'intersoccer-reports-rosters')];
		} else {
			$capacity = (int) $capacity_raw;
		}

		$price = $this->parse_non_negative_number($price_raw);
		if ($price === null) {
			$errors[] = ['row' => $row_number, 'message' => __('Price must be a non-negative number.', 'intersoccer-reports-rosters')];
		}

		$threshold = null;
		if ($threshold_raw !== '') {
			$threshold_text = $threshold_raw;
			if (substr($threshold_text, -1) === '%') {
				$threshold_text = trim(substr($threshold_text, 0, -1));
			}
			$threshold_number = $this->parse_non_negative_number($threshold_text);
			if ($threshold_number === null || $threshold_number > 100) {
				$errors[] = ['row' => $row_number, 'message' => __('Alert threshold must be between 0 and 100.', 'intersoccer-reports-rosters')];
			} else {
				$threshold = $threshold_number;
			}
		}

		if ($errors !== []) {
			return ['row' => [], 'errors' => $errors];
		}

		$camp_name = trim($camp_name);

		return [
			'row' => [
				'venue' => $venue,
				'region' => $region,
				'camp_name' => $camp_name,
				'camp_slug' => self::slugify($camp_name),
				'week_start' => $week_start,
				'week_end' => $week_end,
				'capacity' => $capacity,
				'price' => $price,
				'alert_threshold' => $threshold,
				'imported_at' => '',
			],
			'errors' => [],
		];
	}

	/**
	 * @param array<int,mixed>  $raw
	 * @param array<string,int> $columns
	 * @param string            $field
	 * @return string
	 */
	private function cell(array $raw, array $columns, $field) {
		if (!isset($columns[$field])) {
			return '';
		}
		$index = $columns[$field];
		if (!array_key_exists($index, $raw) || $raw[$index] === null) {
			return '';
		}

		return trim((string) $raw[$index]);
	}

	/**
	 * @param mixed $cell
	 * @return string
	 */
	private function cell_to_string($cell) {
		if ($cell instanceof \DateTimeInterface) {
			return $cell->format('Y-m-d');
		}
		if ($cell === null) {
			return '';
		}

		return trim((string) $cell);
	}

	/**
	 * @param array<int,mixed> $row
	 * @return bool
	 */
	private function row_is_empty(array $row) {
		foreach ($row as $cell) {
			if ($cell !== null && trim((string) $cell) !== '') {
				return false;
			}
		}

		return true;
	}

	/**
	 * Accept Y-m-d, d/m/Y, d.m.Y, and Excel serial dates.
	 *
	 * @param string $raw
	 * @return string|null
	 */
	public function parse_date($raw) {
		$raw = trim((string) $raw);
		if ($raw === '') {
			return null;
		}
		if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
			return $this->valid_date($raw) ? $raw : null;
		}
		if (preg_match('/^(\d{1,2})[.\/](\d{1,2})[.\/](\d{4})$/', $raw, $match)) {
			$iso = sprintf('%04d-%02d-%02d', (int) $match[3], (int) $match[2], (int) $match[1]);
			return $this->valid_date($iso) ? $iso : null;
		}
		if (is_numeric($raw) && (float) $raw > 20000 && (float) $raw < 80000) {
			$unix = ((int) $raw - 25569) * 86400;
			$iso = gmdate('Y-m-d', $unix);
			return $this->valid_date($iso) ? $iso : null;
		}

		return null;
	}

	/**
	 * @param string $iso
	 * @return bool
	 */
	private function valid_date($iso) {
		$date = \DateTimeImmutable::createFromFormat('!Y-m-d', $iso);

		return $date instanceof \DateTimeImmutable && $date->format('Y-m-d') === $iso;
	}

	/**
	 * @param string $raw
	 * @return float|null
	 */
	private function parse_non_negative_number($raw) {
		$raw = trim((string) $raw);
		$raw = str_replace(["'", ' '], '', $raw);
		if (strpos($raw, ',') !== false && strpos($raw, '.') === false) {
			$raw = str_replace(',', '.', $raw);
		}
		if ($raw === '' || !is_numeric($raw)) {
			return null;
		}
		$number = (float) $raw;
		if ($number < 0) {
			return null;
		}

		return round($number, 2);
	}
}
