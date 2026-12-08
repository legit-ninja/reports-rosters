<?php
/**
 * Booking Report planning fields.
 *
 * Adds optional planning columns (course day, time slot, camp week, camp
 * length, mini/full-day, venue group, order status, refund date, child key),
 * fills Event Start Date, applies the optional "include cancelled orders" and
 * event-date filters, and builds the Excel Summary sheet.
 *
 * Read-only: this file never writes order data. The only write is the venue
 * group plugin option saved from its admin screen.
 *
 * @package InterSoccer_Reports_Rosters
 */

defined('ABSPATH') or die('Restricted access');

if (!defined('INTERSOCCER_BRP_VENUE_GROUPS_OPTION')) {
    define('INTERSOCCER_BRP_VENUE_GROUPS_OPTION', 'intersoccer_rr_venue_groups');
}

/**
 * Optional planning columns, in picker order. None is in any default list.
 *
 * @return array<string,string> key => English label
 */
function intersoccer_brp_planning_columns() {
    return [
        'course_day' => __('Course Day', 'intersoccer-reports-rosters'),
        'time_slot' => __('Time Slot', 'intersoccer-reports-rosters'),
        'camp_week' => __('Camp Week', 'intersoccer-reports-rosters'),
        'camp_length' => __('Camp Length (days)', 'intersoccer-reports-rosters'),
        'camp_type' => __('Mini / Full Day', 'intersoccer-reports-rosters'),
        'venue_group' => __('Venue Group', 'intersoccer-reports-rosters'),
        'order_status' => __('Order Status', 'intersoccer-reports-rosters'),
        'refund_date' => __('Refund Date', 'intersoccer-reports-rosters'),
        'child_key' => __('Child Key', 'intersoccer-reports-rosters'),
    ];
}

/**
 * Read and validate the planning options posted by the Booking Report screen.
 * Every option is off by default.
 *
 * @param array<string,mixed> $source Usually $_POST.
 * @return array{include_cancelled:bool,event_from:string,event_to:string,planning_summary:bool}
 */
function intersoccer_brp_read_options(array $source) {
    // A date must be a real calendar day (intersoccer_brp_ymd); anything else is ignored.
    $ymd = static function ($value) {
        $value = trim((string) $value);
        $clean = intersoccer_brp_ymd($value);
        return $clean !== '' && $clean === $value ? $clean : '';
    };
    $flag = static function ($value) {
        return in_array((string) $value, ['1', 'true', 'on', 'yes'], true);
    };

    return [
        'include_cancelled' => $flag($source['include_cancelled'] ?? ''),
        'event_from' => $ymd($source['event_start_from'] ?? ''),
        'event_to' => $ymd($source['event_start_to'] ?? ''),
        'planning_summary' => $flag($source['planning_summary'] ?? ''),
    ];
}

/**
 * Mini or full-day label, using the shared mini-camp helper
 * intersoccer_reports_is_mini_camp() (half day, half-day, halfday, 3-5y).
 *
 * @param string $age_group
 * @return string
 */
function intersoccer_brp_camp_type_label($age_group) {
    $age_group = (string) $age_group;
    $is_mini = function_exists('intersoccer_reports_is_mini_camp')
        ? intersoccer_reports_is_mini_camp($age_group)
        : ($age_group !== '' && (stripos($age_group, '3-5y') !== false || stripos($age_group, 'half-day') !== false));

    return $is_mini
        ? __('Mini - Half Day', 'intersoccer-reports-rosters')
        : __('Full Day', 'intersoccer-reports-rosters');
}

/**
 * @param mixed $value
 * @return string Y-m-d or ''
 */
function intersoccer_brp_ymd($value) {
    $value = trim((string) $value);
    if ($value === '' || strcasecmp($value, 'N/A') === 0) {
        return '';
    }
    if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $value, $m) !== 1) {
        return '';
    }
    $dt = DateTime::createFromFormat('!Y-m-d', $m[1]);
    if (!$dt || $dt->format('Y-m-d') !== $m[1] || (int) $dt->format('Y') < 2000) {
        return '';
    }

    return $m[1];
}

/**
 * Weekdays (Monday to Friday) between two dates, inclusive.
 *
 * @return int|null Null when the dates are missing, reversed, or more than 31 days apart.
 */
function intersoccer_brp_weekday_count($start, $end) {
    $start = intersoccer_brp_ymd($start);
    $end = intersoccer_brp_ymd($end);
    if ($start === '' || $end === '' || $start > $end) {
        return null;
    }
    $cursor = new DateTime($start);
    $last = new DateTime($end);
    if ((int) $cursor->diff($last)->days > 31) {
        return null;
    }
    $count = 0;
    while ($cursor <= $last) {
        if ((int) $cursor->format('N') <= 5) {
            $count++;
        }
        $cursor->modify('+1 day');
    }

    return $count > 0 ? $count : null;
}

/**
 * Camp details from the camp term, falling back to roster dates.
 *
 * @return array{week:?int,length:?int,start:string,end:string}
 */
function intersoccer_brp_camp_details($camp_terms, $season = '', $roster_start = '', $roster_end = '') {
    $parsed = ['week' => null, 'day_count' => null, 'start_date' => null, 'end_date' => null];
    $camp_terms = trim((string) $camp_terms);
    if ($camp_terms !== '' && strcasecmp($camp_terms, 'N/A') !== 0
        && function_exists('intersoccer_reports_parse_camp_term_details')) {
        $year = null;
        $roster_start_ymd = intersoccer_brp_ymd($roster_start);
        if ($roster_start_ymd !== '') {
            $year = (int) substr($roster_start_ymd, 0, 4);
        }
        $result = intersoccer_reports_parse_camp_term_details($camp_terms, (string) $season, $year);
        if (is_array($result)) {
            $parsed = array_merge($parsed, $result);
        }
    }

    $start = intersoccer_brp_ymd($roster_start);
    if ($start === '') {
        $start = intersoccer_brp_ymd($parsed['start_date'] ?? '');
    }
    $end = intersoccer_brp_ymd($roster_end);
    if ($end === '') {
        $end = intersoccer_brp_ymd($parsed['end_date'] ?? '');
    }

    $length = isset($parsed['day_count']) && (int) $parsed['day_count'] > 0 ? (int) $parsed['day_count'] : null;
    if ($length === null) {
        $length = intersoccer_brp_weekday_count($start, $end);
    }

    return [
        'week' => isset($parsed['week']) && (int) $parsed['week'] > 0 ? (int) $parsed['week'] : null,
        'length' => $length,
        'start' => $start,
        'end' => $end,
    ];
}

/**
 * Camp week label. Uses the week number from the camp term when there is one,
 * plus the camp start date so weeks from different seasons stay apart.
 */
function intersoccer_brp_camp_week_label($week, $start) {
    $start = intersoccer_brp_ymd($start);
    if ($week !== null && (int) $week > 0) {
        return $start !== ''
            ? sprintf(__('Week %1$d (%2$s)', 'intersoccer-reports-rosters'), (int) $week, $start)
            : sprintf(__('Week %d', 'intersoccer-reports-rosters'), (int) $week);
    }

    return $start !== '' ? sprintf(__('Starts %s', 'intersoccer-reports-rosters'), $start) : '';
}

/**
 * Comparison key for a venue name: lower case, no accents, single spaces.
 */
function intersoccer_brp_venue_key($name) {
    $name = trim((string) $name);
    if (function_exists('remove_accents')) {
        $name = remove_accents($name);
    }
    $name = strtolower($name);
    $name = preg_replace('/[^a-z0-9]+/', ' ', $name);

    return trim((string) $name);
}

/**
 * English venue name for any stored spelling (EN/FR/DE name or slug).
 *
 * @param mixed         $raw
 * @param callable|null $resolver Test seam: fn(string $raw): string.
 */
function intersoccer_brp_fold_venue($raw, $resolver = null) {
    $raw = trim((string) $raw);
    if ($raw === '' || strcasecmp($raw, 'N/A') === 0) {
        return '';
    }
    static $memo = [];
    if ($resolver === null && isset($memo[$raw])) {
        return $memo[$raw];
    }
    $name = '';
    if (is_callable($resolver)) {
        $name = trim((string) call_user_func($resolver, $raw));
    } elseif (function_exists('intersoccer_get_term_name')) {
        $name = trim((string) intersoccer_get_term_name($raw, 'pa_intersoccer-venues'));
    }
    if ($name === '' || strcasecmp($name, 'N/A') === 0) {
        $name = $raw;
    }
    if ($resolver === null) {
        $memo[$raw] = $name;
    }

    return $name;
}

/**
 * Stored venue groups as venue key => [venue, group].
 *
 * @param array|null $stored Test seam; defaults to the plugin option.
 * @return array<string,array{venue:string,group:string}>
 */
function intersoccer_brp_get_venue_groups($stored = null) {
    if ($stored === null) {
        $stored = function_exists('get_option') ? get_option(INTERSOCCER_BRP_VENUE_GROUPS_OPTION, []) : [];
    }
    $map = [];
    foreach ((array) $stored as $venue => $group) {
        $venue = trim((string) $venue);
        $group = trim((string) $group);
        $key = intersoccer_brp_venue_key($venue);
        if ($key === '' || $group === '') {
            continue;
        }
        $map[$key] = ['venue' => $venue, 'group' => $group];
    }

    return $map;
}

