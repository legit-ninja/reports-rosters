<?php
/**
 * Camp occupancy admin screen, import, settings, and downloads.
 *
 * Capability matches Booking Reports: administrators and shop managers.
 *
 * @package InterSoccer\ReportsRosters\Commercial
 */

defined('ABSPATH') or die('No script kiddies please!');

/**
 * @return bool
 */
function intersoccer_commercial_current_user_can() {
	if (function_exists('intersoccer_user_can_use_booking_reports')) {
		return (bool) intersoccer_user_can_use_booking_reports();
	}

	return current_user_can('manage_options') || current_user_can('manage_woocommerce');
}

/**
 * @param string $action Nonce action.
 * @return void
 */
function intersoccer_commercial_check_nonce($action) {
	$nonce = '';
	if (isset($_REQUEST['_wpnonce'])) {
		$nonce = function_exists('wp_unslash') ? wp_unslash($_REQUEST['_wpnonce']) : $_REQUEST['_wpnonce'];
	}
	$ok = function_exists('wp_verify_nonce') && wp_verify_nonce($nonce, $action);
	if (!$ok) {
		wp_die(__('The link you followed has expired.', 'intersoccer-reports-rosters'));
	}
}

/**
 * @param string $action
 * @return void
 */
function intersoccer_commercial_nonce_field($action) {
	printf(
		'<input type="hidden" name="_wpnonce" value="%s" />',
		esc_attr(wp_create_nonce($action))
	);
}

/**
 * @return string
 */
function intersoccer_commercial_imported_at() {
	if (function_exists('current_time')) {
		return (string) current_time('mysql');
	}

	return gmdate('Y-m-d H:i:s');
}

/**
 * @return string
 */
function intersoccer_commercial_today() {
	return \InterSoccer\ReportsRosters\Commercial\SeasonalPresetResolver::site_today();
}

/**
 * Read year, season, and region filters from the request.
 *
 * @return array{year:string,season:string,region:string}
 */
function intersoccer_camp_occupancy_request_filters() {
	$year = isset($_GET['year']) ? sanitize_text_field(wp_unslash((string) $_GET['year'])) : '';
	$season = isset($_GET['season']) ? sanitize_text_field(wp_unslash((string) $_GET['season'])) : '';
	$region = isset($_GET['region']) ? sanitize_text_field(wp_unslash((string) $_GET['region'])) : '';
	if ($year !== '' && !preg_match('/^\d{4}$/', $year)) {
		$year = '';
	}

	return [
		'year' => $year,
		'season' => $season,
		'region' => $region,
	];
}

/**
 * @param array<int,array<string,mixed>> $rows
 * @param array{year:string,season:string,region:string} $filters
 * @return array<int,array<string,mixed>>
 */
function intersoccer_camp_occupancy_filter_rows(array $rows, array $filters) {
	$filtered = [];
	foreach ($rows as $row) {
		if (!is_array($row)) {
			continue;
		}
		if ($filters['year'] !== '' && substr((string) $row['week_start'], 0, 4) !== $filters['year']) {
			continue;
		}
		if ($filters['region'] !== '' && strcasecmp((string) $row['region'], $filters['region']) !== 0) {
			continue;
		}
		if ($filters['season'] !== '' && !intersoccer_camp_occupancy_matches_season((string) $row['camp_name'], $filters['season'])) {
			continue;
		}
		$filtered[] = $row;
	}

	return $filtered;
}

/**
 * @param string $camp_name
 * @param string $season_type
 * @return bool
 */
function intersoccer_camp_occupancy_matches_season($camp_name, $season_type) {
	if ($season_type === '') {
		return true;
	}
	if (function_exists('intersoccer_extract_season_type')) {
		$extracted = intersoccer_extract_season_type($camp_name);
		if (is_string($extracted) && $extracted !== '') {
			return strcasecmp($extracted, $season_type) === 0;
		}
	}

	return stripos($camp_name, $season_type) !== false;
}

/**
 * Schedule rows, calculated occupancy rows, and roster rows for the current filters.
 *
 * @return array{schedule:array,occupancy:array,rosters:array,filters:array,settings:array}
 */
