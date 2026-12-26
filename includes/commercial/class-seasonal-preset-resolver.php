<?php
/**
 * Resolve one-click seasonal presets onto existing report filters.
 *
 * Default year, when none is given:
 * "Today" is read in wp_timezone() when that function exists. If it does not,
 * today is the UTC date. Each preset has an end date in the current calendar
 * year. If today is on or before that end date, the default year is the current
 * calendar year (the season is upcoming or in progress). If today is after that
 * end date, the default year is the next calendar year.
 *
 * Season windows inside a program year:
 * - Winter courses: 1 January through 31 March
 * - Spring courses: 1 April through 30 June
 * - Easter camps: 1 March through 31 May (covers a movable Easter)
 *
 * Booking Report and Final Reports preset links both open Final Reports with
 * year, activity_type, and season_type, which that page already reads. The
 * Booking Report filters by order date and has no season filter, so its preset
 * buttons do not apply a date range there. This class does not change report
 * queries.
 *
 * @package InterSoccer\ReportsRosters\Commercial
 */

namespace InterSoccer\ReportsRosters\Commercial;

defined('ABSPATH') or die('No script kiddies please!');

class SeasonalPresetResolver {

	/**
	 * @return array<string,array<string,string>>
	 */
	public static function definitions() {
		return [
			'winter_courses' => [
				'label' => 'Winter Courses',
				'activity_type' => 'Course',
				'season_type' => 'Winter',
				'season_label_pattern' => 'Winter Courses %d',
				'start_md' => '01-01',
				'end_md' => '03-31',
			],
			'spring_courses' => [
				'label' => 'Spring Courses',
				'activity_type' => 'Course',
				'season_type' => 'Spring',
				'season_label_pattern' => 'Spring Courses %d',
				'start_md' => '04-01',
				'end_md' => '06-30',
			],
			'easter_camps' => [
				'label' => 'Easter Camps',
				'activity_type' => 'Camp',
				'season_type' => 'Easter',
				'season_label_pattern' => 'Easter Camps %d',
				'start_md' => '03-01',
				'end_md' => '05-31',
			],
		];
	}

	/**
	 * @return string[]
	 */
	public static function preset_keys() {
		return array_keys(self::definitions());
	}

	/**
	 * Season types the Final Reports dropdown already knows how to show.
	 *
	 * @return string[]
	 */
	public static function known_season_types() {
		return ['Summer', 'Winter', 'Autumn', 'Spring', 'Easter', 'Halloween'];
	}

	/**
	 * Keep a requested known season type selectable when no data label extracts to it.
	 *
	 * Ordinary visits with an empty season type leave the option list unchanged.
	 * A Spring/Summer label extracts as Summer, so a Spring request would
	 * otherwise have no Spring option and the dropdown would fall back to All.
	 *
	 * @param string[] $unique_season_types Types extracted from season labels.
	 * @param string   $requested           Requested season_type query value.
	 * @return string[]
	 */
	public static function ensure_requested_season_type_option(array $unique_season_types, $requested) {
		$requested = trim((string) $requested);
		if ($requested === '') {
			return array_values($unique_season_types);
		}

		$canonical = '';
		foreach (self::known_season_types() as $type) {
			if (strcasecmp($type, $requested) === 0) {
				$canonical = $type;
				break;
			}
		}
		if ($canonical === '') {
			return array_values($unique_season_types);
		}

		foreach ($unique_season_types as $existing) {
			if (strcasecmp((string) $existing, $canonical) === 0) {
				return array_values($unique_season_types);
			}
		}

		$unique_season_types[] = $canonical;
		sort($unique_season_types);

		return array_values($unique_season_types);
	}