/**
 * Group for an English venue name. A venue with no group is its own group.
 *
 * @param array<string,array{venue:string,group:string}> $map
 */
function intersoccer_brp_venue_group_for($venue_name, array $map) {
    $venue_name = trim((string) $venue_name);
    $key = intersoccer_brp_venue_key($venue_name);
    if ($key !== '' && isset($map[$key])) {
        return $map[$key]['group'];
    }

    return $venue_name;
}

/**
 * Cut text to a number of characters (not bytes), so an accented letter is
 * never split. Uses mb_substr; without mbstring, cuts bytes and drops any
 * broken trailing character.
 *
 * @param mixed     $text
 * @param int       $length
 * @param bool|null $use_mb Test seam; null means use mbstring when it is there.
 * @return string
 */
function intersoccer_brp_cut_text($text, $length, $use_mb = null) {
    $text = (string) $text;
    $length = max(0, (int) $length);
    if ($use_mb === null) {
        $use_mb = function_exists('mb_substr');
    }
    if ($use_mb && function_exists('mb_substr')) {
        return mb_substr($text, 0, $length, 'UTF-8');
    }
    if (preg_match('//u', $text) === 1) {
        if (preg_match('/^.{0,' . $length . '}/su', $text, $m) === 1) {
            return $m[0];
        }
    }
    $cut = substr($text, 0, $length);
    while ($cut !== '' && preg_match('//u', $cut) !== 1) {
        $cut = substr($cut, 0, -1);
    }

    return $cut;
}

/**
 * Clean the posted venue group rows (parallel venue[] and group[] arrays).
 *
 * @return array<string,string> venue => group
 */
function intersoccer_brp_sanitize_venue_groups(array $venues, array $groups) {
    $clean = [];
    foreach (array_values($venues) as $i => $venue) {
        $venue = function_exists('sanitize_text_field') ? sanitize_text_field((string) $venue) : trim((string) $venue);
        $group = isset($groups[$i]) ? (string) $groups[$i] : '';
        $group = function_exists('sanitize_text_field') ? sanitize_text_field($group) : trim($group);
        $venue = trim(intersoccer_brp_cut_text($venue, 191));
        $group = trim(intersoccer_brp_cut_text($group, 191));
        if ($venue === '' || $group === '') {
            continue;
        }
        $clean[$venue] = $group;
    }
    ksort($clean, SORT_NATURAL | SORT_FLAG_CASE);

    return $clean;
}

/**
 * English order status label (admin screens stay in English).
 */
function intersoccer_brp_status_label($post_status) {
    $status = preg_replace('/^wc-/', '', (string) $post_status);
    $labels = [
        'completed' => __('Completed', 'intersoccer-reports-rosters'),
        'processing' => __('Processing', 'intersoccer-reports-rosters'),
        'on-hold' => __('On hold', 'intersoccer-reports-rosters'),
        'refunded' => __('Refunded', 'intersoccer-reports-rosters'),
        'cancelled' => __('Cancelled', 'intersoccer-reports-rosters'),
    ];
    if (isset($labels[$status])) {
        return $labels[$status];
    }

    return $status === '' ? '' : ucfirst(str_replace('-', ' ', $status));
}

/**
 * Player lookup keys for one line, in the three tiers used by Player course
 * status: player UUID, then parent + player index, then parent + name.
 *
 * @param array<string,mixed> $row Roster row, or a line-only stand-in.
 * @return string[]
 */
function intersoccer_brp_child_alias_keys(array $row) {
    if (function_exists('intersoccer_roster_report_collect_player_alias_keys')) {
        return intersoccer_roster_report_collect_player_alias_keys($row);
    }
    $aliases = [];
    $uuid = trim((string) ($row['assigned_player_id'] ?? ''));
    if ($uuid !== '') {
        $aliases[] = 'uuid:' . $uuid;
    }
    $customer_id = (int) ($row['customer_id'] ?? 0);
    if ($customer_id > 0 && isset($row['player_index']) && $row['player_index'] !== '' && $row['player_index'] !== null) {
        $aliases[] = 'idx:' . $customer_id . ':' . (int) $row['player_index'];
    }
    $first = strtolower(trim((string) ($row['player_first_name'] ?? $row['first_name'] ?? '')));
    $last = strtolower(trim((string) ($row['player_last_name'] ?? $row['last_name'] ?? '')));
    $first = (string) preg_replace('/\s+/', ' ', $first);
    $last = (string) preg_replace('/\s+/', ' ', $last);
    if ($customer_id > 0 && $first !== '' && $last !== '') {
        $aliases[] = 'name:' . $customer_id . ':' . $first . '|' . $last;
    }

    return array_values(array_unique($aliases));
}

/**
 * Default child key hasher: keyed hash, so the key never shows a name or id.
 */
function intersoccer_brp_hash_child_key($alias) {
    $secret = function_exists('wp_salt') ? (string) wp_salt('auth') : 'intersoccer-reports-rosters';

    return 'C-' . substr(hash_hmac('sha256', (string) $alias, $secret), 0, 12);
}

/**
 * Give each line a child key. Lines that share any lookup key (uuid, idx or
 * name tier) are the same child.
 *
 * @param array<int|string,string[]> $alias_lists Line index => lookup keys.
 * @param callable|null              $hasher      fn(string $alias): string
 * @return array<int|string,string> Line index => child key ('' when the line has no usable key).
 */
function intersoccer_brp_assign_child_keys(array $alias_lists, $hasher = null) {
    $parent = [];
    $find = static function ($x) use (&$parent) {
        while ($parent[$x] !== $x) {
            $parent[$x] = $parent[$parent[$x]];
            $x = $parent[$x];
        }
        return $x;
    };
    foreach ($alias_lists as $aliases) {
        $aliases = array_values(array_filter(array_map('strval', (array) $aliases), 'strlen'));
        foreach ($aliases as $alias) {
            if (!isset($parent[$alias])) {
                $parent[$alias] = $alias;
            }
        }
        for ($i = 1, $n = count($aliases); $i < $n; $i++) {
            $a = $find($aliases[0]);
            $b = $find($aliases[$i]);
            if ($a !== $b) {
                $parent[$b] = $a;
            }
        }
    }

    $tier_rank = static function ($alias) {
        if (strpos($alias, 'uuid:') === 0) {
            return 0;
        }
        if (strpos($alias, 'idx:') === 0) {
            return 1;
        }
        return 2;
    };
    $representative = [];
    foreach (array_keys($parent) as $alias) {
        $root = $find($alias);
        if (!isset($representative[$root])) {
            $representative[$root] = $alias;
            continue;
        }
        $current = $representative[$root];
        $better = $tier_rank($alias) < $tier_rank($current)
            || ($tier_rank($alias) === $tier_rank($current) && strcmp($alias, $current) < 0);
        if ($better) {
            $representative[$root] = $alias;
        }
    }

    $hasher = is_callable($hasher) ? $hasher : 'intersoccer_brp_hash_child_key';
    $keys = [];
    foreach ($alias_lists as $index => $aliases) {
        $aliases = array_values(array_filter(array_map('strval', (array) $aliases), 'strlen'));
        if ($aliases === []) {
            $keys[$index] = '';
            continue;
        }
        $keys[$index] = (string) call_user_func($hasher, $representative[$find($aliases[0])]);
    }

    return $keys;
}

/**
 * Unique children in a set of rows. Rows with no child key count once each.
 *
 * @param array<int,array<string,mixed>> $rows
 */
function intersoccer_brp_unique_children(array $rows) {
    $seen = [];
    $unknown = 0;
    foreach ($rows as $row) {
        $key = (string) ($row['child_key'] ?? '');
        if ($key === '') {
            $unknown++;
            continue;
        }
        $seen[$key] = true;
    }

    return count($seen) + $unknown;
}

/**
 * Whether a report row came in through "Include cancelled orders".
 */
function intersoccer_brp_row_is_cancelled(array $row) {
    return !empty($row['_brp_cancelled']);
}

/**
 * Net for one row: final price minus the line's reimbursement, with no zero
 * floor, the same way Revenue by Type adds it up. A refund larger than the
 * line gives a negative net. Cancelled lines count as zero.
 */
function intersoccer_brp_row_net(array $row) {
    if (intersoccer_brp_row_is_cancelled($row)) {
        return 0.0;
    }
    $final = (float) ($row['final_price_raw'] ?? 0);
    $refund = (float) ($row['reimbursement_raw'] ?? 0);

    return $final - $refund;
}

/**
 * Order item id for a report row.
 */
function intersoccer_brp_row_item_id(array $row) {
    if (!empty($row['order_item_id'])) {
        return (int) $row['order_item_id'];
    }
    $ref = (string) ($row['ref'] ?? '');
    if (preg_match('/^\d+-(\d+)$/', $ref, $m) === 1) {
        return (int) $m[1];
    }

    return 0;
}

/**
 * First non-empty value from a meta map.
 *
 * @param array<string,mixed> $meta
 * @param string[]            $keys
 */