function intersoccer_camp_occupancy_report_data() {
	\InterSoccer\ReportsRosters\Commercial\WpdbCampScheduleStore::maybe_install();
	$store = new \InterSoccer\ReportsRosters\Commercial\WpdbCampScheduleStore();
	$schedule = $store->all();
	$source = new \InterSoccer\ReportsRosters\Commercial\CampOccupancyRosterSource();
	$rosters = $source->active_camp_rows();
	$settings = \InterSoccer\ReportsRosters\Commercial\CampOccupancyCalculator::stored_settings();
	$calculator = new \InterSoccer\ReportsRosters\Commercial\CampOccupancyCalculator();
	$occupancy = $calculator->calculate($schedule, $rosters, $settings, intersoccer_commercial_today());
	$filters = intersoccer_camp_occupancy_request_filters();
	$occupancy = intersoccer_camp_occupancy_filter_rows($occupancy, $filters);

	$schedule_filtered = [];
	foreach ($schedule as $row) {
		if ($filters['year'] !== '' && substr((string) $row['week_start'], 0, 4) !== $filters['year']) {
			continue;
		}
		if ($filters['region'] !== '' && strcasecmp((string) $row['region'], $filters['region']) !== 0) {
			continue;
		}
		if ($filters['season'] !== '' && !intersoccer_camp_occupancy_matches_season((string) $row['camp_name'], $filters['season'])) {
			continue;
		}
		$schedule_filtered[] = $row;
	}

	return [
		'schedule' => $schedule_filtered,
		'occupancy' => $occupancy,
		'rosters' => $rosters,
		'filters' => $filters,
		'settings' => $settings,
	];
}

/**
 * Handle import and settings posts. Returns a notice payload for the page.
 *
 * @return array{type:string,message:string,errors:array,rows:array,warnings:array}
 */
