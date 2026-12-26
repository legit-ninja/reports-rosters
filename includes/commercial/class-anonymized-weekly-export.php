<?php
/**
 * Separate anonymized weekly summary export.
 *
 * Output rows are built only from the allowlist. The guard then scans the
 * finished rows and the serialized file and refuses to produce a body if a
 * forbidden key, a personal-data pattern, or a text value that is not on
 * the allowed list is present.
 *
 * Age-group rows share the camp week capacity, occupancy, remaining seats, and
 * alert level. Booking count and revenue on those rows are for that age group.
 *
 * @package InterSoccer\ReportsRosters\Commercial
 */

namespace InterSoccer\ReportsRosters\Commercial;

defined('ABSPATH') or die('No script kiddies please!');

class AnonymizedWeeklyExport {
	/**
	 * Known text values collected for this export run.
	 *
	 * @var array<string,array<string,bool>>|null
	 */
	private $known_values = null;

	/**
	 * Column headers for the anonymized weekly export.
	 *
	 * These values are stable English machine keys for external analysis.
	 * They stay English and are not translated.
	 *
	 * @return string[]
	 */
	public static function allowed_keys() {
		return [
			'year',
			'week_start',
			'week_end',
			'season',
			'activity_type',
			'region',
			'venue',
			'age_group',
			'booking_count',
			'capacity',
			'occupancy_pct',
			'remaining_seats',
			'gross_revenue',
			'discount_total',
			'net_revenue',
			'coupon_redemptions',
			'alert_level',
		];
	}

	/**
	 * @return string[]
	 */
	public static function forbidden_keys() {
		return [
			'child_name',
			'player_name',
			'first_name',
			'last_name',
			'player_first_name',
			'player_last_name',
			'dob',
			'player_dob',
			'date_of_birth',
			'birth_date',
			'parent_name',
			'parent_first_name',
			'parent_last_name',
			'parent_email',
			'booker_email',
			'email',
			'phone',
			'parent_phone',
			'booker_phone',
			'emergency_phone',
			'emergency_contact',
			'address',
			'billing_address',
			'medical',
			'medical_conditions',
			'player_medical',
			'allergy',
			'dietary',
			'dietary_needs',
			'player_dietary',
			'order_id',
			'customer_id',
			'order_item_id',
			'user_id',
			'notes',
			'player_id',
			'avs_number',
		];
	}

	/**
	 * Fixed activity types written by this export.
	 *
	 * @return string[]
	 */
	public static function allowed_activity_types() {
		return ['Camp'];
	}

	/**
	 * Alert levels produced by CampOccupancyCalculator::classify().
	 *
	 * @return string[]
	 */
	public static function allowed_alert_levels() {
		return [
			'critical',
			'warning',
			'ok',
			'not_yet',
			'past',
			'over_capacity',
			'capacity_unset',
		];
	}

	/**
	 * Replace the known-value lists. Tests use this to supply synthetic terms.
	 *
	 * @param array<string,array<int,string>> $values Column => allowed values.
	 * @return void
	 */
	public function set_known_values(array $values) {
		$this->known_values = $this->index_known_values($values);
	}

