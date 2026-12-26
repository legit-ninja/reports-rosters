<?php
/**
 * Weekly camp occupancy and under-booked alert classification.
 *
 * A roster row counts for a schedule week when all of the following hold:
 * - the row is not a placeholder and order_item_id is not 0
 * - the order status is completed or processing (the live report set);
 *   cancelled, refunded, and failed orders never count
 * - activity_type is camp, ignoring case
 * - venue matches the schedule venue after trim and whitespace collapse, ignoring case
 * - the roster date range overlaps the schedule week. Camp roster rows are one
 *   per order item, and each camp week is booked as its own line with that
 *   week's start_date and end_date. camp_terms stores the week label and
 *   selected_days stores weekdays inside that week.
 * - the camp slug matches the slug of the roster season, camp name, product name,
 *   or camp terms, or that slug starts with the camp slug followed by a hyphen
 *
 * Occupancy percent is null when capacity is 0.
 * Alert order: past, not yet in window, over capacity, capacity unset, then
 * critical, warning, or ok. Critical and warning bands are inclusive.
 *
 * @package InterSoccer\ReportsRosters\Commercial
 */

namespace InterSoccer\ReportsRosters\Commercial;

defined('ABSPATH') or die('No script kiddies please!');

class CampOccupancyCalculator {
	const SETTINGS_OPTION = 'intersoccer_camp_occupancy_settings';