function intersoccer_camp_occupancy_handle_post() {
	$notice = [
		'type' => '',
		'message' => '',
		'errors' => [],
		'rows' => [],
		'warnings' => [],
	];
	if (empty($_POST['intersoccer_camp_occupancy_action'])) {
		return $notice;
	}
	if (!intersoccer_commercial_current_user_can()) {
		wp_die(__('You do not have permission to change camp occupancy.', 'intersoccer-reports-rosters'));
	}

	$action = sanitize_text_field(wp_unslash((string) $_POST['intersoccer_camp_occupancy_action']));
	if ($action === 'save_settings') {
		intersoccer_commercial_check_nonce('intersoccer_camp_occupancy_settings');
		$sanitized = \InterSoccer\ReportsRosters\Commercial\CampOccupancyCalculator::sanitize_settings(
			[
				'critical_occupancy_pct' => isset($_POST['critical_occupancy_pct']) ? wp_unslash($_POST['critical_occupancy_pct']) : '',
				'warning_occupancy_pct' => isset($_POST['warning_occupancy_pct']) ? wp_unslash($_POST['warning_occupancy_pct']) : '',
				'lead_time_weeks' => isset($_POST['lead_time_weeks']) ? wp_unslash($_POST['lead_time_weeks']) : '',
			]
		);
		if (!$sanitized['ok']) {
			$notice['type'] = 'error';
			$notice['message'] = __('Settings were not saved.', 'intersoccer-reports-rosters');
			$notice['errors'] = $sanitized['errors'];
			return $notice;
		}
		update_option(
			\InterSoccer\ReportsRosters\Commercial\CampOccupancyCalculator::SETTINGS_OPTION,
			$sanitized['settings']
		);
		$notice['type'] = 'success';
		$notice['message'] = __('Alert settings saved.', 'intersoccer-reports-rosters');
		return $notice;
	}

	if ($action !== 'import') {
		return $notice;
	}

	intersoccer_commercial_check_nonce('intersoccer_camp_occupancy_import');
	\InterSoccer\ReportsRosters\Commercial\WpdbCampScheduleStore::maybe_install();

	if (empty($_FILES['camp_schedule_file']) || !is_array($_FILES['camp_schedule_file'])) {
		$notice['type'] = 'error';
		$notice['message'] = __('Choose a CSV or XLSX file to import.', 'intersoccer-reports-rosters');
		return $notice;
	}

	$file = $_FILES['camp_schedule_file'];
	$name = isset($file['name']) ? (string) $file['name'] : '';
	$tmp = isset($file['tmp_name']) ? (string) $file['tmp_name'] : '';
	$size = isset($file['size']) ? (int) $file['size'] : 0;
	$upload_ok = defined('UPLOAD_ERR_OK') ? UPLOAD_ERR_OK : 0;
	$upload_missing = defined('UPLOAD_ERR_NO_FILE') ? UPLOAD_ERR_NO_FILE : 4;
	$error = isset($file['error']) ? (int) $file['error'] : $upload_missing;
	if ($error !== $upload_ok || $tmp === '' || !is_uploaded_file($tmp)) {
		$notice['type'] = 'error';
		$notice['message'] = __('The upload was rejected.', 'intersoccer-reports-rosters');
		return $notice;
	}
	if ($size <= 0 || $size > 2 * 1024 * 1024) {
		$notice['type'] = 'error';
		$notice['message'] = __('The file must be between 1 byte and 2 MB.', 'intersoccer-reports-rosters');
		return $notice;
	}

	$extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
	$dry_run = !empty($_POST['dry_run']);
	$sheet = new \InterSoccer\ReportsRosters\Commercial\CampScheduleSheet();
	$store = new \InterSoccer\ReportsRosters\Commercial\WpdbCampScheduleStore();
	$imported_at = intersoccer_commercial_imported_at();

	if ($extension === 'csv' || $extension === 'txt') {
		$contents = file_get_contents($tmp);
		if (!is_string($contents)) {
			$notice['type'] = 'error';
			$notice['message'] = __('The uploaded file could not be read.', 'intersoccer-reports-rosters');
			return $notice;
		}
		$result = $sheet->import_csv($contents, $store, $dry_run, $imported_at);
	} elseif ($extension === 'xlsx') {
		$result = $sheet->import_xlsx($tmp, $store, $dry_run, $imported_at);
	} else {
		$notice['type'] = 'error';
		$notice['message'] = __('Upload a CSV or XLSX file.', 'intersoccer-reports-rosters');
		return $notice;
	}

	$notice['errors'] = $result['errors'];
	$notice['rows'] = $result['rows'];
	$notice['warnings'] = $result['warnings'];
	if (!$result['ok']) {
		$notice['type'] = 'error';
		$notice['message'] = __('The sheet was not imported because it has validation errors.', 'intersoccer-reports-rosters');
		return $notice;
	}
	if ($dry_run) {
		$notice['type'] = 'success';
		$notice['message'] = __('Dry run passed. No rows were saved.', 'intersoccer-reports-rosters');
		return $notice;
	}
	$notice['type'] = 'success';
	$notice['message'] = sprintf(
		/* translators: 1: inserted row count, 2: updated row count */
		__('Import finished. Inserted %d row(s). Updated %d row(s).', 'intersoccer-reports-rosters'),
		(int) $result['inserted'],
		(int) $result['updated']
	);

	return $notice;
}

/**
 * Stream occupancy Excel or the anonymized weekly export.
 *
 * @return void
 */