function intersoccer_brp_meta_value(array $meta, array $keys) {
    foreach ($keys as $key) {
        if (isset($meta[$key]) && trim((string) $meta[$key]) !== '' && strcasecmp(trim((string) $meta[$key]), 'N/A') !== 0) {
            return trim((string) $meta[$key]);
        }
    }

    return '';
}

/**
 * Activity of a row: 'camp', 'course' or ''.
 */
function intersoccer_brp_row_activity(array $row, array $roster) {
    $type = strtolower((string) ($row['product_type'] ?? ''));
    if ($type === 'camp' || $type === 'course') {
        return $type;
    }
    $activity = strtolower((string) ($roster['activity_type'] ?? ''));
    if (strpos($activity, 'camp') !== false) {
        return 'camp';
    }
    if (strpos($activity, 'course') !== false) {
        return 'course';
    }

    return '';
}

/**
 * Add planning fields to booking report rows.
 *
 * Existing keys keep their values, except start_date (Event Start Date),
 * which is filled when it is empty. Internal keys start with _brp_.
 *
 * @param array<int,array<string,mixed>> $rows
 * @param array<string,mixed>            $context From intersoccer_brp_load_context(), or built by tests.
 * @return array<int,array<string,mixed>>
 */
function intersoccer_brp_enrich_rows(array $rows, array $context) {
    $rosters = (array) ($context['roster'] ?? []);
    $item_meta = (array) ($context['item_meta'] ?? []);
    $order_status = (array) ($context['order_status'] ?? []);
    $order_customer = (array) ($context['order_customer'] ?? []);
    $item_refund_dates = (array) ($context['item_refund_dates'] ?? []);
    $order_refund_dates = (array) ($context['order_refund_dates'] ?? []);
    $venue_groups = (array) ($context['venue_groups'] ?? []);
    $venue_resolver = $context['venue_resolver'] ?? null;
    $hasher = $context['hasher'] ?? null;

    $alias_lists = [];
    foreach ($rows as $index => $row) {
        $item_id = intersoccer_brp_row_item_id($row);
        $order_id = (int) ($row['order_id'] ?? 0);
        if ($order_id <= 0 && preg_match('/^(\d+)-\d+$/', (string) ($row['ref'] ?? ''), $m) === 1) {
            $order_id = (int) $m[1];
        }
        $roster = isset($rosters[$item_id]) && is_array($rosters[$item_id]) ? $rosters[$item_id] : [];
        $meta = isset($item_meta[$item_id]) && is_array($item_meta[$item_id]) ? $item_meta[$item_id] : [];
        $activity = intersoccer_brp_row_activity($row, $roster);

        // Venue: roster first (stored in English), then the line's venue.
        $venue_raw = trim((string) ($roster['venue'] ?? ''));
        if ($venue_raw === '' || strcasecmp($venue_raw, 'N/A') === 0) {
            $venue_raw = (string) ($row['venue'] ?? '');
        }
        $venue_en = intersoccer_brp_fold_venue($venue_raw, $venue_resolver);

        $season = trim((string) ($roster['season'] ?? ''));
        if ($season === '') {
            $season = intersoccer_brp_meta_value($meta, ['Season', 'pa_program-season', 'attribute_pa_program-season']);
        }
        $camp_terms = trim((string) ($roster['camp_terms'] ?? ''));
        if ($camp_terms === '' || strcasecmp($camp_terms, 'N/A') === 0) {
            $camp_terms = intersoccer_brp_meta_value($meta, ['pa_camp-terms', 'attribute_pa_camp-terms', 'Camp Terms']);
        }

        $roster_start = intersoccer_brp_ymd($roster['start_date'] ?? '');
        $roster_end = intersoccer_brp_ymd($roster['end_date'] ?? '');
        if ($roster_start === '') {
            $roster_start = intersoccer_brp_ymd(intersoccer_brp_meta_value($meta, ['Start Date', '_course_start_date']));
        }

        $course_day = '';
        $time_slot = '';
        $camp_week = '';
        $camp_length = '';
        $camp_type = '';
        $event_start = $roster_start;

        $raw_times = trim((string) ($roster['times'] ?? ''));
        if ($raw_times === '' || strcasecmp($raw_times, 'N/A') === 0) {
            $raw_times = trim((string) ($activity === 'camp' ? ($roster['camp_times'] ?? '') : ($roster['course_times'] ?? '')));
        }
        if ($raw_times === '' || strcasecmp($raw_times, 'N/A') === 0) {
            $raw_times = $activity === 'camp'
                ? intersoccer_brp_meta_value($meta, ['pa_camp-times', 'attribute_pa_camp-times', 'Camp Times'])
                : intersoccer_brp_meta_value($meta, ['pa_course-times', 'attribute_pa_course-times', 'Course Times']);
        }
        if (strcasecmp($raw_times, 'N/A') !== 0) {
            $time_slot = $raw_times;
        }

        if ($activity === 'course') {
            $day_raw = trim((string) ($roster['course_day'] ?? ''));
            if ($day_raw === '' || strcasecmp($day_raw, 'N/A') === 0) {
                $day_raw = intersoccer_brp_meta_value($meta, ['pa_course-day', 'attribute_pa_course-day', 'Course Day']);
            }
            $day = function_exists('intersoccer_normalize_weekday_token') ? intersoccer_normalize_weekday_token($day_raw) : null;
            $course_day = $day ? (string) $day : $day_raw;
        } elseif ($activity === 'camp') {
            $details = intersoccer_brp_camp_details($camp_terms, $season, $roster_start, $roster_end);
            $camp_length = $details['length'] !== null ? (int) $details['length'] : '';
            $camp_week = intersoccer_brp_camp_week_label($details['week'], $details['start']);
            $age_group = trim((string) ($roster['age_group'] ?? ''));
            if ($age_group === '') {
                $age_group = trim((string) ($row['age_group'] ?? ''));
            }
            $camp_type = intersoccer_brp_camp_type_label($age_group === 'N/A' ? '' : $age_group);
            if ($event_start === '') {
                $event_start = $details['start'];
            }
        }

        $status = (string) ($order_status[$order_id] ?? '');
        if (!empty($row['_brp_cancelled'])) {
            $status = 'wc-cancelled';
        }

        $refund_date = '';
        $reimbursement = (float) ($row['reimbursement_raw'] ?? 0);
        if ($reimbursement > 0.009 || $status === 'wc-refunded') {
            $refund_date = (string) ($item_refund_dates[$item_id] ?? ($order_refund_dates[$order_id] ?? ''));
        }

        if (!isset($row['start_date']) || trim((string) $row['start_date']) === '') {
            $row['start_date'] = $event_start;
        }
        $row['course_day'] = $course_day;
        $row['time_slot'] = $time_slot;
        $row['camp_week'] = $camp_week;
        $row['camp_length'] = $camp_length;
        $row['camp_type'] = $camp_type;
        $row['venue_group'] = $venue_en !== '' ? intersoccer_brp_venue_group_for($venue_en, $venue_groups) : '';
        $row['order_status'] = intersoccer_brp_status_label($status);
        $row['refund_date'] = $refund_date;
        $row['_brp_activity'] = $activity;
        $row['_brp_girls_only'] = $activity === 'course' && intersoccer_brp_row_is_girls_only($row, $roster, $meta);
        $row['_brp_venue'] = $venue_en;
        $row['_brp_event_start'] = $event_start;

        // Child lookup keys: roster row when there is one, else the line itself.
        $identity = $roster;
        $customer_id = (int) ($order_customer[$order_id] ?? 0);
        if ($identity === []) {
            $identity = [
                'order_id' => $order_id,
                'customer_id' => $customer_id,
                '_rr_stored_customer_id' => $customer_id,
            ];
            $index_meta = $meta['assigned_player'] ?? '';
            if ($index_meta !== '' && is_numeric($index_meta)) {
                $identity['player_index'] = (int) $index_meta;
            }
            $attendee = trim((string) ($row['attendee_name'] ?? ''));
            if ($attendee !== '' && $attendee !== 'N/A') {
                $parts = preg_split('/\s+/', $attendee);
                $identity['player_last_name'] = (string) array_pop($parts);
                $identity['player_first_name'] = implode(' ', $parts);
            }
        } elseif ((int) ($identity['customer_id'] ?? 0) <= 0 && $customer_id > 0) {
            $identity['customer_id'] = $customer_id;
        }
        $identity['order_id'] = $order_id;
        if (!empty($meta['assigned_player_id'])) {
            $identity['assigned_player_id'] = (string) $meta['assigned_player_id'];
        }
        $alias_lists[$index] = intersoccer_brp_child_alias_keys($identity);

        $rows[$index] = $row;
    }

    $keys = intersoccer_brp_assign_child_keys($alias_lists, $hasher);
    foreach ($keys as $index => $key) {
        $rows[$index]['child_key'] = $key;
    }

    return $rows;
}

/**
 * Keep rows whose event start date is inside the range. Rows without an
 * event date are dropped when a bound is set.
 */