	/**
	 * Build aggregated weekly rows. Personal fields on the source records are not copied.
	 *
	 * @param array<int,array<string,mixed>> $schedule_rows
	 * @param array<int,array<string,mixed>> $roster_rows
	 * @param array<string,mixed>            $settings
	 * @param string                         $as_of
	 * @return array<int,array<string,mixed>>
	 */
	public function build_rows(array $schedule_rows, array $roster_rows, array $settings, $as_of) {
		$this->remember_schedule_values($schedule_rows);
		$calculator = new CampOccupancyCalculator();
		$week_rows = $calculator->calculate($schedule_rows, $roster_rows, $settings, $as_of);
		$week_index = [];
		foreach ($week_rows as $week) {
			$week_index[$this->week_key($week)] = $week;
		}

		$output = [];
		foreach ($schedule_rows as $schedule) {
			if (!is_array($schedule)) {
				continue;
			}
			$week_key = $this->week_key($schedule);
			$week = isset($week_index[$week_key]) ? $week_index[$week_key] : null;
			if (!is_array($week)) {
				continue;
			}
			$matched = [];
			foreach ($roster_rows as $roster) {
				if (is_array($roster) && $calculator->matches($schedule, $roster)) {
					$matched[] = $roster;
				}
			}
			if ($matched === []) {
				$output[] = $this->aggregate_row($week, '', []);
				continue;
			}
			$groups = [];
			foreach ($matched as $roster) {
				$age = trim((string) (isset($roster['age_group']) ? $roster['age_group'] : ''));
				if (!isset($groups[$age])) {
					$groups[$age] = [];
				}
				$groups[$age][] = $roster;
			}
			ksort($groups);
			foreach ($groups as $age => $group) {
				$output[] = $this->aggregate_row($week, (string) $age, $group);
			}
		}

		return $this->guard_rows($output);
	}

	/**
	 * Keep only allowlisted keys. Extra keys are dropped.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @return array<int,array<string,mixed>>
	 */
	public function guard_rows(array $rows) {
		$safe = [];
		foreach ($rows as $row) {
			if (!is_array($row)) {
				throw new \RuntimeException('Export refused: a row was not a list of fields.');
			}
			$safe[] = $this->allowlist_row($row);
		}
		$this->scan_rows($safe);

		return $safe;
	}

	/**
	 * @param array<int,array<string,mixed>> $rows
	 * @return string
	 */
	public function to_csv(array $rows) {
		$safe = $this->guard_rows($rows);
		$handle = fopen('php://temp', 'r+');
		if ($handle === false) {
			throw new \RuntimeException('Export refused: the file could not be built.');
		}
		fputcsv($handle, self::allowed_keys());
		foreach ($safe as $row) {
			$line = [];
			foreach (self::allowed_keys() as $key) {
				$value = array_key_exists($key, $row) ? $row[$key] : '';
				$line[] = $value === null ? '' : $value;
			}
			fputcsv($handle, $line);
		}
		rewind($handle);
		$csv = stream_get_contents($handle);
		fclose($handle);
		if (!is_string($csv)) {
			throw new \RuntimeException('Export refused: the file could not be built.');
		}
		$this->scan_serialized($csv);

		return $csv;
	}

	/**
	 * @param array<int,array<string,mixed>> $rows
	 * @return string
	 */
	public function to_json(array $rows) {
		$safe = $this->guard_rows($rows);
		$json = json_encode($safe);
		if (!is_string($json)) {
			throw new \RuntimeException('Export refused: the file could not be built.');
		}
		$this->scan_serialized($json);

		return $json;
	}

	/**
	 * Build a download body, or an empty body when the guard refuses.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @param string                         $format csv|json
	 * @return array{ok:bool,body:string,message:string}
	 */
	public function download_body(array $rows, $format = 'csv') {
		try {
			$body = $format === 'json' ? $this->to_json($rows) : $this->to_csv($rows);
			return ['ok' => true, 'body' => $body, 'message' => ''];
		} catch (\RuntimeException $e) {
			return ['ok' => false, 'body' => '', 'message' => $e->getMessage()];
		}
	}