function intersoccer_camp_occupancy_maybe_export() {
	if (empty($_GET['intersoccer_camp_export'])) {
		return;
	}
	$page = isset($_GET['page']) ? sanitize_text_field(wp_unslash((string) $_GET['page'])) : '';
	if ($page !== 'intersoccer-camp-occupancy') {
		return;
	}
	if (!intersoccer_commercial_current_user_can()) {
		wp_die(__('You do not have permission to export this report.', 'intersoccer-reports-rosters'));
	}
	intersoccer_commercial_check_nonce('intersoccer_camp_occupancy_export');

	$which = sanitize_text_field(wp_unslash((string) $_GET['intersoccer_camp_export']));
	$data = intersoccer_camp_occupancy_report_data();

	if ($which === 'occupancy_xlsx') {
		try {
			$excel = new \InterSoccer\ReportsRosters\Commercial\CampOccupancyExcel();
			$binary = $excel->build_binary($data['occupancy']);
		} catch (\Throwable $e) {
			wp_die(__('The occupancy export could not be built.', 'intersoccer-reports-rosters'));
		}
		while (ob_get_level() > 0) {
			ob_end_clean();
		}
		if (function_exists('nocache_headers')) {
			nocache_headers();
		}
		header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
		header('Content-Disposition: attachment; filename="camp-occupancy.xlsx"');
		header('Cache-Control: max-age=0');
		echo $binary;
		exit;
	}

	if ($which !== 'ai_csv' && $which !== 'ai_json') {
		return;
	}

	$export = new \InterSoccer\ReportsRosters\Commercial\AnonymizedWeeklyExport();
	try {
		$rows = $export->build_rows($data['schedule'], $data['rosters'], $data['settings'], intersoccer_commercial_today());
	} catch (\Throwable $e) {
		intersoccer_camp_occupancy_die_anonymized_refusal($e->getMessage());
	}
	$format = $which === 'ai_json' ? 'json' : 'csv';
	$download = $export->download_body($rows, $format);
	if (empty($download['ok']) || $download['body'] === '') {
		intersoccer_camp_occupancy_die_anonymized_refusal(isset($download['message']) ? (string) $download['message'] : '');
	}

	while (ob_get_level() > 0) {
		ob_end_clean();
	}
	if (function_exists('nocache_headers')) {
		nocache_headers();
	}
	if ($format === 'json') {
		header('Content-Type: application/json; charset=utf-8');
		header('Content-Disposition: attachment; filename="anonymized-weekly-summary.json"');
	} else {
		header('Content-Type: text/csv; charset=utf-8');
		header('Content-Disposition: attachment; filename="anonymized-weekly-summary.csv"');
	}
	echo $download['body'];
	exit;
}

/**
 * Stop the anonymized download with an English refusal message.
 *
 * The unknown value is never included. The column name may be named.
 *
 * @param string $reason Internal guard reason.
 * @return void
 */
function intersoccer_camp_occupancy_die_anonymized_refusal($reason) {
	$reason = (string) $reason;
	if (preg_match('/^Export refused: a value is not on the allowed list for column ([a-z_]+)\.$/', $reason, $match)
		&& in_array($match[1], \InterSoccer\ReportsRosters\Commercial\AnonymizedWeeklyExport::allowed_keys(), true)
	) {
		wp_die(
			sprintf(
				/* translators: %s: anonymized export column name */
				__('The anonymized export was refused because a value in column %s is not on the allowed list.', 'intersoccer-reports-rosters'),
				$match[1]
			)
		);
	}

	wp_die(__('The anonymized export was refused.', 'intersoccer-reports-rosters'));
}

/**
 * Translate a stored English season filter value for display.
 *
 * Option values stay English so filters keep matching extracted season types.
 *
 * @param string $season_type Stored English season type.
 * @return string
 */
function intersoccer_camp_occupancy_season_filter_label($season_type) {
	switch ((string) $season_type) {
		case 'Summer':
			return __('Summer', 'intersoccer-reports-rosters');
		case 'Winter':
			return __('Winter', 'intersoccer-reports-rosters');
		case 'Autumn':
			return __('Autumn', 'intersoccer-reports-rosters');
		case 'Spring':
			return __('Spring', 'intersoccer-reports-rosters');
		case 'Easter':
			return __('Easter', 'intersoccer-reports-rosters');
		case 'Halloween':
			return __('Halloween', 'intersoccer-reports-rosters');
		default:
			return (string) $season_type;
	}
}

/**
 * @param string $level
 * @return string
 */
function intersoccer_camp_occupancy_alert_label($level) {
	$labels = [
		'critical' => __('Critical', 'intersoccer-reports-rosters'),
		'warning' => __('Warning', 'intersoccer-reports-rosters'),
		'ok' => __('OK', 'intersoccer-reports-rosters'),
		'not_yet' => __('Not yet in window', 'intersoccer-reports-rosters'),
		'past' => __('Past', 'intersoccer-reports-rosters'),
		'over_capacity' => __('Over capacity', 'intersoccer-reports-rosters'),
		'capacity_unset' => __('Capacity unset', 'intersoccer-reports-rosters'),
	];

	return isset($labels[$level]) ? $labels[$level] : (string) $level;
}