function intersoccer_brp_filter_by_event_dates(array $rows, $from, $to, &$dropped_no_date = null) {
    $from = intersoccer_brp_ymd($from);
    $to = intersoccer_brp_ymd($to);
    $dropped_no_date = 0;
    if ($from === '' && $to === '') {
        return $rows;
    }
    $kept = [];
    foreach ($rows as $row) {
        $start = intersoccer_brp_ymd($row['_brp_event_start'] ?? ($row['start_date'] ?? ''));
        if ($start === '') {
            $dropped_no_date++;
            continue;
        }
        if ($from !== '' && $start < $from) {
            continue;
        }
        if ($to !== '' && $start > $to) {
            continue;
        }
        $kept[] = $row;
    }

    return $kept;
}

/**
 * Totals and Revenue by Type for a filtered row set, with the same math as
 * FinancialReportService. Cancelled rows are listed but never counted.
 *
 * @param array<int,array<string,mixed>> $rows
 * @param array<string,mixed>            $revenue_template Existing revenue_by_type (for the bucket list).
 * @return array{totals:array<string,mixed>,revenue_by_type:array<string,array<string,float|int>>}
 */
function intersoccer_brp_recompute_totals(array $rows, array $revenue_template = []) {
    $totals = [
        'bookings' => 0,
        'places' => 0,
        'zero_total_buyclub_bookings' => 0,
        'base_price' => 0.0,
        'discount_amount' => 0.0,
        'discount_real' => 0.0,
        'final_price' => 0.0,
        'reimbursement' => 0.0,
    ];
    $buckets = array_keys($revenue_template);
    if ($buckets === [] && class_exists('\InterSoccer\ReportsRosters\Services\ProductTypeClassifierService')) {
        $buckets = \InterSoccer\ReportsRosters\Services\ProductTypeClassifierService::getValidBuckets();
    }
    $revenue = [];
    foreach ($buckets as $bucket) {
        $revenue[$bucket] = ['gross' => 0.0, 'final' => 0.0, 'net' => 0.0, 'count' => 0];
    }

    foreach ($rows as $row) {
        if (intersoccer_brp_row_is_cancelled($row)) {
            continue;
        }
        $base = (float) ($row['base_price_raw'] ?? 0);
        $final = (float) ($row['final_price_raw'] ?? 0);
        $refund = (float) ($row['reimbursement_raw'] ?? 0);
        $net = intersoccer_brp_row_net($row);
        $totals['bookings']++;
        $totals['places'] += function_exists('intersoccer_reports_booking_report_row_place_count')
            ? intersoccer_reports_booking_report_row_place_count($row)
            : max(1, (int) ($row['line_quantity'] ?? 1));
        $totals['base_price'] += $base;
        $totals['discount_amount'] += (float) ($row['discount_raw'] ?? 0);
        $totals['discount_real'] += function_exists('intersoccer_reports_row_real_discount')
            ? intersoccer_reports_row_real_discount($row)
            : max(0.0, $base - $final);
        $totals['final_price'] += $final;
        $totals['reimbursement'] += $refund;
        $line_is_buyclub = function_exists('intersoccer_reports_line_is_buyclub')
            && intersoccer_reports_line_is_buyclub($base, $final, (int) ($row['order_id'] ?? 0));
        if ($line_is_buyclub && $final <= 0.0) {
            $totals['zero_total_buyclub_bookings']++;
        }
        $type = (string) ($row['product_type'] ?? '');
        if (!isset($revenue[$type])) {
            $revenue[$type] = ['gross' => 0.0, 'final' => 0.0, 'net' => 0.0, 'count' => 0];
        }
        $revenue[$type]['gross'] += $base;
        $revenue[$type]['final'] += $final;
        $revenue[$type]['net'] += $net;
        $revenue[$type]['count']++;
    }

    $total_net = $totals['final_price'] - $totals['reimbursement'];
    foreach ($revenue as $bucket => $values) {
        $revenue[$bucket]['gross'] = round($values['gross'], 2);
        $revenue[$bucket]['final'] = round($values['final'], 2);
        $revenue[$bucket]['net'] = round($values['net'], 2);
        $revenue[$bucket]['net_percent'] = $total_net > 0 ? round(($values['net'] / $total_net) * 100, 1) : 0.0;
    }

    return ['totals' => $totals, 'revenue_by_type' => $revenue];
}

/**
 * Start time of a times value, normalised to HH:MM (24-hour).
 *
 * Covers "16h00-17h00", "1600-1700", "16:00-17:00", "16.00-17.00",
 * "4:00 PM - 5:00 PM", "16h-17h", "9h30", "9:30", "0930".
 * A value with no readable time is returned trimmed.
 */
function intersoccer_brp_start_time($times) {
    $text = trim((string) $times);
    if ($text === '' || strcasecmp($text, 'N/A') === 0) {
        return '';
    }
    $hour = null;
    $minute = 0;
    $meridiem = '';
    if (preg_match('/(?<!\d)(\d{1,2})\s*[:hH.]\s*(\d{2})(?!\d)\s*(a\.?m\.?|p\.?m\.?)?/i', $text, $m) === 1) {
        // 16:00, 16h00, 16.00, 9h30, 4:00 PM
        $hour = (int) $m[1];
        $minute = (int) $m[2];
        $meridiem = isset($m[3]) ? strtolower(str_replace('.', '', $m[3])) : '';
    } elseif (preg_match('/(?<!\d)(\d{1,2})(\d{2})(?!\d)/', $text, $m) === 1) {
        // 1600, 0930
        $hour = (int) $m[1];
        $minute = (int) $m[2];
    } elseif (preg_match('/(?<!\d)(\d{1,2})\s*(?:h\b|(a\.?m\.?|p\.?m\.?))/i', $text, $m) === 1) {
        // 16h, 4 PM
        $hour = (int) $m[1];
        $meridiem = isset($m[2]) ? strtolower(str_replace('.', '', $m[2])) : '';
    }
    if ($hour === null) {
        return $text;
    }
    if ($meridiem === 'pm' && $hour < 12) {
        $hour += 12;
    } elseif ($meridiem === 'am' && $hour === 12) {
        $hour = 0;
    }
    if ($hour > 23 || $minute > 59) {
        return $text;
    }

    return sprintf('%02d:%02d', $hour, $minute);
}

/**
 * Weekday position (Monday = 1 ... Sunday = 7). 8 when the day is unknown.
 */
function intersoccer_brp_weekday_order($day) {
    $day = trim((string) $day);
    if ($day !== '' && function_exists('intersoccer_normalize_weekday_token')) {
        $english = intersoccer_normalize_weekday_token($day);
        if ($english) {
            $day = (string) $english;
        }
    }
    $order = [
        'monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4,
        'friday' => 5, 'saturday' => 6, 'sunday' => 7,
    ];

    return $order[strtolower($day)] ?? 8;
}

/**
 * Whether a booking line is a girls-only course or camp.
 *
 * The girls_only flag comes first: the roster girls_only column, then the
 * language-neutral line meta, then the pa_girls-only attribute. The name
 * (activity type or product name, EN/FR/DE) is only used when no flag is
 * stored. The summary keys courses by slot only, so girls courses fold into
 * the main course at the same venue, day and start time.
 *
 * @param array<string,mixed> $row    Booking report row.
 * @param array<string,mixed> $roster Roster row for the line, if any.
 * @param array<string,mixed> $meta   Order line meta.
 * @return bool
 */
function intersoccer_brp_row_is_girls_only(array $row, array $roster, array $meta) {
    $truthy = static function ($value) {
        if (is_array($value)) {
            $value = reset($value);
        }
        if ($value === true || $value === 1 || (string) $value === '1') {
            return true;
        }
        $value = strtolower(trim((string) $value));
        if (function_exists('intersoccer_pa_girls_only_slug_is_yes') && intersoccer_pa_girls_only_slug_is_yes($value)) {
            return true;
        }
        return in_array($value, ['girls-only', 'yes', 'girls'], true);
    };
    $explicit_no = static function ($value) {
        return in_array(strtolower(trim((string) $value)), ['no', 'mixed', 'false'], true);
    };

    $roster_flag = $roster['girls_only'] ?? null;
    if ($roster_flag !== null && $roster_flag !== '') {
        if ($truthy($roster_flag)) {
            return true;
        }
        if ($explicit_no($roster_flag)) {
            return false;
        }
        // A stored 0 on the roster is not decisive (legacy rows); keep looking.
    }
    foreach (['_intersoccer_canonical_girls_only', 'Girls Only', 'girls_only', 'pa_girls-only', 'attribute_pa_girls-only', 'girls-only', 'pa_girls_only', 'attribute_pa_girls_only'] as $key) {
        if (!array_key_exists($key, $meta) || $meta[$key] === '' || $meta[$key] === null) {
            continue;
        }
        if ($truthy($meta[$key])) {
            return true;
        }
        if ($explicit_no($meta[$key])) {
            return false;
        }
    }

    if (!function_exists('intersoccer_text_indicates_girls_only')) {
        return false;
    }
    foreach ([$roster['activity_type'] ?? '', $meta['Activity Type'] ?? '', $row['activity_type'] ?? '', $roster['product_name'] ?? '', $row['class_name'] ?? '', $row['order_item_name'] ?? ''] as $text) {
        if ($text !== '' && intersoccer_text_indicates_girls_only($text)) {
            return true;
        }
    }

    return false;
}

/**
 * Summary tables for the Excel Summary sheet and the optional on-screen view.
 *
 * @param array<int,array<string,mixed>> $rows Enriched rows.
 * @return array<string,mixed>
 */