	/**
	 * Site-local today as Y-m-d.
	 *
	 * @return string
	 */
	public static function site_today() {
		if (function_exists('wp_timezone')) {
			try {
				$timezone = wp_timezone();
				if ($timezone instanceof \DateTimeZone) {
					$now = new \DateTimeImmutable('now', $timezone);
					return $now->format('Y-m-d');
				}
			} catch (\Throwable $e) {
				// Fall through to UTC when the site timezone cannot be read.
			}
		}

		return gmdate('Y-m-d');
	}

	/**
	 * Resolve a preset to the filter values the existing reports already use.
	 *
	 * Unknown preset keys, and years that are not a four-digit year from 2000
	 * through 2100, return null. They never return another preset's filters.
	 *
	 * @param string      $preset_key Preset key.
	 * @param int|string|null $year   Program year, or null to use the default year.
	 * @param string|null $as_of      Reference date Y-m-d. Null uses site today.
	 * @return array<string,mixed>|null
	 */
	public function resolve($preset_key, $year = null, $as_of = null) {
		$preset_key = is_string($preset_key) ? trim($preset_key) : '';
		$definitions = self::definitions();
		if ($preset_key === '' || !isset($definitions[$preset_key])) {
			return null;
		}

		$as_of = $this->normalize_as_of($as_of);
		if ($as_of === null) {
			return null;
		}

		if ($year === null || $year === '') {
			$year = $this->default_year($preset_key, $as_of);
		} else {
			$year = $this->normalize_year($year);
		}
		if ($year === null) {
			return null;
		}

		$definition = $definitions[$preset_key];

		return [
			'preset' => $preset_key,
			'label' => $definition['label'],
			'year' => $year,
			'activity_type' => $definition['activity_type'],
			'season_type' => $definition['season_type'],
			'season_label' => sprintf($definition['season_label_pattern'], $year),
			'start_date' => $year . '-' . $definition['start_md'],
			'end_date' => $year . '-' . $definition['end_md'],
		];
	}

	/**
	 * Query args for the Booking Report preset links.
	 *
	 * Those links open Final Reports, which already filters by year, activity
	 * type, and season type. The Booking Report itself filters by order date.
	 *
	 * @param array<string,mixed> $resolved Result of resolve().
	 * @return array<string,string>
	 */
	public function booking_report_query_args(array $resolved) {
		return $this->final_report_query_args($resolved);
	}

	/**
	 * Query args the Final Reports page already reads.
	 *
	 * @param array<string,mixed> $resolved Result of resolve().
	 * @return array<string,string>
	 */
	public function final_report_query_args(array $resolved) {
		return [
			'year' => (string) $resolved['year'],
			'activity_type' => (string) $resolved['activity_type'],
			'season_type' => (string) $resolved['season_type'],
		];
	}

	/**
	 * @param string $preset_key Known preset key.
	 * @param string $as_of      Y-m-d.
	 * @return int
	 */
	public function default_year($preset_key, $as_of) {
		$definitions = self::definitions();
		$year = (int) substr($as_of, 0, 4);
		$end = $year . '-' . $definitions[$preset_key]['end_md'];
		if ($as_of > $end) {
			return $year + 1;
		}

		return $year;
	}

	/**
	 * @param mixed $year
	 * @return int|null
	 */
	private function normalize_year($year) {
		if (is_int($year)) {
			$normalized = $year;
		} elseif (is_string($year) && preg_match('/^\d{4}$/', trim($year))) {
			$normalized = (int) trim($year);
		} else {
			return null;
		}
		if ($normalized < 2000 || $normalized > 2100) {
			return null;
		}

		return $normalized;
	}

	/**
	 * @param string|null $as_of
	 * @return string|null
	 */
	private function normalize_as_of($as_of) {
		if ($as_of === null || $as_of === '') {
			return self::site_today();
		}
		if (!is_string($as_of) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $as_of)) {
			return null;
		}
		$date = \DateTimeImmutable::createFromFormat('!Y-m-d', $as_of);
		if (!$date || $date->format('Y-m-d') !== $as_of) {
			return null;
		}

		return $as_of;
	}
}