/**
 * Render the Camp occupancy admin page.
 *
 * @return void
 */
function intersoccer_render_camp_occupancy_page() {
	if (!intersoccer_commercial_current_user_can()) {
		wp_die(__('You do not have permission to view camp occupancy.', 'intersoccer-reports-rosters'));
	}

	$notice = intersoccer_camp_occupancy_handle_post();
	$data = intersoccer_camp_occupancy_report_data();
	$filters = $data['filters'];
	$settings = $data['settings'];
	$xlsx_note = \InterSoccer\ReportsRosters\Commercial\CampScheduleSheet::xlsx_supported()
		? __('CSV and XLSX files are accepted.', 'intersoccer-reports-rosters')
		: __('CSV files are accepted. XLSX import is unavailable on this site.', 'intersoccer-reports-rosters');

	$regions = [];
	$store = new \InterSoccer\ReportsRosters\Commercial\WpdbCampScheduleStore();
	foreach ($store->all() as $row) {
		$region = trim((string) $row['region']);
		if ($region !== '' && !in_array($region, $regions, true)) {
			$regions[] = $region;
		}
	}
	sort($regions, SORT_NATURAL | SORT_FLAG_CASE);

	$export_base = [
		'page' => 'intersoccer-camp-occupancy',
		'year' => $filters['year'],
		'season' => $filters['season'],
		'region' => $filters['region'],
		'_wpnonce' => wp_create_nonce('intersoccer_camp_occupancy_export'),
	];
	$excel_url = add_query_arg(array_merge($export_base, ['intersoccer_camp_export' => 'occupancy_xlsx']), admin_url('admin.php'));
	$csv_url = add_query_arg(array_merge($export_base, ['intersoccer_camp_export' => 'ai_csv']), admin_url('admin.php'));
	$json_url = add_query_arg(array_merge($export_base, ['intersoccer_camp_export' => 'ai_json']), admin_url('admin.php'));

	echo '<div class="wrap">';
	echo '<h1>' . esc_html__('Camp occupancy', 'intersoccer-reports-rosters') . '</h1>';
	echo '<p>' . esc_html__('Weekly camp occupancy from the imported schedule and active bookings. Cancelled, refunded, failed, and placeholder bookings are excluded.', 'intersoccer-reports-rosters') . '</p>';

	if ($notice['type'] !== '') {
		$class = $notice['type'] === 'success' ? 'notice-success' : 'notice-error';
		echo '<div class="notice ' . esc_attr($class) . '"><p>' . esc_html($notice['message']) . '</p>';
		if ($notice['errors'] !== []) {
			echo '<ul>';
			foreach ($notice['errors'] as $error) {
				if (is_array($error)) {
					echo '<li>' . esc_html(sprintf(
						/* translators: %d: source sheet row number */
						__('Row %d:', 'intersoccer-reports-rosters'),
						(int) $error['row']
					)) . ' ' . esc_html((string) $error['message']) . '</li>';
				} else {
					echo '<li>' . esc_html((string) $error) . '</li>';
				}
			}
			echo '</ul>';
		}
		if ($notice['warnings'] !== []) {
			echo '<ul>';
			foreach ($notice['warnings'] as $warning) {
				echo '<li>' . esc_html(sprintf(
					/* translators: %d: source sheet row number */
					__('Row %d:', 'intersoccer-reports-rosters'),
					(int) $warning['row']
				)) . ' ' . esc_html((string) $warning['message']) . '</li>';
			}
			echo '</ul>';
		}
		echo '</div>';
	}

	echo '<h2>' . esc_html__('Schedule import', 'intersoccer-reports-rosters') . '</h2>';
	echo '<p>' . esc_html($xlsx_note) . ' ' . esc_html__('Required columns: camp, venue, week start, week end, capacity, price. Optional: region, alert threshold.', 'intersoccer-reports-rosters') . '</p>';
	echo '<form method="post" enctype="multipart/form-data">';
	intersoccer_commercial_nonce_field('intersoccer_camp_occupancy_import');
	echo '<input type="hidden" name="intersoccer_camp_occupancy_action" value="import" />';
	echo '<p><input type="file" name="camp_schedule_file" accept=".csv,.txt,.xlsx" required /></p>';
	echo '<p><label><input type="checkbox" name="dry_run" value="1" /> ' . esc_html__('Dry run (validate only, do not save)', 'intersoccer-reports-rosters') . '</label></p>';
	echo '<p><button type="submit" class="button button-primary">' . esc_html__('Import schedule', 'intersoccer-reports-rosters') . '</button></p>';
	echo '</form>';

	if ($notice['rows'] !== []) {
		echo '<h3>' . esc_html__('Import preview', 'intersoccer-reports-rosters') . '</h3>';
		echo '<table class="widefat striped"><thead><tr>';
		foreach ([
			__('Camp', 'intersoccer-reports-rosters'),
			__('Venue', 'intersoccer-reports-rosters'),
			__('Region', 'intersoccer-reports-rosters'),
			__('Week start', 'intersoccer-reports-rosters'),
			__('Week end', 'intersoccer-reports-rosters'),
			__('Capacity', 'intersoccer-reports-rosters'),
			__('Price', 'intersoccer-reports-rosters'),
			__('Alert threshold', 'intersoccer-reports-rosters'),
		] as $heading) {
			echo '<th>' . esc_html($heading) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ($notice['rows'] as $row) {
			echo '<tr>';
			echo '<td>' . esc_html((string) $row['camp_name']) . '</td>';
			echo '<td>' . esc_html((string) $row['venue']) . '</td>';
			echo '<td>' . esc_html((string) $row['region']) . '</td>';
			echo '<td>' . esc_html((string) $row['week_start']) . '</td>';
			echo '<td>' . esc_html((string) $row['week_end']) . '</td>';
			echo '<td>' . esc_html((string) $row['capacity']) . '</td>';
			echo '<td>' . esc_html((string) $row['price']) . '</td>';
			echo '<td>' . esc_html($row['alert_threshold'] === null ? '' : (string) $row['alert_threshold']) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	echo '<h2>' . esc_html__('Alert settings', 'intersoccer-reports-rosters') . '</h2>';
	echo '<form method="post">';
	intersoccer_commercial_nonce_field('intersoccer_camp_occupancy_settings');
	echo '<input type="hidden" name="intersoccer_camp_occupancy_action" value="save_settings" />';
	echo '<p><label>' . esc_html__('Critical occupancy %', 'intersoccer-reports-rosters') . ' <input type="number" name="critical_occupancy_pct" min="0" max="100" step="0.1" value="' . esc_attr((string) $settings['critical_occupancy_pct']) . '" /></label></p>';
	echo '<p><label>' . esc_html__('Warning occupancy %', 'intersoccer-reports-rosters') . ' <input type="number" name="warning_occupancy_pct" min="0" max="100" step="0.1" value="' . esc_attr((string) $settings['warning_occupancy_pct']) . '" /></label></p>';
	echo '<p><label>' . esc_html__('Lead time (weeks)', 'intersoccer-reports-rosters') . ' <input type="number" name="lead_time_weeks" min="0" max="52" step="1" value="' . esc_attr((string) $settings['lead_time_weeks']) . '" /></label></p>';
	echo '<p><button type="submit" class="button">' . esc_html__('Save settings', 'intersoccer-reports-rosters') . '</button></p>';
	echo '</form>';

	echo '<h2>' . esc_html__('Weekly occupancy', 'intersoccer-reports-rosters') . '</h2>';
	echo '<form method="get">';
	echo '<input type="hidden" name="page" value="intersoccer-camp-occupancy" />';
	echo '<label>' . esc_html__('Year', 'intersoccer-reports-rosters') . ' <input type="number" name="year" value="' . esc_attr($filters['year']) . '" min="2000" max="2100" /></label> ';
	echo '<label>' . esc_html__('Season', 'intersoccer-reports-rosters') . ' <select name="season"><option value="">' . esc_html__('All', 'intersoccer-reports-rosters') . '</option>';
	foreach (['Summer', 'Winter', 'Autumn', 'Spring', 'Easter', 'Halloween'] as $season_type) {
		$selected = $filters['season'] === $season_type ? ' selected="selected"' : '';
		echo '<option value="' . esc_attr($season_type) . '"' . $selected . '>' . esc_html(intersoccer_camp_occupancy_season_filter_label($season_type)) . '</option>';
	}
	echo '</select></label> ';
	echo '<label>' . esc_html__('Region', 'intersoccer-reports-rosters') . ' <select name="region"><option value="">' . esc_html__('All', 'intersoccer-reports-rosters') . '</option>';
	foreach ($regions as $region) {
		$selected = $filters['region'] === $region ? ' selected="selected"' : '';
		echo '<option value="' . esc_attr($region) . '"' . $selected . '>' . esc_html($region) . '</option>';
	}
	echo '</select></label> ';
	echo '<button type="submit" class="button">' . esc_html__('Filter', 'intersoccer-reports-rosters') . '</button>';
	echo '</form>';

	echo '<p>';
	echo '<a class="button" href="' . esc_url($excel_url) . '">' . esc_html__('Export occupancy to Excel', 'intersoccer-reports-rosters') . '</a> ';
	echo '<a class="button button-primary" href="' . esc_url($csv_url) . '">' . esc_html__('Anonymized weekly summary export (no personal data)', 'intersoccer-reports-rosters') . '</a> ';
	echo '<a class="button" href="' . esc_url($json_url) . '">' . esc_html__('Anonymized weekly summary export JSON (no personal data)', 'intersoccer-reports-rosters') . '</a>';
	echo '</p>';

	if ($data['occupancy'] === []) {
		echo '<p>' . esc_html__('No schedule rows match these filters. Import a camp schedule to see occupancy.', 'intersoccer-reports-rosters') . '</p>';
	} else {
		echo '<table class="widefat striped"><thead><tr>';
		foreach ([
			__('Camp', 'intersoccer-reports-rosters'),
			__('Venue', 'intersoccer-reports-rosters'),
			__('Region', 'intersoccer-reports-rosters'),
			__('Week start', 'intersoccer-reports-rosters'),
			__('Week end', 'intersoccer-reports-rosters'),
			__('Booked', 'intersoccer-reports-rosters'),
			__('Capacity', 'intersoccer-reports-rosters'),
			__('Occupancy %', 'intersoccer-reports-rosters'),
			__('Remaining', 'intersoccer-reports-rosters'),
			__('Estimated revenue', 'intersoccer-reports-rosters'),
			__('Actual revenue', 'intersoccer-reports-rosters'),
			__('Alert', 'intersoccer-reports-rosters'),
		] as $heading) {
			echo '<th>' . esc_html($heading) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ($data['occupancy'] as $row) {
			$occupancy = $row['occupancy_pct'] === null ? '—' : (string) $row['occupancy_pct'];
			echo '<tr>';
			echo '<td>' . esc_html((string) $row['camp_name']) . '</td>';
			echo '<td>' . esc_html((string) $row['venue']) . '</td>';
			echo '<td>' . esc_html((string) $row['region']) . '</td>';
			echo '<td>' . esc_html((string) $row['week_start']) . '</td>';
			echo '<td>' . esc_html((string) $row['week_end']) . '</td>';
			echo '<td>' . esc_html((string) $row['booked_count']) . '</td>';
			echo '<td>' . esc_html((string) $row['capacity']) . '</td>';
			echo '<td>' . esc_html($occupancy) . '</td>';
			echo '<td>' . esc_html((string) $row['remaining_seats']) . '</td>';
			echo '<td>' . esc_html((string) $row['estimated_revenue']) . '</td>';
			echo '<td>' . esc_html((string) $row['actual_revenue']) . '</td>';
			echo '<td>' . esc_html(intersoccer_camp_occupancy_alert_label((string) $row['alert_level'])) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	echo '</div>';
}
