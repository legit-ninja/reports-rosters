<?php
/**
 * One-click seasonal preset links for existing report filter bars.
 *
 * @package InterSoccer\ReportsRosters\Commercial
 */

defined('ABSPATH') or die('No script kiddies please!');

/**
 * Translate a stored English preset label for display.
 *
 * Definitions keep the English label so tests and stored values stay stable.
 *
 * @param string $label Stored English label.
 * @return string
 */
function intersoccer_commercial_seasonal_preset_display_label($label) {
	switch ((string) $label) {
		case 'Winter Courses':
			return __('Winter Courses', 'intersoccer-reports-rosters');
		case 'Spring Courses':
			return __('Spring Courses', 'intersoccer-reports-rosters');
		case 'Easter Camps':
			return __('Easter Camps', 'intersoccer-reports-rosters');
		default:
			return (string) $label;
	}
}

/**
 * Render Winter Courses, Spring Courses, and Easter Camps links.
 *
 * @param string               $context 'booking' or 'final'.
 * @param array<string,mixed>  $args    Optional page slug and live flag for Final Reports.
 * @return void
 */
function intersoccer_commercial_render_seasonal_preset_links($context, array $args = []) {
	if (!class_exists('\\InterSoccer\\ReportsRosters\\Commercial\\SeasonalPresetResolver')) {
		return;
	}

	$resolver = new \InterSoccer\ReportsRosters\Commercial\SeasonalPresetResolver();
	$context = $context === 'final' ? 'final' : 'booking';

	echo '<div class="filter-row intersoccer-seasonal-presets">';
	if ($context === 'booking') {
		echo '<strong>' . esc_html__('Season presets (opens Final Reports):', 'intersoccer-reports-rosters') . '</strong> ';
	} else {
		echo '<strong>' . esc_html__('Season presets:', 'intersoccer-reports-rosters') . '</strong> ';
	}
	echo '<span class="intersoccer-seasonal-preset-links">';

	foreach (\InterSoccer\ReportsRosters\Commercial\SeasonalPresetResolver::definitions() as $key => $definition) {
		$resolved = $resolver->resolve($key);
		if (!is_array($resolved)) {
			continue;
		}

		if ($context === 'final') {
			$page = isset($args['page']) ? (string) $args['page'] : 'intersoccer-final-reports';
			$query = $resolver->final_report_query_args($resolved);
			$query['page'] = $page;
			if (!empty($args['live'])) {
				$query['live'] = '1';
			}
		} else {
			$query = $resolver->booking_report_query_args($resolved);
			$query['page'] = 'intersoccer-final-reports';
		}

		$url = add_query_arg($query, admin_url('admin.php'));
		printf(
			'<a class="button button-small" href="%1$s">%2$s</a> ',
			esc_url($url),
			esc_html(intersoccer_commercial_seasonal_preset_display_label($definition['label']))
		);
	}

	echo '</span>';
	echo '</div>';
}

/**
 * Booking Report filter-bar presets.
 *
 * @return void
 */
function intersoccer_commercial_render_booking_preset_links() {
	intersoccer_commercial_render_seasonal_preset_links('booking');
}

/**
 * Final Reports filter-bar presets.
 *
 * @param string $page_slug Final Reports page slug.
 * @param bool   $live      Whether the live view is active.
 * @return void
 */
function intersoccer_commercial_render_final_preset_links($page_slug, $live = false) {
	intersoccer_commercial_render_seasonal_preset_links(
		'final',
		[
			'page' => (string) $page_slug,
			'live' => (bool) $live,
		]
	);
}