function intersoccer_brp_build_summary(array $rows) {
    $groups = [
        'by_group' => [],
        'by_venue' => [],
        'courses' => [],
        'camps' => [],
    ];
    $add = static function (array &$bucket, $key, array $labels, array $row) {
        if (!isset($bucket[$key])) {
            $bucket[$key] = ['labels' => $labels, 'rows' => [], 'lines' => 0, 'cancelled' => 0, 'net' => 0.0];
        }
        if (intersoccer_brp_row_is_cancelled($row)) {
            $bucket[$key]['cancelled']++;
            return;
        }
        $bucket[$key]['rows'][] = ['child_key' => (string) ($row['child_key'] ?? '')];
        $bucket[$key]['lines']++;
        $bucket[$key]['net'] += intersoccer_brp_row_net($row);
    };

    $all = [];
    foreach ($rows as $row) {
        $venue = (string) ($row['_brp_venue'] ?? '');
        $venue = $venue !== '' ? $venue : __('No venue', 'intersoccer-reports-rosters');
        $group = (string) ($row['venue_group'] ?? '');
        $group = $group !== '' ? $group : $venue;
        $add($groups['by_group'], $group, [$group], $row);
        $add($groups['by_venue'], $group . "\x1f" . $venue, [$group, $venue], $row);
        $activity = (string) ($row['_brp_activity'] ?? '');
        if ($activity === 'course') {
            // Course slot = venue (English) + course day + start time. The product
            // name is left out, so a girls course folds into the main course.
            $day = trim((string) ($row['course_day'] ?? ''));
            $english_day = $day !== '' && function_exists('intersoccer_normalize_weekday_token') ? intersoccer_normalize_weekday_token($day) : null;
            $labels = [$venue, $english_day ? (string) $english_day : $day, intersoccer_brp_start_time($row['time_slot'] ?? '')];
            $add($groups['courses'], implode("\x1f", $labels), $labels, $row);
        } elseif ($activity === 'camp') {
            $labels = [(string) ($row['camp_week'] ?? ''), $venue, (string) ($row['camp_length'] ?? ''), (string) ($row['camp_type'] ?? '')];
            $add($groups['camps'], implode("\x1f", $labels), $labels, $row);
        }
        $add($all, '', [], $row);
    }

    $finish = static function (array $bucket) {
        $out = [];
        foreach ($bucket as $entry) {
            $out[] = array_merge($entry['labels'], [
                intersoccer_brp_unique_children($entry['rows']),
                (int) $entry['lines'],
                (int) $entry['cancelled'],
                round((float) $entry['net'], 2),
            ]);
        }
        usort($out, static function ($a, $b) {
            $n = count($a) - 4;
            for ($i = 0; $i < $n; $i++) {
                $c = strnatcasecmp((string) $a[$i], (string) $b[$i]);
                if ($c !== 0) {
                    return $c;
                }
            }
            return 0;
        });
        return $out;
    };

    $all_entry = $all[''] ?? ['rows' => [], 'lines' => 0, 'cancelled' => 0, 'net' => 0.0];

    $courses = $finish($groups['courses']);
    usort($courses, static function ($a, $b) {
        $c = strnatcasecmp((string) $a[0], (string) $b[0]);
        if ($c !== 0) {
            return $c;
        }
        $c = intersoccer_brp_weekday_order($a[1]) <=> intersoccer_brp_weekday_order($b[1]);
        if ($c !== 0) {
            return $c;
        }
        return strcmp((string) $a[2], (string) $b[2]);
    });

    return [
        'by_group' => $finish($groups['by_group']),
        'by_venue' => $finish($groups['by_venue']),
        'courses' => $courses,
        'camps' => $finish($groups['camps']),
        'total' => [
            intersoccer_brp_unique_children($all_entry['rows']),
            (int) $all_entry['lines'],
            (int) $all_entry['cancelled'],
            round((float) $all_entry['net'], 2),
        ],
    ];
}

/**
 * Read the data the planning fields need, for the rows in a report. Read-only.
 *
 * @param array<int,array<string,mixed>> $rows
 * @return array<string,mixed>
 */