	/**
	 * @param array<string,mixed>            $week
	 * @param string                         $age_group
	 * @param array<int,array<string,mixed>> $group
	 * @return array<string,mixed>
	 */
	private function aggregate_row(array $week, $age_group, array $group) {
		$gross = 0.0;
		$discount = 0.0;
		$net = 0.0;
		$coupons = 0;
		foreach ($group as $roster) {
			$gross += is_numeric(isset($roster['base_price']) ? $roster['base_price'] : null) ? (float) $roster['base_price'] : 0.0;
			$discount += is_numeric(isset($roster['discount_amount']) ? $roster['discount_amount'] : null) ? (float) $roster['discount_amount'] : 0.0;
			$net += is_numeric(isset($roster['final_price']) ? $roster['final_price'] : null) ? (float) $roster['final_price'] : 0.0;
			$codes = trim((string) (isset($roster['discount_codes']) ? $roster['discount_codes'] : ''));
			if ($codes !== '' && strcasecmp($codes, 'N/A') !== 0) {
				$coupons++;
			}
		}

		return [
			'year' => isset($week['year']) ? (int) $week['year'] : 0,
			'week_start' => isset($week['week_start']) ? (string) $week['week_start'] : '',
			'week_end' => isset($week['week_end']) ? (string) $week['week_end'] : '',
			'season' => isset($week['season']) ? (string) $week['season'] : '',
			'activity_type' => isset($week['activity_type']) ? (string) $week['activity_type'] : 'Camp',
			'region' => isset($week['region']) ? (string) $week['region'] : '',
			'venue' => isset($week['venue']) ? (string) $week['venue'] : '',
			'age_group' => (string) $age_group,
			'booking_count' => count($group),
			'capacity' => isset($week['capacity']) ? (int) $week['capacity'] : 0,
			'occupancy_pct' => array_key_exists('occupancy_pct', $week) ? $week['occupancy_pct'] : null,
			'remaining_seats' => isset($week['remaining_seats']) ? (int) $week['remaining_seats'] : 0,
			'gross_revenue' => round($gross, 2),
			'discount_total' => round($discount, 2),
			'net_revenue' => round($net, 2),
			'coupon_redemptions' => $coupons,
			'alert_level' => isset($week['alert_level']) ? (string) $week['alert_level'] : '',
		];
	}

	/**
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	private function allowlist_row(array $row) {
		$allowed = array_flip(self::allowed_keys());
		$out = [];
		foreach (self::allowed_keys() as $key) {
			if (array_key_exists($key, $row)) {
				$out[$key] = $row[$key];
			} else {
				$out[$key] = '';
			}
		}
		unset($allowed);

		return $out;
	}

	/**
	 * @param array<int,array<string,mixed>> $rows
	 * @return void
	 */
	private function scan_rows(array $rows) {
		foreach ($rows as $row) {
			foreach ($row as $key => $value) {
				$key_l = strtolower((string) $key);
				if (!in_array((string) $key, self::allowed_keys(), true)) {
					throw new \RuntimeException('Export refused: a column is not on the allowlist.');
				}
				if (in_array($key_l, self::forbidden_keys(), true)) {
					throw new \RuntimeException('Export refused: a forbidden column was present.');
				}
				$this->assert_value_safe((string) $key, $value);
			}
		}
	}

