<?php
/**
 * Excel export of the weekly camp occupancy report.
 *
 * This internal file may include venue and camp names. It does not include
 * child or parent personal data.
 *
 * @package InterSoccer\ReportsRosters\Commercial
 */

namespace InterSoccer\ReportsRosters\Commercial;

defined('ABSPATH') or die('No script kiddies please!');

class CampOccupancyExcel {
	/**
	 * @return string[]
	 */
	public static function headers() {
		return [
			__('Year', 'intersoccer-reports-rosters'),
			__('Week start', 'intersoccer-reports-rosters'),
			__('Week end', 'intersoccer-reports-rosters'),
			__('Camp', 'intersoccer-reports-rosters'),
			__('Venue', 'intersoccer-reports-rosters'),
			__('Region', 'intersoccer-reports-rosters'),
			__('Booked', 'intersoccer-reports-rosters'),
			__('Capacity', 'intersoccer-reports-rosters'),
			__('Occupancy %', 'intersoccer-reports-rosters'),
			__('Remaining seats', 'intersoccer-reports-rosters'),
			__('Sheet price', 'intersoccer-reports-rosters'),
			__('Estimated revenue', 'intersoccer-reports-rosters'),
			__('Actual revenue', 'intersoccer-reports-rosters'),
			__('Alert level', 'intersoccer-reports-rosters'),
		];
	}

	/**
	 * @param array<string,mixed> $row
	 * @return array<int,string|int|float>
	 */
	public static function export_row(array $row) {
		$occupancy = array_key_exists('occupancy_pct', $row) && $row['occupancy_pct'] !== null
			? $row['occupancy_pct']
			: '';

		return [
			isset($row['year']) ? (int) $row['year'] : '',
			isset($row['week_start']) ? (string) $row['week_start'] : '',
			isset($row['week_end']) ? (string) $row['week_end'] : '',
			isset($row['camp_name']) ? (string) $row['camp_name'] : '',
			isset($row['venue']) ? (string) $row['venue'] : '',
			isset($row['region']) ? (string) $row['region'] : '',
			isset($row['booked_count']) ? (int) $row['booked_count'] : 0,
			isset($row['capacity']) ? (int) $row['capacity'] : 0,
			$occupancy,
			isset($row['remaining_seats']) ? (int) $row['remaining_seats'] : 0,
			isset($row['sheet_price']) ? (float) $row['sheet_price'] : 0,
			isset($row['estimated_revenue']) ? (float) $row['estimated_revenue'] : 0,
			isset($row['actual_revenue']) ? (float) $row['actual_revenue'] : 0,
			isset($row['alert_level']) ? (string) $row['alert_level'] : '',
		];
	}

	/**
	 * @return bool
	 */
	public static function available() {
		return class_exists('\\PhpOffice\\PhpSpreadsheet\\Spreadsheet')
			&& class_exists('\\PhpOffice\\PhpSpreadsheet\\Writer\\Xlsx');
	}

	/**
	 * @param array<int,array<string,mixed>> $rows
	 * @return string Binary xlsx content.
	 */
	public function build_binary(array $rows) {
		$autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
		if (is_readable($autoload)) {
			require_once $autoload;
		}
		if (!self::available()) {
			throw new \RuntimeException('Excel export is unavailable.');
		}

		$spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
		$sheet = $spreadsheet->getActiveSheet();
		$sheet->setTitle(__('Camp occupancy', 'intersoccer-reports-rosters'));
		$headers = self::headers();
		$sheet->fromArray($headers, null, 'A1');
		$last_col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($headers));
		$sheet->getStyle('A1:' . $last_col . '1')->getFont()->setBold(true);

		$row_index = 2;
		foreach ($rows as $row) {
			if (!is_array($row)) {
				continue;
			}
			$sheet->fromArray(self::export_row($row), null, 'A' . $row_index);
			$row_index++;
		}
		for ($column = 1; $column <= count($headers); $column++) {
			$letter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($column);
			$sheet->getColumnDimension($letter)->setAutoSize(true);
		}

		$writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
		$tmp = sys_get_temp_dir() . '/rr-2027-cc-' . uniqid('', true) . '.xlsx';
		$writer->save($tmp);
		$binary = is_readable($tmp) ? file_get_contents($tmp) : false;
		if (is_file($tmp)) {
			unlink($tmp);
		}
		if (!is_string($binary) || $binary === '') {
			throw new \RuntimeException('Excel export could not be built.');
		}

		return $binary;
	}
}