function intersoccer_brp_load_context(array $rows) {
    global $wpdb;
    $context = [
        'roster' => [],
        'item_meta' => [],
        'order_status' => [],
        'order_customer' => [],
        'item_refund_dates' => [],
        'order_refund_dates' => [],
        'venue_groups' => intersoccer_brp_get_venue_groups(),
    ];
    if (!isset($wpdb) || !is_object($wpdb)) {
        return $context;
    }
    if (!function_exists('intersoccer_roster_report_collect_player_alias_keys')) {
        $loader = dirname(__FILE__) . '/roster-report-loader.php';
        if (is_readable($loader)) {
            require_once $loader;
        }
    }

    $item_ids = [];
    $order_ids = [];
    foreach ($rows as $row) {
        $item_id = intersoccer_brp_row_item_id($row);
        if ($item_id > 0) {
            $item_ids[$item_id] = $item_id;
        }
        $order_id = (int) ($row['order_id'] ?? 0);
        if ($order_id > 0) {
            $order_ids[$order_id] = $order_id;
        }
    }
    $item_ids = array_values($item_ids);
    $order_ids = array_values($order_ids);

    // The child key lookups resolve the customer of a line whose roster row
    // has none. Load every order's customer here in one batch, so that lookup
    // never runs a query per row.
    if ($order_ids !== [] && function_exists('intersoccer_roster_report_prime_order_customer_ids')) {
        intersoccer_roster_report_prime_order_customer_ids($order_ids);
    }

    $in = static function (array $ids) {
        return implode(',', array_map('intval', $ids));
    };

    // Roster rows by order line.
    $table = $wpdb->prefix . 'intersoccer_rosters';
    $columns = (array) $wpdb->get_col("DESCRIBE {$table}", 0);
    if ($columns !== [] && $item_ids !== []) {
        $wanted = [
            'order_id', 'order_item_id', 'first_name', 'last_name', 'player_first_name', 'player_last_name',
            'venue', 'course_day', 'times', 'course_times', 'camp_times', 'camp_terms', 'age_group', 'season',
            'start_date', 'end_date', 'activity_type', 'customer_id', 'player_index', 'is_placeholder',
            'girls_only', 'product_name',
        ];
        $select = array_values(array_intersect($wanted, $columns));
        $placeholder_sql = in_array('is_placeholder', $columns, true) ? ' AND (is_placeholder = 0 OR is_placeholder IS NULL)' : '';
        foreach (array_chunk($item_ids, 500) as $chunk) {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer list
            $found = $wpdb->get_results(
                'SELECT ' . implode(', ', $select) . " FROM {$table} WHERE order_item_id IN (" . $in($chunk) . "){$placeholder_sql} ORDER BY id ASC",
                ARRAY_A
            );
            foreach ((array) $found as $roster_row) {
                $item_id = (int) ($roster_row['order_item_id'] ?? 0);
                if ($item_id > 0 && !isset($context['roster'][$item_id])) {
                    $context['roster'][$item_id] = $roster_row;
                }
            }
        }
    }
    if ($context['roster'] !== [] && function_exists('intersoccer_roster_report_reset_idx_name_collision_state')) {
        intersoccer_roster_report_reset_idx_name_collision_state();
        if (function_exists('intersoccer_roster_report_note_idx_name_for_collision_detection')) {
            foreach ($context['roster'] as $roster_row) {
                intersoccer_roster_report_note_idx_name_for_collision_detection($roster_row);
            }
        }
    }

    // Line meta the planning fields read.
    $meta_keys = [
        'assigned_player_id', 'assigned_player', 'Season', 'pa_program-season', 'attribute_pa_program-season',
        'pa_camp-terms', 'attribute_pa_camp-terms', 'Camp Terms', 'pa_course-day', 'attribute_pa_course-day', 'Course Day',
        'pa_course-times', 'attribute_pa_course-times', 'Course Times', 'pa_camp-times', 'attribute_pa_camp-times', 'Camp Times',
        'Start Date', '_course_start_date',
        '_intersoccer_canonical_girls_only', 'Girls Only', 'girls_only', 'pa_girls-only', 'attribute_pa_girls-only',
        'girls-only', 'pa_girls_only', 'attribute_pa_girls_only', 'Activity Type',
    ];
    $meta_in = implode(',', array_map(static function ($k) use ($wpdb) {
        return "'" . esc_sql($k) . "'";
    }, $meta_keys));
    foreach (array_chunk($item_ids, 500) as $chunk) {
        $found = $wpdb->get_results(
            "SELECT order_item_id, meta_key, meta_value FROM {$wpdb->prefix}woocommerce_order_itemmeta WHERE order_item_id IN (" . $in($chunk) . ") AND meta_key IN ({$meta_in})",
            ARRAY_A
        );
        foreach ((array) $found as $meta_row) {
            $context['item_meta'][(int) $meta_row['order_item_id']][(string) $meta_row['meta_key']] = (string) $meta_row['meta_value'];
        }
    }

    foreach (array_chunk($order_ids, 500) as $chunk) {
        $found = $wpdb->get_results(
            "SELECT ID, post_status FROM {$wpdb->posts} WHERE ID IN (" . $in($chunk) . ')',
            ARRAY_A
        );
        foreach ((array) $found as $order_row) {
            $context['order_status'][(int) $order_row['ID']] = (string) $order_row['post_status'];
        }
        $found = $wpdb->get_results(
            "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_customer_user' AND post_id IN (" . $in($chunk) . ')',
            ARRAY_A
        );
        foreach ((array) $found as $meta_row) {
            $context['order_customer'][(int) $meta_row['post_id']] = (int) $meta_row['meta_value'];
        }

        // Refunds: latest refund date per order, and per line when the refund names the line.
        $refunds = $wpdb->get_results(
            "SELECT ID, post_parent, post_date FROM {$wpdb->posts} WHERE post_type = 'shop_order_refund' AND post_parent IN (" . $in($chunk) . ')',
            ARRAY_A
        );
        $refund_dates = [];
        foreach ((array) $refunds as $refund) {
            $date = intersoccer_brp_ymd($refund['post_date'] ?? '');
            $parent = (int) ($refund['post_parent'] ?? 0);
            if ($date === '' || $parent <= 0) {
                continue;
            }
            $refund_dates[(int) $refund['ID']] = $date;
            if (!isset($context['order_refund_dates'][$parent]) || $context['order_refund_dates'][$parent] < $date) {
                $context['order_refund_dates'][$parent] = $date;
            }
        }
        if ($refund_dates !== []) {
            $found = $wpdb->get_results(
                "SELECT oi.order_id AS refund_id, oim.meta_value AS item_id
                 FROM {$wpdb->prefix}woocommerce_order_items oi
                 INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta oim ON oi.order_item_id = oim.order_item_id AND oim.meta_key = '_refunded_item_id'
                 WHERE oi.order_id IN (" . $in(array_keys($refund_dates)) . ')',
                ARRAY_A
            );
            foreach ((array) $found as $link) {
                $item_id = (int) ($link['item_id'] ?? 0);
                $date = $refund_dates[(int) ($link['refund_id'] ?? 0)] ?? '';
                if ($item_id <= 0 || $date === '') {
                    continue;
                }
                if (!isset($context['item_refund_dates'][$item_id]) || $context['item_refund_dates'][$item_id] < $date) {
                    $context['item_refund_dates'][$item_id] = $date;
                }
            }
        }
    }

    return $context;
}

/**
 * Cancelled-order rows for the same booking-date filter, flagged. Their
 * amounts never reach the report totals.
 *
 * @return array<int,array<string,mixed>>
 */
function intersoccer_brp_load_cancelled_rows($start_date, $end_date, $year) {
    if (!function_exists('intersoccer_oop_get_financial_report_service')) {
        return [];
    }
    try {
        $result = intersoccer_oop_get_financial_report_service()->getFinancialBookingReport(
            (string) $start_date,
            (string) $end_date,
            (string) $year,
            '',
            ['post_date_statuses' => ['wc-cancelled']]
        );
    } catch (\Throwable $e) {
        error_log('InterSoccer Booking Report planning: cancelled rows failed - ' . $e->getMessage());
        return [];
    }
    $rows = [];
    foreach ((array) ($result['data'] ?? []) as $row) {
        $row['_brp_cancelled'] = true;
        $rows[] = $row;
    }

    return $rows;
}

/**
 * Merge flagged cancelled rows into the report rows, newest booking first
 * like the report query.
 */
function intersoccer_brp_merge_cancelled_rows(array $rows, array $cancelled) {
    if ($cancelled === []) {
        return $rows;
    }
    foreach ($cancelled as $i => $row) {
        $cancelled[$i]['_brp_cancelled'] = true;
    }
    $merged = array_merge($rows, array_values($cancelled));
    $position = array_flip(array_keys($merged));
    uksort($merged, static function ($a, $b) use ($merged, $position) {
        $da = (string) ($merged[$a]['booked'] ?? '');
        $db = (string) ($merged[$b]['booked'] ?? '');
        if ($da !== $db) {
            return strcmp($db, $da);
        }
        $oa = (int) ($merged[$a]['order_id'] ?? 0);
        $ob = (int) ($merged[$b]['order_id'] ?? 0);
        if ($oa !== $ob) {
            return $ob <=> $oa;
        }
        return $position[$a] <=> $position[$b];
    });

    return array_values($merged);
}

/**
 * Whether a download or screen asks for any planning field: a planning column
 * is ticked or a planning option is set. Only then does the export get the
 * Summary sheet; the default download is the plain report.
 *
 * @param string[]            $visible_columns Ticked column keys.
 * @param array<string,mixed> $options         From intersoccer_brp_read_options().
 */
function intersoccer_brp_wants_planning(array $visible_columns, array $options) {
    if (array_intersect($visible_columns, array_keys(intersoccer_brp_planning_columns())) !== []) {
        return true;
    }

    return !empty($options['include_cancelled'])
        || !empty($options['event_from'])
        || !empty($options['event_to'])
        || !empty($options['planning_summary']);
}

/**
 * Booking report plus planning fields and options.
 *
 * With every option off, rows, totals and Revenue by Type are the plain
 * booking report's; only Event Start Date and the new keys are filled.
 *
 * @param array<string,mixed> $report_data From intersoccer_get_financial_booking_report().
 * @param array<string,mixed> $options     From intersoccer_brp_read_options().
 * @param array|null          $context     Test seam; loaded from the database when null.
 * @return array<string,mixed>
 */
function intersoccer_brp_apply(array $report_data, array $options, $start_date = '', $end_date = '', $year = '', $context = null) {
    $rows = (array) ($report_data['data'] ?? []);
    if (!empty($options['include_cancelled'])) {
        $cancelled = isset($options['_cancelled_rows']) && is_array($options['_cancelled_rows'])
            ? $options['_cancelled_rows']
            : intersoccer_brp_load_cancelled_rows($start_date, $end_date, $year);
        $rows = intersoccer_brp_merge_cancelled_rows($rows, $cancelled);
    }
    if ($context === null) {
        $context = intersoccer_brp_load_context($rows);
    }
    $rows = intersoccer_brp_enrich_rows($rows, $context);

    // Only a real calendar date counts; an invalid one is ignored, as if not set.
    $event_from = intersoccer_brp_ymd($options['event_from'] ?? '');
    $event_to = intersoccer_brp_ymd($options['event_to'] ?? '');
    $event_filter = $event_from !== '' || $event_to !== '';
    if ($event_filter) {
        $dropped_no_date = 0;
        $rows = intersoccer_brp_filter_by_event_dates($rows, $event_from, $event_to, $dropped_no_date);
        $recomputed = intersoccer_brp_recompute_totals($rows, (array) ($report_data['revenue_by_type'] ?? []));
        $report_data['totals'] = $recomputed['totals'];
        $report_data['revenue_by_type'] = $recomputed['revenue_by_type'];
    }
    $report_data['data'] = $rows;
    $report_data['planning_summary'] = intersoccer_brp_build_summary($rows);

    // Cancelled lines are listed, so Total Bookings counts them, with a
    // "(incl. N cancelled)" note. Money totals keep leaving them out.
    $cancelled_listed = 0;
    foreach ($rows as $row) {
        if (is_array($row) && intersoccer_brp_row_is_cancelled($row)) {
            $cancelled_listed++;
        }
    }
    if ($cancelled_listed > 0) {
        $report_data['totals']['cancelled_listed'] = $cancelled_listed;
        $report_data['totals']['bookings'] = (int) ($report_data['totals']['bookings'] ?? 0) + $cancelled_listed;
    }
    if ($event_filter) {
        $report_data['planning_summary']['event_filter_dropped_no_date'] = (int) $dropped_no_date;
        $options['event_filter_dropped_no_date'] = (int) $dropped_no_date;
    }

    return $report_data;
}

/**
 * Note about the event-date filter, with how many lines it left out for
 * having no event date. Empty when no event-date filter is set.
 *
 * @param array<string,mixed> $summary From intersoccer_brp_build_summary(), after intersoccer_brp_apply().
 * @param array<string,mixed> $options Planning options.
 * @return string
 */
function intersoccer_brp_event_filter_note(array $summary, array $options) {
    $from = intersoccer_brp_ymd($options['event_from'] ?? '');
    $to = intersoccer_brp_ymd($options['event_to'] ?? '');
    if ($from === '' && $to === '') {
        return '';
    }
    if ($from !== '' && $to !== '') {
        $note = sprintf(
            __('Event start date filter: %1$s to %2$s. Lines without an event date are left out.', 'intersoccer-reports-rosters'),
            $from,
            $to
        );
    } elseif ($from !== '') {
        $note = sprintf(
            __('Event start date filter: from %s onwards. Lines without an event date are left out.', 'intersoccer-reports-rosters'),
            $from
        );
    } else {
        $note = sprintf(
            __('Event start date filter: up to %s. Lines without an event date are left out.', 'intersoccer-reports-rosters'),
            $to
        );
    }
    if (isset($summary['event_filter_dropped_no_date'])) {
        $dropped = (int) $summary['event_filter_dropped_no_date'];
        $note .= ' ' . sprintf(
            _n('%d line was left out because it has no event date.', '%d lines were left out because they have no event date.', $dropped, 'intersoccer-reports-rosters'),
            $dropped
        );
    }

    return $note;
}

/**
 * Bookings that averages divide by: Total Bookings minus the listed
 * cancelled lines. With no cancelled lines this is Total Bookings.
 *
 * @param array<string,mixed> $totals
 */
function intersoccer_brp_live_booking_count(array $totals) {
    $bookings = (int) ($totals['bookings'] ?? 0);
    $cancelled = (int) ($totals['cancelled_listed'] ?? 0);

    return max(0, $bookings - $cancelled);
}

/**
 * Average order value: final revenue per live booking.
 *
 * @param array<string,mixed> $totals
 */
function intersoccer_brp_average_order_value(array $totals) {
    $live = intersoccer_brp_live_booking_count($totals);
    if ($live <= 0) {
        return 0.0;
    }

    return (float) ($totals['final_price'] ?? 0) / $live;
}

/**
 * Rows that count in footer money totals: cancelled lines are left out.
 *
 * @param array<int,array<string,mixed>> $rows
 * @return array<int,array<string,mixed>>
 */
function intersoccer_brp_rows_for_money_totals(array $rows) {
    $kept = [];
    foreach ($rows as $index => $row) {
        if (is_array($row) && intersoccer_brp_row_is_cancelled($row)) {
            continue;
        }
        $kept[$index] = $row;
    }

    return $kept;
}

/**
 * Whether a visible "Cancelled" marker is needed for a row. Only when the
 * Order Status column, which already shows the status, is not shown.
 *
 * @param array<string,mixed> $row
 * @param string[]            $visible_columns
 */
function intersoccer_brp_row_needs_cancelled_marker(array $row, array $visible_columns) {
    return intersoccer_brp_row_is_cancelled($row) && !in_array('order_status', (array) $visible_columns, true);
}

/**
 * Cell that carries the "Cancelled" marker: Reference when shown, otherwise
 * the first shown column.
 *
 * @param string[] $visible_columns
 * @return string
 */
function intersoccer_brp_cancelled_marker_column(array $visible_columns) {
    $visible_columns = array_values((array) $visible_columns);
    if (in_array('ref', $visible_columns, true)) {
        return 'ref';
    }

    return (string) ($visible_columns[0] ?? '');
}

/**
 * Text with the cancelled marker in front.
 */
function intersoccer_brp_cancelled_marker_text($value) {
    return '[' . __('Cancelled', 'intersoccer-reports-rosters') . '] ' . (string) $value;
}

/**
 * " (incl. N cancelled)" for the Total Bookings footer, or '' when none.
 *
 * @param array<string,mixed> $totals
 */
function intersoccer_brp_cancelled_included_note(array $totals) {
    $count = (int) ($totals['cancelled_listed'] ?? 0);
    if ($count <= 0) {
        return '';
    }

    return ' ' . sprintf(
        _n('(incl. %d cancelled)', '(incl. %d cancelled)', $count, 'intersoccer-reports-rosters'),
        $count
    );
}

/**
 * Add the Summary sheet to a booking report workbook.
 *
 * @param \PhpOffice\PhpSpreadsheet\Spreadsheet $spreadsheet
 * @param array<string,mixed>                   $summary From intersoccer_brp_build_summary().
 */
function intersoccer_brp_add_summary_sheet($spreadsheet, array $summary, array $options = []) {
    $sheet = $spreadsheet->createSheet();
    // Admin text stays English: the title is wrapped for translation but no
    // translation is shipped for it. An invalid translated title falls back.
    $sheet_title = trim((string) preg_replace('~[\\\\/?*\[\]:]+~', ' ', __('Summary', 'intersoccer-reports-rosters')));
    $sheet_title = trim(intersoccer_brp_cut_text($sheet_title, 31));
    $sheet->setTitle($sheet_title !== '' ? $sheet_title : 'Summary');
    $string = \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING;
    $col = static function ($index) {
        return \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($index);
    };

    $r = 1;
    $sheet->setCellValueExplicit('A' . $r, __('Planning summary', 'intersoccer-reports-rosters'), $string);
    $sheet->getStyle('A' . $r)->getFont()->setBold(true)->setSize(14);
    $r++;
    $notes = [
        __('Pitch-side payments are not recorded by the plugins and are not included.', 'intersoccer-reports-rosters'),
        __('Unique children counts each child once per summary line; a booking line with no child key counts as one child. Booking lines count order lines.', 'intersoccer-reports-rosters'),
        __('Net (CHF) is final price minus the refunds linked to the line, with no zero floor, the same net as Revenue by Type. A refund larger than the line gives a negative net. Cancelled lines are counted separately and add nothing to net.', 'intersoccer-reports-rosters'),
    ];
    $notes[] = __('Refunds are counted against the original booking\'s period, matching the Reimbursement figure; see the Refund date column for refunds made after the selected end date.', 'intersoccer-reports-rosters');
    if (!empty($options['include_cancelled'])) {
        $notes[] = __('Cancelled orders are included in the booking rows, flagged by Order Status.', 'intersoccer-reports-rosters');
    }
    $event_note = intersoccer_brp_event_filter_note($summary, $options);
    if ($event_note !== '') {
        $notes[] = $event_note;
    }
    foreach ($notes as $note) {
        $sheet->setCellValueExplicit('A' . $r, $note, $string);
        $sheet->getStyle('A' . $r)->getFont()->setItalic(true)->setSize(10);
        $r++;
    }

    $count_headers = [
        __('Unique children', 'intersoccer-reports-rosters'),
        __('Booking lines', 'intersoccer-reports-rosters'),
        __('Cancelled lines', 'intersoccer-reports-rosters'),
        __('Net (CHF)', 'intersoccer-reports-rosters'),
    ];
    $sections = [
        [__('By venue group', 'intersoccer-reports-rosters'), [__('Venue group', 'intersoccer-reports-rosters')], $summary['by_group'] ?? []],
        [__('By venue', 'intersoccer-reports-rosters'), [__('Venue group', 'intersoccer-reports-rosters'), __('Venue', 'intersoccer-reports-rosters')], $summary['by_venue'] ?? []],
        [__('Courses by slot', 'intersoccer-reports-rosters'), [__('Venue', 'intersoccer-reports-rosters'), __('Course Day', 'intersoccer-reports-rosters'), __('Start Time', 'intersoccer-reports-rosters')], $summary['courses'] ?? []],
        [__('Camps by week', 'intersoccer-reports-rosters'), [__('Camp Week', 'intersoccer-reports-rosters'), __('Venue', 'intersoccer-reports-rosters'), __('Camp Length (days)', 'intersoccer-reports-rosters'), __('Mini / Full Day', 'intersoccer-reports-rosters')], $summary['camps'] ?? []],
    ];

    $r++;
    $total = $summary['total'] ?? [0, 0, 0, 0.0];
    $headers = array_merge([__('All lines', 'intersoccer-reports-rosters')], $count_headers);
    foreach ($headers as $i => $header) {
        $sheet->setCellValueExplicit($col($i + 1) . $r, $header, $string);
    }
    $sheet->getStyle('A' . $r . ':' . $col(count($headers)) . $r)->getFont()->setBold(true);
    $r++;
    $sheet->setCellValueExplicit('A' . $r, __('Total', 'intersoccer-reports-rosters'), $string);
    foreach (array_values($total) as $i => $value) {
        $sheet->setCellValue($col($i + 2) . $r, $value);
    }
    $sheet->getStyle($col(5) . $r)->getNumberFormat()->setFormatCode('#,##0.00 "CHF"');
    $r += 2;

    $widest = count($headers);
    foreach ($sections as $section) {
        [$title, $label_headers, $lines] = $section;
        $sheet->setCellValueExplicit('A' . $r, $title, $string);
        $sheet->getStyle('A' . $r)->getFont()->setBold(true)->setSize(12);
        $r++;
        $headers = array_merge($label_headers, $count_headers);
        $widest = max($widest, count($headers));
        foreach ($headers as $i => $header) {
            $sheet->setCellValueExplicit($col($i + 1) . $r, $header, $string);
        }
        $range = 'A' . $r . ':' . $col(count($headers)) . $r;
        $sheet->getStyle($range)->getFont()->setBold(true);
        $sheet->getStyle($range)->getFill()
            ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
            ->getStartColor()->setARGB('FFE6F3FF');
        $r++;
        if ($lines === []) {
            $sheet->setCellValueExplicit('A' . $r, __('No lines', 'intersoccer-reports-rosters'), $string);
            $r++;
        }
        $label_count = count($label_headers);
        foreach ($lines as $line) {
            foreach (array_values($line) as $i => $value) {
                if ($i < $label_count) {
                    $sheet->setCellValueExplicit($col($i + 1) . $r, (string) $value, $string);
                } else {
                    $sheet->setCellValue($col($i + 1) . $r, $value);
                }
            }
            $sheet->getStyle($col($label_count + 4) . $r)->getNumberFormat()->setFormatCode('#,##0.00 "CHF"');
            $r++;
        }
        $r++;
    }

    for ($i = 1; $i <= $widest; $i++) {
        $sheet->getColumnDimension($col($i))->setAutoSize(true);
    }
    $spreadsheet->setActiveSheetIndex(0);

    return $sheet;
}

/**
 * On-screen planning summary (venue group and venue tables).
 */
function intersoccer_brp_render_summary_html(array $summary, array $options = []) {
    $sections = [
        [__('By venue group', 'intersoccer-reports-rosters'), [__('Venue group', 'intersoccer-reports-rosters')], $summary['by_group'] ?? []],
        [__('By venue', 'intersoccer-reports-rosters'), [__('Venue group', 'intersoccer-reports-rosters'), __('Venue', 'intersoccer-reports-rosters')], $summary['by_venue'] ?? []],
    ];
    $count_headers = [
        __('Unique children', 'intersoccer-reports-rosters'),
        __('Booking lines', 'intersoccer-reports-rosters'),
        __('Cancelled lines', 'intersoccer-reports-rosters'),
        __('Net (CHF)', 'intersoccer-reports-rosters'),
    ];
    $html = '<div class="intersoccer-planning-summary" style="margin:15px 0;">';
    $html .= '<h3>' . esc_html__('Planning summary', 'intersoccer-reports-rosters') . '</h3>';
    $html .= '<p><em>' . esc_html__('Pitch-side payments are not recorded by the plugins and are not included. Course and camp breakdowns are in the Excel export.', 'intersoccer-reports-rosters') . '</em></p>';
    $html .= '<p><em>' . esc_html__('Refunds are counted against the original booking\'s period, matching the Reimbursement figure; see the Refund date column for refunds made after the selected end date.', 'intersoccer-reports-rosters') . '</em></p>';
    $event_note = intersoccer_brp_event_filter_note($summary, $options);
    if ($event_note !== '') {
        $html .= '<p><em>' . esc_html($event_note) . '</em></p>';
    }
    foreach ($sections as $section) {
        [$title, $label_headers, $lines] = $section;
        $html .= '<h4>' . esc_html($title) . '</h4><table class="widefat striped" style="max-width:900px;"><thead><tr>';
        foreach (array_merge($label_headers, $count_headers) as $header) {
            $html .= '<th>' . esc_html($header) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        $label_count = count($label_headers);
        foreach ($lines as $line) {
            $html .= '<tr>';
            foreach (array_values($line) as $i => $value) {
                $text = $i === $label_count + 3 ? number_format((float) $value, 2) : (string) $value;
                $html .= '<td>' . esc_html($text) . '</td>';
            }
            $html .= '</tr>';
        }
        if ($lines === []) {
            $html .= '<tr><td colspan="' . (int) ($label_count + 4) . '">' . esc_html__('No lines', 'intersoccer-reports-rosters') . '</td></tr>';
        }
        $html .= '</tbody></table>';
    }
    $html .= '</div>';

    return $html;
}

/**
 * Venues offered in the venue group screen: English venue terms plus any
 * venue already saved.
 *
 * @return string[]
 */
function intersoccer_brp_known_venues() {
    $names = [];
    if (function_exists('get_terms')) {
        $default_lang = function_exists('wpml_get_default_language') ? wpml_get_default_language() : null;
        $current_lang = function_exists('wpml_get_current_language') ? wpml_get_current_language() : null;
        if ($default_lang && $current_lang && $default_lang !== $current_lang) {
            do_action('wpml_switch_language', $default_lang);
        }
        try {
            $terms = get_terms(['taxonomy' => 'pa_intersoccer-venues', 'hide_empty' => false]);
        } finally {
            if ($default_lang && $current_lang && $default_lang !== $current_lang) {
                do_action('wpml_switch_language', $current_lang);
            }
        }
        if (is_array($terms)) {
            foreach ($terms as $term) {
                if (is_object($term) && isset($term->name)) {
                    $names[intersoccer_brp_venue_key($term->name)] = (string) $term->name;
                }
            }
        }
    }
    foreach (intersoccer_brp_get_venue_groups() as $key => $entry) {
        if (!isset($names[$key])) {
            $names[$key] = $entry['venue'];
        }
    }
    natcasesort($names);

    return array_values($names);
}

/**
 * Who may view venue groups: the same people as Booking Reports.
 */
function intersoccer_brp_user_can_manage_venue_groups() {
    if (function_exists('intersoccer_user_can_use_booking_reports')) {
        return (bool) intersoccer_user_can_use_booking_reports();
    }

    return current_user_can('manage_options');
}

/**
 * Who may save venue groups: administrators only (manage_options).
 */
function intersoccer_brp_user_can_save_venue_groups() {
    return (bool) current_user_can('manage_options');
}

/**
 * Save the venue groups form, then redirect back to the screen so a refresh
 * does not post the form again. Runs on admin_init, before any output.
 */
function intersoccer_brp_handle_venue_groups_save() {
    if (!isset($_POST['intersoccer_brp_venue_groups_submit'])) {
        return;
    }
    if (!isset($_GET['page']) || sanitize_key(wp_unslash($_GET['page'])) !== 'intersoccer-venue-groups') {
        return;
    }
    if (!intersoccer_brp_user_can_save_venue_groups()) {
        wp_die(esc_html__('You do not have sufficient permissions to save venue groups.', 'intersoccer-reports-rosters'), '', ['response' => 403]);
    }
    check_admin_referer('intersoccer_brp_venue_groups', 'intersoccer_brp_venue_groups_nonce');
    $venues = isset($_POST['brp_venue']) ? (array) wp_unslash($_POST['brp_venue']) : [];
    $groups = isset($_POST['brp_group']) ? (array) wp_unslash($_POST['brp_group']) : [];
    update_option(INTERSOCCER_BRP_VENUE_GROUPS_OPTION, intersoccer_brp_sanitize_venue_groups($venues, $groups), false);
    wp_safe_redirect(add_query_arg(['page' => 'intersoccer-venue-groups', 'brp_saved' => '1'], admin_url('admin.php')));
    exit;
}
if (function_exists('add_action')) {
    add_action('admin_init', 'intersoccer_brp_handle_venue_groups_save');
}

/**
 * Admin screen: Reports and Rosters > Venue groups.
 */
function intersoccer_brp_render_venue_groups_page() {
    if (!intersoccer_brp_user_can_manage_venue_groups()) {
        wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'intersoccer-reports-rosters'));
    }

    // Saving happens on admin_init and ends in a redirect; this screen only shows the result.
    $saved = isset($_GET['brp_saved']) && (string) wp_unslash($_GET['brp_saved']) === '1';
    $can_save = intersoccer_brp_user_can_save_venue_groups();

    $map = intersoccer_brp_get_venue_groups();
    $venues = intersoccer_brp_known_venues();
    $group_names = [];
    foreach ($map as $entry) {
        $group_names[$entry['group']] = true;
    }
    ?>
    <div class="wrap">
        <h1><?php esc_html_e('Venue groups', 'intersoccer-reports-rosters'); ?></h1>
        <p><?php esc_html_e('Group venues for the Booking Report planning columns and Summary sheet. Leave a group empty to keep the venue on its own. Venue names are shown in English; French and German spellings of the same venue are folded into the English name.', 'intersoccer-reports-rosters'); ?></p>
        <?php if (!$can_save) : ?>
            <div class="notice notice-info"><p><?php esc_html_e('You can view venue groups. Only an administrator can change them.', 'intersoccer-reports-rosters'); ?></p></div>
        <?php endif; ?>
        <?php if ($saved) : ?>
            <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Venue groups saved.', 'intersoccer-reports-rosters'); ?></p></div>
        <?php endif; ?>
        <form method="post">
            <?php wp_nonce_field('intersoccer_brp_venue_groups', 'intersoccer_brp_venue_groups_nonce'); ?>
            <datalist id="intersoccer-brp-group-names">
                <?php foreach (array_keys($group_names) as $group_name) : ?>
                    <option value="<?php echo esc_attr($group_name); ?>"></option>
                <?php endforeach; ?>
            </datalist>
            <table class="widefat striped" style="max-width:700px;">
                <thead>
                    <tr>
                        <th><?php esc_html_e('Venue', 'intersoccer-reports-rosters'); ?></th>
                        <th><?php esc_html_e('Group', 'intersoccer-reports-rosters'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($venues as $venue) : ?>
                        <?php $key = intersoccer_brp_venue_key($venue); ?>
                        <tr>
                            <td><?php echo esc_html($venue); ?><input type="hidden" name="brp_venue[]" value="<?php echo esc_attr($venue); ?>" /></td>
                            <td><input type="text" name="brp_group[]" list="intersoccer-brp-group-names" class="regular-text" value="<?php echo esc_attr(isset($map[$key]) ? $map[$key]['group'] : ''); ?>" /></td>
                        </tr>
                    <?php endforeach; ?>
                    <tr>
                        <td><input type="text" name="brp_venue[]" class="regular-text" placeholder="<?php esc_attr_e('Other venue name', 'intersoccer-reports-rosters'); ?>" /></td>
                        <td><input type="text" name="brp_group[]" list="intersoccer-brp-group-names" class="regular-text" /></td>
                    </tr>
                </tbody>
            </table>
            <?php if ($can_save) : ?>
                <p class="submit">
                    <button type="submit" name="intersoccer_brp_venue_groups_submit" value="1" class="button button-primary"><?php esc_html_e('Save venue groups', 'intersoccer-reports-rosters'); ?></button>
                </p>
            <?php endif; ?>
        </form>
    </div>
    <?php
}