	/**
	 * @param string $payload
	 * @return void
	 */
	private function scan_serialized($payload) {
		$payload = (string) $payload;
		foreach (self::forbidden_keys() as $key) {
			$quoted = preg_quote($key, '/');
			if (preg_match('/(^|[,\n\r{\[])"?' . $quoted . '"?\s*[:,\n]/i', $payload)) {
				throw new \RuntimeException('Export refused: a forbidden column was present.');
			}
		}
		if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $payload)) {
			throw new \RuntimeException('Export refused: an email-like value was present.');
		}
		// ISO week dates are allowed. Strip them before the phone scan so
		// 2027-04-05 is not treated as a grouped phone number.
		$phone_scan = preg_replace('/\b\d{4}-\d{2}-\d{2}\b/', ' ', $payload);
		if (!is_string($phone_scan)) {
			$phone_scan = $payload;
		}
		if (preg_match('/(?:\+|00)[0-9][0-9\s().\-]{7,}/', $phone_scan)) {
			throw new \RuntimeException('Export refused: a phone-like value was present.');
		}
		if (preg_match('/(?<!\d)(?:\d{2,4}[\s.\-]){2,}\d{2,4}(?!\d)/', $phone_scan)) {
			throw new \RuntimeException('Export refused: a phone-like value was present.');
		}
	}

	/**
	 * @param string $key
	 * @param mixed  $value
	 * @return void
	 */
	private function assert_value_safe($key, $value) {
		if (is_array($value) || is_object($value)) {
			throw new \RuntimeException('Export refused: a nested value was present.');
		}
		$this->assert_column_rule($key, $value);
		if ($value === null || $value === '') {
			return;
		}
		$string = (string) $value;
		if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $string)) {
			throw new \RuntimeException('Export refused: an email-like value was present.');
		}
		if ($this->is_phone_like($string)) {
			throw new \RuntimeException('Export refused: a phone-like value was present.');
		}
		if (!in_array($key, ['week_start', 'week_end'], true) && preg_match('/\b\d{4}-\d{2}-\d{2}\b/', $string)) {
			throw new \RuntimeException('Export refused: an unexpected date value was present.');
		}
		if (in_array($key, ['season', 'activity_type', 'region', 'venue', 'age_group', 'alert_level'], true)
			&& preg_match('/\d{6,}/', $string)
		) {
			throw new \RuntimeException('Export refused: an identifier-like value was present.');
		}
	}

	/**
	 * Validate one output cell against the documented column rule.
	 *
	 * Surrounding whitespace is ignored. Text comparison ignores case.
	 * The refused value is never included in the exception message.
	 *
	 * @param string $key
	 * @param mixed  $value
	 * @return void
	 */
	private function assert_column_rule($key, $value) {
		if (in_array($key, ['week_start', 'week_end'], true)) {
			$this->assert_strict_date($key, $value);
			return;
		}
		if ($key === 'year') {
			$this->assert_year($value);
			return;
		}
		if (in_array($key, ['booking_count', 'capacity', 'remaining_seats', 'coupon_redemptions'], true)) {
			$this->assert_numeric_column($key, $value, false);
			return;
		}
		if (in_array($key, ['occupancy_pct', 'gross_revenue', 'discount_total', 'net_revenue'], true)) {
			$this->assert_numeric_column($key, $value, $key === 'occupancy_pct');
			return;
		}

		$text = $this->normalize_text($value);
		if ($key === 'age_group') {
			if ($text === '') {
				return;
			}
			if ($this->is_known_value('age_group', $text) || $this->age_group_matches_pattern($text)) {
				return;
			}
			$this->refuse_unknown($key);
		}
		if ($key === 'region') {
			if ($text === '' || $this->is_known_value('region', $text)) {
				return;
			}
			$this->refuse_unknown($key);
		}
		if ($key === 'season' || $key === 'venue') {
			if ($text !== '' && $this->is_known_value($key, $text)) {
				return;
			}
			$this->refuse_unknown($key);
		}
		if ($key === 'activity_type' || $key === 'alert_level') {
			if ($text !== '' && $this->is_known_value($key, $text)) {
				return;
			}
			$this->refuse_unknown($key);
		}
	}

	/**
	 * @param string $key
	 * @param mixed  $value
	 * @return void
	 */
	private function assert_strict_date($key, $value) {
		$text = $this->normalize_text($value);
		if ($text === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $text)) {
			$this->refuse_unknown($key);
		}
		$date = \DateTimeImmutable::createFromFormat('!Y-m-d', $text);
		if (!$date || $date->format('Y-m-d') !== $text) {
			$this->refuse_unknown($key);
		}
	}

	/**
	 * @param mixed $value
	 * @return void
	 */
	private function assert_year($value) {
		if ($value === null || $value === '') {
			$this->refuse_unknown('year');
		}
		if (!is_numeric($value) || (string) (int) $value !== trim((string) $value)) {
			$this->refuse_unknown('year');
		}
		$year = (int) $value;
		if ($year < 2000 || $year > 2100) {
			$this->refuse_unknown('year');
		}
	}

	/**
	 * @param string $key
	 * @param mixed  $value
	 * @param bool   $allow_empty
	 * @return void
	 */
	private function assert_numeric_column($key, $value, $allow_empty) {
		if ($value === null || $value === '') {
			if ($allow_empty) {
				return;
			}
			$this->refuse_unknown($key);
		}
		if (!is_numeric($value)) {
			$this->refuse_unknown($key);
		}
	}

	/**
	 * @param string $text Already trimmed.
	 * @return bool
	 */
	private function age_group_matches_pattern($text) {
		$patterns = [
			'/^n\/a$/i',
			'/^u\d{1,2}$/i',
			'/^under\s+\d{1,2}$/i',
			'/^pre-?k(?:\s+to\s+g5|-to-g5)$/i',
			'/^\d{1,2}\+$/',
			'/^\d{1,2}\s*[-\x{2013}]\s*\d{1,2}(?:\s*y)?$/iu',
			'/^\d{1,2}-\d{1,2}(?:y)?(?:-(?:half-day|full-day|ans|jahre|demi-journee|journee-complete|halber-tag|ganzer-tag|halbtags))+$/i',
			'/^\d{1,2}-\d{1,2}y\s*\((?:full day|half[- ]day)\)$/i',
			'/^\d{1,2}-\d{1,2}-(?:ans|jahre)$/i',
			'/^\d{1,2}-\d{1,2}\s+(?:ans|jahre)(?:\s*\([^)]+\))?$/iu',
		];
		foreach ($patterns as $pattern) {
			if (preg_match($pattern, $text)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param string $column
	 * @param string $text Already trimmed.
	 * @return bool
	 */
	private function is_known_value($column, $text) {
		$known = $this->known_value_index();
		$needle = strtolower($text);

		return isset($known[$column][$needle]);
	}

	/**
	 * @param string $column
	 * @return void
	 */
	private function refuse_unknown($column) {
		throw new \RuntimeException(
			'Export refused: a value is not on the allowed list for column ' . $column . '.'
		);
	}

	/**
	 * @param mixed $value
	 * @return string
	 */
	private function normalize_text($value) {
		if ($value === null) {
			return '';
		}

		return trim((string) $value);
	}

	/**
	 * @return array<string,array<string,bool>>
	 */
	private function known_value_index() {
		if ($this->known_values === null) {
			$this->known_values = $this->index_known_values($this->load_known_values());
		}

		return $this->known_values;
	}

	/**
	 * @param array<int,array<string,mixed>> $schedule_rows
	 * @return void
	 */
	private function remember_schedule_values(array $schedule_rows) {
		$known = $this->known_value_index();
		foreach ($schedule_rows as $row) {
			if (!is_array($row)) {
				continue;
			}
			foreach (['venue' => 'venue', 'region' => 'region', 'camp_name' => 'season', 'season' => 'season'] as $source => $column) {
				if (!isset($row[$source])) {
					continue;
				}
				$text = $this->normalize_text($row[$source]);
				if ($text === '') {
					continue;
				}
				$known[$column][strtolower($text)] = true;
			}
		}
		$this->known_values = $known;
	}

	/**
	 * Read-only known values from attribute terms, the camp schedule table,
	 * and fixed plugin lists.
	 *
	 * @return array<string,array<int,string>>
	 */
	private function load_known_values() {
		$values = [
			'age_group' => ['N/A'],
			'season' => [],
			'venue' => [],
			'region' => [],
			'activity_type' => self::allowed_activity_types(),
			'alert_level' => self::allowed_alert_levels(),
		];

		$taxonomies = [
			'age_group' => ['pa_age-group'],
			'venue' => ['pa_intersoccer-venues'],
			'region' => ['pa_canton-region', 'pa_city'],
		];
		foreach ($taxonomies as $column => $names) {
			foreach ($names as $taxonomy) {
				foreach ($this->taxonomy_labels($taxonomy) as $label) {
					$values[$column][] = $label;
				}
			}
		}

		foreach ($this->schedule_table_values() as $column => $labels) {
			foreach ($labels as $label) {
				$values[$column][] = $label;
			}
		}

		return $values;
	}

	/**
	 * @param string $taxonomy
	 * @return string[]
	 */
	private function taxonomy_labels($taxonomy) {
		if (!function_exists('get_terms')) {
			return [];
		}
		if (function_exists('taxonomy_exists') && !taxonomy_exists($taxonomy)) {
			return [];
		}
		$terms = get_terms(
			[
				'taxonomy' => $taxonomy,
				'hide_empty' => false,
			]
		);
		if (!is_array($terms)) {
			return [];
		}
		$labels = [];
		foreach ($terms as $term) {
			if (is_object($term)) {
				if (!empty($term->name)) {
					$labels[] = (string) $term->name;
				}
				if (!empty($term->slug)) {
					$labels[] = (string) $term->slug;
				}
			} elseif (is_string($term) && $term !== '') {
				$labels[] = $term;
			}
		}

		return $labels;
	}

	/**
	 * @return array<string,array<int,string>>
	 */
	private function schedule_table_values() {
		$empty = [
			'season' => [],
			'venue' => [],
			'region' => [],
		];
		if (!class_exists(__NAMESPACE__ . '\\WpdbCampScheduleStore')) {
			return $empty;
		}
		try {
			$store = new WpdbCampScheduleStore();
			$rows = $store->all();
		} catch (\Throwable $e) {
			return $empty;
		}
		if (!is_array($rows)) {
			return $empty;
		}
		foreach ($rows as $row) {
			if (!is_array($row)) {
				continue;
			}
			if (!empty($row['camp_name'])) {
				$empty['season'][] = (string) $row['camp_name'];
			}
			if (!empty($row['venue'])) {
				$empty['venue'][] = (string) $row['venue'];
			}
			if (!empty($row['region'])) {
				$empty['region'][] = (string) $row['region'];
			}
		}

		return $empty;
	}

	/**
	 * @param array<string,array<int,string>> $values
	 * @return array<string,array<string,bool>>
	 */
	private function index_known_values(array $values) {
		$indexed = [
			'age_group' => [],
			'season' => [],
			'venue' => [],
			'region' => [],
			'activity_type' => [],
			'alert_level' => [],
		];
		foreach (self::allowed_activity_types() as $label) {
			$indexed['activity_type'][strtolower($label)] = true;
		}
		foreach (self::allowed_alert_levels() as $label) {
			$indexed['alert_level'][strtolower($label)] = true;
		}
		$indexed['age_group']['n/a'] = true;
		foreach ($values as $column => $labels) {
			if (!isset($indexed[$column]) || !is_array($labels)) {
				continue;
			}
			foreach ($labels as $label) {
				$text = $this->normalize_text($label);
				if ($text === '') {
					continue;
				}
				$indexed[$column][strtolower($text)] = true;
			}
		}

		return $indexed;
	}

	/**
	 * @param string $value
	 * @return bool
	 */
	private function is_phone_like($value) {
		$value = trim((string) $value);
		if ($value === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
			return false;
		}
		if (preg_match('/^[+-]?\d+(\.\d+)?$/', $value)) {
			return false;
		}
		if (preg_match('/^\+[\d\s().\-]{8,}$/', $value)) {
			return true;
		}
		if (preg_match('/^(?:\d[\s().\-]?){8,}$/', $value) && preg_match('/[\s().\-]/', $value)) {
			$digits = preg_replace('/\D/', '', $value);
			return is_string($digits) && strlen($digits) >= 8;
		}

		return false;
	}

	/**
	 * @param array<string,mixed> $row
	 * @return string
	 */
	private function week_key(array $row) {
		$slug = isset($row['camp_slug']) ? (string) $row['camp_slug'] : '';
		if ($slug === '' && !empty($row['camp_name'])) {
			$slug = CampScheduleSheet::slugify($row['camp_name']);
		}
		$venue = isset($row['venue']) ? (string) $row['venue'] : '';
		$start = isset($row['week_start']) ? (string) $row['week_start'] : '';

		return CampScheduleSheet::upsert_key($slug, $venue, $start);
	}
}