	/**
	 * @return array{critical_occupancy_pct:float,warning_occupancy_pct:float,lead_time_weeks:int}
	 */
	public static function default_settings() {
		return [
			'critical_occupancy_pct' => 40.0,
			'warning_occupancy_pct' => 60.0,
			'lead_time_weeks' => 6,
		];
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array{ok:bool,settings:array<string,mixed>,errors:string[]}
	 */
	public static function sanitize_settings(array $input) {
		$defaults = self::default_settings();
		$errors = [];
		$critical = isset($input['critical_occupancy_pct']) ? $input['critical_occupancy_pct'] : $defaults['critical_occupancy_pct'];
		$warning = isset($input['warning_occupancy_pct']) ? $input['warning_occupancy_pct'] : $defaults['warning_occupancy_pct'];
		$lead = isset($input['lead_time_weeks']) ? $input['lead_time_weeks'] : $defaults['lead_time_weeks'];

		if (!is_numeric($critical) || (float) $critical < 0 || (float) $critical > 100) {
			$errors[] = __('Critical occupancy must be between 0 and 100.', 'intersoccer-reports-rosters');
		}
		if (!is_numeric($warning) || (float) $warning < 0 || (float) $warning > 100) {
			$errors[] = __('Warning occupancy must be between 0 and 100.', 'intersoccer-reports-rosters');
		}
		if (!preg_match('/^\d+$/', (string) $lead) || (int) $lead > 52) {
			$errors[] = __('Lead time must be a whole number of weeks from 0 to 52.', 'intersoccer-reports-rosters');
		}
		if ($errors === [] && (float) $critical >= (float) $warning) {
			$errors[] = __('Critical occupancy must be lower than warning occupancy.', 'intersoccer-reports-rosters');
		}
		if ($errors !== []) {
			return ['ok' => false, 'settings' => $defaults, 'errors' => $errors];
		}

		return [
			'ok' => true,
			'settings' => [
				'critical_occupancy_pct' => round((float) $critical, 2),
				'warning_occupancy_pct' => round((float) $warning, 2),
				'lead_time_weeks' => (int) $lead,
			],
			'errors' => [],
		];
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function stored_settings() {
		$stored = get_option(self::SETTINGS_OPTION, []);
		if (!is_array($stored)) {
			$stored = [];
		}
		$sanitized = self::sanitize_settings(array_merge(self::default_settings(), $stored));

		return $sanitized['settings'];
	}

	/**
	 * Order statuses counted as active bookings, with the wc- prefix.
	 *
	 * @return string[]
	 */
	public static function live_order_statuses_for_sql() {
		if (function_exists('intersoccer_reports_final_report_order_statuses')) {
			$statuses = intersoccer_reports_final_report_order_statuses('live');
		} else {
			$statuses = ['wc-completed', 'wc-processing'];
		}
		$out = [];
		foreach ((array) $statuses as $status) {
			$status = strtolower(trim((string) $status));
			if ($status === '') {
				continue;
			}
			if (strpos($status, 'wc-') !== 0) {
				$status = 'wc-' . $status;
			}
			$out[] = $status;
		}

		return array_values(array_unique($out));
	}

	/**
	 * @param array<int,array<string,mixed>> $schedule_rows
	 * @param array<int,array<string,mixed>> $roster_rows
	 * @param array<string,mixed>            $settings
	 * @param string                         $as_of Y-m-d
	 * @return array<int,array<string,mixed>>
	 */
	public function calculate(array $schedule_rows, array $roster_rows, array $settings, $as_of) {
		$settings = array_merge(self::default_settings(), $settings);
		$rows = [];
		foreach ($schedule_rows as $schedule) {
			if (!is_array($schedule)) {
				continue;
			}
			$matched = [];
			foreach ($roster_rows as $roster) {
				if (is_array($roster) && $this->matches($schedule, $roster)) {
					$matched[] = $roster;
				}
			}
			$rows[] = $this->build_week_row($schedule, $matched, $settings, $as_of);
		}

		return $rows;
	}

	/**
	 * @param array<string,mixed> $schedule
	 * @param array<string,mixed> $roster
	 * @return bool
	 */
	public function matches(array $schedule, array $roster) {
		if (!$this->booking_counts($roster)) {
			return false;
		}
		$activity = strtolower(trim((string) (isset($roster['activity_type']) ? $roster['activity_type'] : '')));
		if ($activity !== 'camp') {
			return false;
		}
		$schedule_venue = strtolower(CampScheduleSheet::normalize_venue(isset($schedule['venue']) ? $schedule['venue'] : ''));
		$roster_venue = strtolower(CampScheduleSheet::normalize_venue(isset($roster['venue']) ? $roster['venue'] : ''));
		if ($schedule_venue === '' || $schedule_venue !== $roster_venue) {
			return false;
		}
		if (!$this->dates_overlap($schedule, $roster)) {
			return false;
		}

		return $this->camp_identity_matches($schedule, $roster);
	}

	/**
	 * @param array<string,mixed> $roster
	 * @return bool
	 */
	public function booking_counts(array $roster) {
		if (!empty($roster['is_placeholder']) && (string) $roster['is_placeholder'] !== '0') {
			return false;
		}
		if (array_key_exists('order_item_id', $roster) && (int) $roster['order_item_id'] === 0) {
			return false;
		}
		$status = strtolower(trim((string) (isset($roster['order_status']) ? $roster['order_status'] : '')));
		if (strpos($status, 'wc-') === 0) {
			$status = substr($status, 3);
		}
		if (in_array($status, ['cancelled', 'canceled', 'refunded', 'failed'], true)) {
			return false;
		}

		return in_array($status, ['completed', 'processing'], true);
	}

	/**
	 * @param array<string,mixed>            $schedule
	 * @param array<int,array<string,mixed>> $matched
	 * @param array<string,mixed>            $settings
	 * @param string                         $as_of
	 * @return array<string,mixed>
	 */
	public function build_week_row(array $schedule, array $matched, array $settings, $as_of) {
		$capacity = isset($schedule['capacity']) ? (int) $schedule['capacity'] : 0;
		$price = isset($schedule['price']) ? (float) $schedule['price'] : 0.0;
		$booked = count($matched);
		$actual = 0.0;
		$gross = 0.0;
		$discount = 0.0;
		$coupons = 0;
		foreach ($matched as $roster) {
			$actual += $this->money(isset($roster['final_price']) ? $roster['final_price'] : 0);
			$gross += $this->money(isset($roster['base_price']) ? $roster['base_price'] : 0);
			$discount += $this->money(isset($roster['discount_amount']) ? $roster['discount_amount'] : 0);
			if ($this->has_coupon(isset($roster['discount_codes']) ? $roster['discount_codes'] : '')) {
				$coupons++;
			}
		}
		$occupancy = null;
		if ($capacity > 0) {
			$occupancy = round(($booked / $capacity) * 100, 1);
		}
		$week_start = isset($schedule['week_start']) ? (string) $schedule['week_start'] : '';
		$week_end = isset($schedule['week_end']) ? (string) $schedule['week_end'] : '';
		$threshold = null;
		if (isset($schedule['alert_threshold']) && $schedule['alert_threshold'] !== null && $schedule['alert_threshold'] !== '') {
			$threshold = (float) $schedule['alert_threshold'];
		}
		$alert = $this->classify($occupancy, $booked, $capacity, $week_start, $week_end, $as_of, $settings, $threshold);
		$camp_name = isset($schedule['camp_name']) ? (string) $schedule['camp_name'] : '';

		return [
			'venue' => isset($schedule['venue']) ? (string) $schedule['venue'] : '',
			'region' => isset($schedule['region']) ? (string) $schedule['region'] : '',
			'camp_name' => $camp_name,
			'camp_slug' => isset($schedule['camp_slug']) ? (string) $schedule['camp_slug'] : CampScheduleSheet::slugify($camp_name),
			'season' => $camp_name,
			'activity_type' => 'Camp',
			'week_start' => $week_start,
			'week_end' => $week_end,
			'year' => (int) substr($week_start, 0, 4),
			'booked_count' => $booked,
			'capacity' => $capacity,
			'occupancy_pct' => $occupancy,
			'remaining_seats' => $capacity - $booked,
			'sheet_price' => round($price, 2),
			'estimated_revenue' => round($booked * $price, 2),
			'actual_revenue' => round($actual, 2),
			'gross_revenue' => round($gross, 2),
			'discount_total' => round($discount, 2),
			'net_revenue' => round($actual, 2),
			'coupon_redemptions' => $coupons,
			'alert_level' => $alert,
			'alert_threshold' => $threshold,
		];
	}

	/**
	 * @param float|null          $occupancy_pct
	 * @param int                 $booked
	 * @param int                 $capacity
	 * @param string              $week_start
	 * @param string              $week_end
	 * @param string              $as_of
	 * @param array<string,mixed> $settings
	 * @param float|null          $row_threshold
	 * @return string
	 */
	public function classify($occupancy_pct, $booked, $capacity, $week_start, $week_end, $as_of, array $settings, $row_threshold = null) {
		$settings = array_merge(self::default_settings(), $settings);
		if ($week_end !== '' && $as_of > $week_end) {
			return 'past';
		}
		$lead = isset($settings['lead_time_weeks']) ? (int) $settings['lead_time_weeks'] : 6;
		$open = $this->window_open($week_start, $lead);
		if ($open !== '' && $as_of < $open) {
			return 'not_yet';
		}
		if ($capacity <= 0) {
			return $booked > 0 ? 'over_capacity' : 'capacity_unset';
		}
		if ($booked > $capacity) {
			return 'over_capacity';
		}

		$critical = (float) $settings['critical_occupancy_pct'];
		$warning = (float) $settings['warning_occupancy_pct'];
		if ($row_threshold !== null && $row_threshold !== '') {
			$critical = (float) $row_threshold;
		}
		$pct = (float) $occupancy_pct;
		if ($critical >= $warning) {
			return $pct <= $critical ? 'critical' : 'ok';
		}
		if ($pct <= $critical) {
			return 'critical';
		}
		if ($pct <= $warning) {
			return 'warning';
		}

		return 'ok';
	}

	/**
	 * @param string $week_start
	 * @param int    $lead_weeks
	 * @return string
	 */
	public function window_open($week_start, $lead_weeks) {
		$date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $week_start);
		if (!$date) {
			return '';
		}

		return $date->modify('-' . (int) $lead_weeks . ' weeks')->format('Y-m-d');
	}

	/**
	 * @param array<string,mixed> $schedule
	 * @param array<string,mixed> $roster
	 * @return bool
	 */
	private function dates_overlap(array $schedule, array $roster) {
		$roster_start = $this->ymd(isset($roster['start_date']) ? $roster['start_date'] : '');
		$roster_end = $this->ymd(isset($roster['end_date']) ? $roster['end_date'] : '');
		if ($roster_end === '') {
			$roster_end = $roster_start;
		}
		$week_start = $this->ymd(isset($schedule['week_start']) ? $schedule['week_start'] : '');
		$week_end = $this->ymd(isset($schedule['week_end']) ? $schedule['week_end'] : '');
		if ($roster_start === '' || $week_start === '' || $week_end === '') {
			return false;
		}

		return $roster_start <= $week_end && $roster_end >= $week_start;
	}

	/**
	 * @param array<string,mixed> $schedule
	 * @param array<string,mixed> $roster
	 * @return bool
	 */
	private function camp_identity_matches(array $schedule, array $roster) {
		$slug = isset($schedule['camp_slug']) ? (string) $schedule['camp_slug'] : '';
		if ($slug === '' && !empty($schedule['camp_name'])) {
			$slug = CampScheduleSheet::slugify($schedule['camp_name']);
		}
		if ($slug === '') {
			return false;
		}
		$candidates = [
			isset($roster['season']) ? $roster['season'] : '',
			isset($roster['camp_name']) ? $roster['camp_name'] : '',
			isset($roster['product_name']) ? $roster['product_name'] : '',
			isset($roster['camp_terms']) ? $roster['camp_terms'] : '',
		];
		foreach ($candidates as $candidate) {
			$candidate_slug = CampScheduleSheet::slugify($candidate);
			if ($candidate_slug === '') {
				continue;
			}
			if ($candidate_slug === $slug) {
				return true;
			}
			if (strpos($candidate_slug, $slug . '-') === 0) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param mixed $value
	 * @return string
	 */
	private function ymd($value) {
		$value = trim((string) $value);
		if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $value, $match)) {
			return $match[1];
		}

		return '';
	}

	/**
	 * @param mixed $value
	 * @return float
	 */
	private function money($value) {
		return is_numeric($value) ? (float) $value : 0.0;
	}

	/**
	 * @param mixed $codes
	 * @return bool
	 */
	private function has_coupon($codes) {
		$codes = trim((string) $codes);
		if ($codes === '' || strcasecmp($codes, 'N/A') === 0) {
			return false;
		}

		return true;
	}
}

class CampOccupancyRosterSource {
	/**
	 * Load active camp roster rows with event and money fields only.
	 * Personal columns are not selected.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function active_camp_rows() {
		global $wpdb;
		if (!isset($wpdb) || !is_object($wpdb)) {
			return [];
		}
		$statuses = CampOccupancyCalculator::live_order_statuses_for_sql();
		if ($statuses === []) {
			return [];
		}
		$rosters = $wpdb->prefix . 'intersoccer_rosters';
		$sql = "SELECT r.order_id, r.venue, r.canton_region, r.season, r.camp_terms, r.product_name,
				r.activity_type, r.age_group, r.start_date, r.end_date,
				r.base_price, r.discount_amount, r.final_price, r.discount_codes,
				r.is_placeholder, r.order_item_id
			FROM {$rosters} r
			WHERE r.order_item_id > 0
			AND (r.is_placeholder = 0 OR r.is_placeholder IS NULL)
			AND LOWER(r.activity_type) = %s";
		$prepared = $wpdb->prepare($sql, 'camp');
		$results = $wpdb->get_results($prepared, ARRAY_A);
		if (!is_array($results)) {
			return [];
		}

		$order_ids = [];
		foreach ($results as $result) {
			if (is_array($result) && !empty($result['order_id'])) {
				$order_ids[] = (int) $result['order_id'];
			}
		}
		$status_map = $this->live_order_status_map($order_ids);
		$allowed = [];
		foreach ($statuses as $status) {
			$allowed[strtolower($status)] = true;
			if (strpos($status, 'wc-') === 0) {
				$allowed[substr($status, 3)] = true;
			}
		}

		$rows = [];
		foreach ($results as $result) {
			if (!is_array($result)) {
				continue;
			}
			$order_id = isset($result['order_id']) ? (int) $result['order_id'] : 0;
			if ($order_id <= 0 || !isset($status_map[$order_id])) {
				continue;
			}
			$status = strtolower(trim((string) $status_map[$order_id]));
			if ($status === '' || !isset($allowed[$status])) {
				continue;
			}
			$result['order_status'] = $status_map[$order_id];
			$rows[] = $result;
		}

		return $rows;
	}

	/**
	 * Live Woo order statuses, using the same HPOS-safe helper as other reports.
	 *
	 * @param int[] $order_ids
	 * @return array<int,string>
	 */
	private function live_order_status_map(array $order_ids) {
		$loader = dirname(__DIR__) . '/roster-report-loader.php';
		if (!function_exists('intersoccer_roster_report_batch_load_live_order_statuses') && is_readable($loader)) {
			require_once $loader;
		}
		if (function_exists('intersoccer_roster_report_batch_load_live_order_statuses')) {
			return intersoccer_roster_report_batch_load_live_order_statuses($order_ids);
		}

		return [];
	}
}
