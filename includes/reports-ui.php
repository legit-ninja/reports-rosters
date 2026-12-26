<?php
/**
 * InterSoccer Reports - UI Rendering Functions
 *
 * @package InterSoccerReports
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

// Include reports-data.php to access helper functions
require_once plugin_dir_path(__FILE__) . 'reports-data.php';

/**
 * Render the shared empty state partial.
 *
 * @param array $args {
 *     Configuration arguments for the empty state.
 *
 *     @type string $title        Required. Heading text for the empty state.
 *     @type string $message      Required. Descriptive message explaining the empty state.
 *     @type string $icon         Optional. Emoji or dashicon class. Default '📋'.
 *     @type string $variant      Optional. 'empty' | 'no-results' | 'error'. Default 'empty'.
 *     @type string $action_label Optional. Primary action button text.
 *     @type string $action_url   Optional. Primary action button URL.
 *     @type array  $actions      Optional. Additional action links: [ ['label' => '', 'url' => ''], ... ]
 * }
 */
function intersoccer_render_empty_state(array $args) {
    $partial_path = plugin_dir_path(__FILE__) . 'partials/empty-state.php';
    if (is_readable($partial_path)) {
        include $partial_path;
    }
}

/**
 * Render a Final Numbers cell with urgency heatmap styling.
 *
 * @param string $display_text Escaped or plain text to show (will be escaped).
 * @param string $band         Urgency CSS class from intersoccer_reports_urgency_band().
 */
function intersoccer_reports_render_urgency_heat_cell($display_text, $band) {
	$band = (string) $band;
	$label = intersoccer_reports_urgency_band_label($band);
	$aria_label = $label ? sprintf('%s (%s)', $display_text, $label) : $display_text;
	printf(
		'<td class="intersoccer-urgency-heat"><span class="count-number %1$s" aria-label="%3$s" title="%4$s">%2$s</span></td>',
		esc_attr($band),
		esc_html((string) $display_text),
		esc_attr($aria_label),
		esc_attr($label)
	);
}

/**
 * Render the main reports page (Booking Reports hub).
 *
 * Hub tabs: Booking Report + Revenue by Type only.
 * Final Numbers has moved to its own page (intersoccer-final-reports).
 */
function intersoccer_render_reports_page() {
    // Same capability as the Booking Reports menu (administrators and shop managers).
    $can_use_booking_reports = function_exists('intersoccer_user_can_use_booking_reports')
        ? intersoccer_user_can_use_booking_reports()
        : current_user_can('manage_options');
    if (!$can_use_booking_reports) {
        wp_die(__('You do not have sufficient permissions to access this page.', 'intersoccer-reports-rosters'));
    }

    // Enqueue necessary scripts and styles
    wp_enqueue_script('jquery');
    wp_enqueue_script('jquery-ui-datepicker');
    wp_enqueue_style('jquery-ui-css', 'https://code.jquery.com/ui/1.12.1/themes/base/jquery-ui.css');
    // wp_enqueue_script('intersoccer-reports-js', plugin_dir_url(__FILE__) . '../js/reports.js', ['jquery'], '1.3.99', true);

    // Localize script for AJAX - use consistent object name
    wp_localize_script('intersoccer-reports-js', 'intersoccer_reports_ajax', array(
        'ajax_url' => admin_url('admin-ajax.php'),
        'nonce' => wp_create_nonce('intersoccer_reports_nonce')
    ));

    ?>
    <div class="wrap">
        <h1><?php _e('InterSoccer Reports & Rosters', 'intersoccer-reports-rosters'); ?></h1>

        <h2 class="nav-tab-wrapper">
            <a href="#booking-report" class="nav-tab nav-tab-active"><?php _e('Booking Report', 'intersoccer-reports-rosters'); ?></a>
            <a href="#revenue-by-type" class="nav-tab"><?php _e('Revenue by Type', 'intersoccer-reports-rosters'); ?></a>
        </h2>

        <div id="booking-report" class="tab-content">
            <?php intersoccer_render_booking_report_tab(); ?>
        </div>

        <div id="revenue-by-type" class="tab-content" style="display: none;">
            <?php intersoccer_render_revenue_by_type_tab(); ?>
        </div>
    </div>

    <script>
    jQuery(document).ready(function($) {
        $('.nav-tab').click(function(e) {
            e.preventDefault();
            var target = $(this).attr('href');

            $('.nav-tab').removeClass('nav-tab-active');
            $(this).addClass('nav-tab-active');

            $('.tab-content').hide();
            $(target).show();
        });
    });
    </script>
    <?php
}

/**
 * Render the booking report tab
 */
/**
 * Render the standalone Final Reports page (intersoccer-final-reports).
 *
 * This wrapper ensures the page slug is always 'intersoccer-final-reports' and
 * the activity type filter is shown. Called from MenuManager::render_final_reports().
 */
function intersoccer_render_final_reports_standalone_page() {
    intersoccer_render_final_reports_page('intersoccer-final-reports', true);
}

/**
 * Render the Final Reports page.
 *
 * @param string $page_slug               The page slug for form action (default: intersoccer-final-reports).
 * @param bool   $show_activity_filter    Whether to show the activity type dropdown (default: true).
 */
function intersoccer_render_final_reports_page(string $page_slug = 'intersoccer-final-reports', bool $show_activity_filter = true) {
    if (!current_user_can('read')) {
        wp_die(__('You do not have sufficient permissions to access this page.', 'intersoccer-reports-rosters'));
    }

    // Enqueue scripts and localize for AJAX
    wp_enqueue_script('jquery');
    wp_enqueue_script('intersoccer-final-reports-js', '', ['jquery'], '1.0.0', true);
    wp_localize_script('intersoccer-final-reports-js', 'intersoccer_reports_ajax', array(
        'ajax_url' => admin_url('admin-ajax.php'),
        'nonce' => wp_create_nonce('intersoccer_reports_nonce')
    ));

    $year = isset($_GET['year']) ? sanitize_text_field($_GET['year']) : date('Y');
    $activity_type = isset($_GET['activity_type']) ? sanitize_text_field($_GET['activity_type']) : 'Camp';
    $season_type = isset($_GET['season_type']) ? sanitize_text_field($_GET['season_type']) : '';
    $region = isset($_GET['region']) ? sanitize_text_field($_GET['region']) : '';
    $exclude_buyclub = !empty($_GET['exclude_buyclub']);
    $live = !empty($_GET['live']);
    $urgency_only = !empty($_GET['urgency_only']);
    $status_mode = $live ? 'live' : 'final';

    // Form always submits to the Final Reports page to ensure stay-on-page.
    $current_page = $page_slug;
    $show_activity_type_filter = $show_activity_filter;

    // Query unique values for filter dropdowns
    global $wpdb;
    $rosters_table = $wpdb->prefix . 'intersoccer_rosters';
    $year_int = intval($year);

    $final_statuses = function_exists('intersoccer_reports_final_report_order_statuses')
        ? intersoccer_reports_final_report_order_statuses($status_mode)
        : ($live ? ['wc-completed', 'wc-processing'] : ['wc-completed']);
    $final_status_sql = function_exists('intersoccer_reports_sql_in_placeholders')
        ? intersoccer_reports_sql_in_placeholders($final_statuses)
        : '%s';
    
    // Get unique season types for the selected year and activity type
    $season_types_query = $wpdb->prepare(
        "SELECT DISTINCT r.season 
         FROM $rosters_table r
         JOIN {$wpdb->prefix}woocommerce_order_items oi ON r.order_item_id = oi.order_item_id
         JOIN {$wpdb->prefix}posts p ON oi.order_id = p.ID
         WHERE r.activity_type = %s
         AND r.season LIKE %s
         AND p.post_type = 'shop_order'
         AND p.post_status IN ({$final_status_sql})
         AND r.season IS NOT NULL
         AND r.season != ''
         ORDER BY r.season ASC",
        array_merge([$activity_type, '%' . $year_int . '%'], $final_statuses)
    );
    $seasons = $wpdb->get_col($season_types_query);

    if ($activity_type === 'Course' && function_exists('intersoccer_reports_season_label_indicates_camp')) {
        $seasons = array_values(array_filter((array) $seasons, static function ($sn) {
            return !intersoccer_reports_season_label_indicates_camp($sn);
        }));
    }
    
    // Extract unique season types
    $unique_season_types = [];
    foreach ($seasons as $season) {
        $extracted_type = intersoccer_extract_season_type($season);
        if ($extracted_type && !in_array($extracted_type, $unique_season_types)) {
            $unique_season_types[] = $extracted_type;
        }
    }
    sort($unique_season_types);
    if (function_exists('intersoccer_commercial_ensure_final_reports_season_type_option')) {
        $unique_season_types = intersoccer_commercial_ensure_final_reports_season_type_option($unique_season_types, $season_type);
    }
    
    // Region options: canton_region is often empty; region column holds the value (log H1: 0 vs 8).
    $listing_activity_types = function_exists('intersoccer_roster_listing_activity_types')
        ? intersoccer_roster_listing_activity_types(strtolower($activity_type) === 'course' ? 'course' : 'camp')
        : [$activity_type];
    $listing_activity_sql = function_exists('intersoccer_reports_sql_in_placeholders')
        ? intersoccer_reports_sql_in_placeholders($listing_activity_types)
        : '%s';

    $regions_query = $wpdb->prepare(
        "SELECT DISTINCT COALESCE(NULLIF(TRIM(r.canton_region), ''), NULLIF(TRIM(r.region), ''))
         FROM $rosters_table r
         JOIN {$wpdb->prefix}woocommerce_order_items oi ON r.order_item_id = oi.order_item_id
         JOIN {$wpdb->prefix}posts p ON oi.order_id = p.ID
         WHERE r.activity_type IN ({$listing_activity_sql})
         AND r.season LIKE %s
         AND p.post_type = 'shop_order'
         AND p.post_status IN ({$final_status_sql})
         AND COALESCE(NULLIF(TRIM(r.canton_region), ''), NULLIF(TRIM(r.region), '')) IS NOT NULL
         AND COALESCE(NULLIF(TRIM(r.canton_region), ''), NULLIF(TRIM(r.region), '')) != ''
         ORDER BY 1 ASC",
        array_merge($listing_activity_types, ['%' . $year_int . '%'], $final_statuses)
    );
    $regions = $wpdb->get_col($regions_query);
    $regions = array_values(array_filter(array_map('trim', is_array($regions) ? $regions : [])));
    sort($regions, SORT_NATURAL | SORT_FLAG_CASE);

    $report_data = intersoccer_get_final_reports_data($year, $activity_type, $season_type ?: null, $region ?: null, $exclude_buyclub, $live);

    $camp_player_registration_totals = null;
    $course_player_registration_totals = null;
    if ($activity_type === 'Camp' && isset($report_data['__player_registration_totals__'])) {
        $camp_player_registration_totals = $report_data['__player_registration_totals__'];
        unset($report_data['__player_registration_totals__']);
    }
    if ($activity_type === 'Course' && isset($report_data['__player_registration_totals__'])) {
        $course_player_registration_totals = $report_data['__player_registration_totals__'];
        unset($report_data['__player_registration_totals__']);
    }
    $totals = intersoccer_calculate_final_reports_totals($report_data, $activity_type);

    ?>
    <script>
    var intersoccer_reports_ajax = {
        ajax_url: '<?php echo esc_js(admin_url('admin-ajax.php')); ?>',
        nonce: '<?php echo esc_js(wp_create_nonce('intersoccer_reports_nonce')); ?>'
    };
    </script>
    <div class="wrap intersoccer-reports-rosters-final-reports">
        <h1><?php echo $live
            ? esc_html__('Live Numbers Report', 'intersoccer-reports-rosters')
            : esc_html__('Final Numbers Report', 'intersoccer-reports-rosters'); ?></h1>
        <?php
        if ($activity_type === 'Camp' && function_exists('intersoccer_reports_render_camp_missing_dates_notice')) {
            echo intersoccer_reports_render_camp_missing_dates_notice();
        }
        ?>
        <?php if ($live): ?>
            <div class="notice notice-info intersoccer-live-notice">
                <p><strong><?php esc_html_e('Live figures (completed + processing)', 'intersoccer-reports-rosters'); ?></strong>
                — <?php esc_html_e('Includes processing orders so enrollment reflects current bookings. Classic Final Reports remain completed-only for historical comparisons.', 'intersoccer-reports-rosters'); ?></p>
            </div>
        <?php else: ?>
            <p><?php _e('Aggregated booking numbers for camps and courses by week, canton, and venue.', 'intersoccer-reports-rosters'); ?></p>
        <?php endif; ?>

        <?php
        if (function_exists('intersoccer_commercial_render_final_preset_links')) {
            intersoccer_commercial_render_final_preset_links($current_page, $live);
        }
        ?>

        <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" class="intersoccer-filter-toolbar">
            <input type="hidden" name="page" value="<?php echo esc_attr($current_page); ?>" />
            <?php if ($live): ?>
                <input type="hidden" name="live" value="1" />
            <?php endif; ?>
            
            <div class="intersoccer-filter-group">
                <p class="intersoccer-filter-group-label"><?php esc_html_e('Scope', 'intersoccer-reports-rosters'); ?></p>
                <div class="intersoccer-filter-group-fields">
                    <label for="year">
                        <?php _e('Year', 'intersoccer-reports-rosters'); ?>
                        <input type="number" name="year" id="year" value="<?php echo esc_attr($year); ?>" min="2020" max="<?php echo date('Y') + 2; ?>" style="width:80px;" />
                    </label>
                    <?php if ($show_activity_type_filter): ?>
                        <label for="activity_type">
                            <?php _e('Activity', 'intersoccer-reports-rosters'); ?>
                            <select name="activity_type" id="activity_type">
                                <option value="Camp" <?php selected($activity_type, 'Camp'); ?>><?php _e('Camp', 'intersoccer-reports-rosters'); ?></option>
                                <option value="Course" <?php selected($activity_type, 'Course'); ?>><?php _e('Course', 'intersoccer-reports-rosters'); ?></option>
                            </select>
                        </label>
                    <?php endif; ?>
                    <label for="season_type">
                        <?php _e('Season', 'intersoccer-reports-rosters'); ?>
                        <select name="season_type" id="season_type">
                            <option value=""><?php _e('All', 'intersoccer-reports-rosters'); ?></option>
                            <?php foreach ($unique_season_types as $st): ?>
                                <option value="<?php echo esc_attr($st); ?>" <?php selected($season_type, $st); ?>><?php echo esc_html($st); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <?php if ($activity_type === 'Camp'): ?>
                        <label for="region">
                            <?php _e('Region', 'intersoccer-reports-rosters'); ?>
                            <select name="region" id="region">
                                <option value=""><?php _e('All', 'intersoccer-reports-rosters'); ?></option>
                                <?php foreach ($regions as $reg): ?>
                                    <option value="<?php echo esc_attr($reg); ?>" <?php selected($region, $reg); ?>><?php echo esc_html($reg); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                    <?php endif; ?>
                </div>
            </div>

            <div class="intersoccer-filter-group">
                <p class="intersoccer-filter-group-label"><?php esc_html_e('Display', 'intersoccer-reports-rosters'); ?></p>
                <div class="intersoccer-filter-group-fields">
                    <label class="intersoccer-checkbox-with-help">
                        <input type="checkbox" name="exclude_buyclub" value="1" <?php checked($exclude_buyclub); ?> />
                        <?php esc_html_e('Exclude BuyClub', 'intersoccer-reports-rosters'); ?>
                        <span class="intersoccer-help-icon" title="<?php esc_attr_e('BuyClub orders have a 100% coupon because they were already paid via buyclub.ch. Exclude them to see only direct WooCommerce payments.', 'intersoccer-reports-rosters'); ?>">?</span>
                    </label>
                    <label>
                        <input type="checkbox" name="urgency_only" value="1" <?php checked($urgency_only); ?> />
                        <?php esc_html_e('Critical + Low only', 'intersoccer-reports-rosters'); ?>
                    </label>
                </div>
            </div>

            <div class="intersoccer-filter-actions">
                <button type="submit" class="button button-primary"><?php _e('Filter', 'intersoccer-reports-rosters'); ?></button>
            </div>
        </form>

        <div class="intersoccer-heatmap-legend" role="list" aria-label="<?php esc_attr_e('Enrollment urgency legend', 'intersoccer-reports-rosters'); ?>">
            <strong><?php esc_html_e('Urgency:', 'intersoccer-reports-rosters'); ?></strong>
            <span class="intersoccer-heatmap-legend-item" role="listitem">
                <span class="intersoccer-heatmap-legend-chip count-critical" aria-hidden="true"></span>
                <?php esc_html_e('Critical ≤7', 'intersoccer-reports-rosters'); ?>
            </span>
            <span class="intersoccer-heatmap-legend-item" role="listitem">
                <span class="intersoccer-heatmap-legend-chip count-low" aria-hidden="true"></span>
                <?php esc_html_e('Low ≤20', 'intersoccer-reports-rosters'); ?>
            </span>
            <span class="intersoccer-heatmap-legend-item" role="listitem">
                <span class="intersoccer-heatmap-legend-chip count-good" aria-hidden="true"></span>
                <?php esc_html_e('Good ≤29', 'intersoccer-reports-rosters'); ?>
            </span>
            <span class="intersoccer-heatmap-legend-item" role="listitem">
                <span class="intersoccer-heatmap-legend-chip count-optimal" aria-hidden="true"></span>
                <?php esc_html_e('Optimal 30+', 'intersoccer-reports-rosters'); ?>
            </span>
        </div>

        <div class="export-section<?php echo $live ? ' intersoccer-export-section-sticky' : ''; ?>">
            <label class="intersoccer-export-checkbox-label"><input type="checkbox" id="final-reports-sync-office365" value="1" /> <?php _e('Also sync to Office 365', 'intersoccer-reports-rosters'); ?></label>
            <button type="button" id="export-final-reports" class="button button-primary button-hero intersoccer-export-btn" <?php echo empty($report_data) ? 'disabled title="' . esc_attr__('No data to export', 'intersoccer-reports-rosters') . '"' : ''; ?>>
                <span class="intersoccer-export-btn-text"><?php echo $live
                    ? esc_html__('Export Live Figures to Excel', 'intersoccer-reports-rosters')
                    : esc_html__('Export to Excel', 'intersoccer-reports-rosters'); ?></span>
                <span class="intersoccer-export-btn-loading" style="display:none;"><span class="dashicons dashicons-update intersoccer-spin-icon"></span> <?php esc_html_e('Exporting…', 'intersoccer-reports-rosters'); ?></span>
            </button>
        </div>

        <?php if (empty($report_data)): ?>
            <?php
            intersoccer_render_empty_state([
                'title'   => __('No data found', 'intersoccer-reports-rosters'),
                'message' => __('No bookings match the selected filters. Try adjusting your filter criteria or selecting a different year.', 'intersoccer-reports-rosters'),
                'icon'    => '📋',
                'variant' => 'no-results',
                'actions' => [
                    [
                        'label' => __('Clear filters', 'intersoccer-reports-rosters'),
                        'url'   => admin_url('admin.php?page=' . $current_page . ($live ? '&live=1' : '')),
                    ],
                    [
                        'label' => sprintf(__('Try %d', 'intersoccer-reports-rosters'), intval($year) - 1),
                        'url'   => admin_url('admin.php?page=' . $current_page . '&year=' . (intval($year) - 1) . ($live ? '&live=1' : '')),
                    ],
                ],
            ]);
            ?>
        <?php else: ?>
            <?php if ($activity_type === 'Camp'): ?>
                <?php
                $camp_grand = function_exists('intersoccer_reports_camp_grand_totals')
                    ? intersoccer_reports_camp_grand_totals($report_data, $urgency_only)
                    : null;
                ?>
                <!-- Camp Report Table (summer camps numbers grid without Pitchside) -->
                <h2 class="intersoccer-camp-section-header"><?php echo esc_html(intersoccer_reports_camp_section_heading($year, $season_type)); ?></h2>
                <details class="intersoccer-help-disclosure">
                    <summary><?php esc_html_e('How to read this table', 'intersoccer-reports-rosters'); ?></summary>
                    <div class="intersoccer-help-disclosure-content">
                        <p><?php esc_html_e('Full Week + BuyClub = All registrations. BuyClub rows are WooCommerce registrations with a 100% coupon (already paid via buyclub.ch)—use "Exclude BuyClub" to omit them.', 'intersoccer-reports-rosters'); ?></p>
                        <p><?php esc_html_e('Individual days (Mon–Fri) are summed separately across the week.', 'intersoccer-reports-rosters'); ?></p>
                        <p><?php esc_html_e('Total min–max: min = Full Week + BuyClub; max = that base plus the weekday with the most single-day bookings.', 'intersoccer-reports-rosters'); ?></p>
                    </div>
                </details>

                <!-- Camp Type Tabs -->
                <div class="intersoccer-camp-type-tabs-wrapper">
                    <div class="intersoccer-camp-type-tabs" role="tablist" aria-label="<?php esc_attr_e('Camp type view', 'intersoccer-reports-rosters'); ?>">
                        <button type="button" id="camp-tab-full-day" class="intersoccer-camp-type-tab active" role="tab" aria-selected="true" aria-controls="camp-table-full-day" data-camp-type="full-day">
                            <?php esc_html_e('Full Day', 'intersoccer-reports-rosters'); ?>
                        </button>
                        <button type="button" id="camp-tab-mini" class="intersoccer-camp-type-tab" role="tab" aria-selected="false" aria-controls="camp-table-mini" data-camp-type="mini">
                            <?php esc_html_e('Mini – Half Day', 'intersoccer-reports-rosters'); ?>
                        </button>
                    </div>
                    <button type="button" id="camp-print-report" class="button intersoccer-print-btn">
                        <span class="dashicons dashicons-printer"></span><?php esc_html_e('Print report', 'intersoccer-reports-rosters'); ?>
                    </button>
                </div>

                <?php // Page-local print styles ensure print hiding works regardless of external CSS load order. ?>
                <style media="print">
                .intersoccer-camp-type-tabs-wrapper,
                .intersoccer-camp-type-tabs,
                .intersoccer-print-btn,
                #camp-print-report {
                    display: none !important;
                }
                .camp-table-panel,
                .camp-table-panel.is-hidden {
                    display: block !important;
                    visibility: visible !important;
                    height: auto !important;
                }
                </style>

                <!-- Full Day Camp Table -->
                <div id="camp-table-full-day" class="camp-table-panel" role="tabpanel" aria-labelledby="camp-tab-full-day">
                <div class="table-responsive">
                <table class="widefat striped camp-reports-table">
                    <thead>
                        <tr class="intersoccer-camp-header-full-day">
                            <th rowspan="2" class="intersoccer-sticky-col intersoccer-sticky-col-canton"><?php esc_html_e('Canton', 'intersoccer-reports-rosters'); ?></th>
                            <th rowspan="2" class="intersoccer-sticky-col intersoccer-sticky-col-venue"><?php esc_html_e('Venue / Week', 'intersoccer-reports-rosters'); ?></th>
                            <th><?php esc_html_e('Full Week', 'intersoccer-reports-rosters'); ?></th>
                            <th><?php esc_html_e('BuyClub', 'intersoccer-reports-rosters'); ?></th>
                            <th><?php esc_html_e('Unknown type', 'intersoccer-reports-rosters'); ?></th>
                            <th><?php esc_html_e('Days unknown', 'intersoccer-reports-rosters'); ?></th>
                            <th><?php esc_html_e('Single-day places', 'intersoccer-reports-rosters'); ?></th>
                            <th colspan="5"><?php esc_html_e('Day slots (not summed)', 'intersoccer-reports-rosters'); ?></th>
                            <th><?php esc_html_e('Total min-max', 'intersoccer-reports-rosters'); ?></th>
                        </tr>
                        <tr class="intersoccer-camp-header-subrow">
                            <th></th><th></th><th></th><th></th><th></th>
                            <th title="<?php esc_attr_e('Monday day slot', 'intersoccer-reports-rosters'); ?>">Mon</th>
                            <th title="<?php esc_attr_e('Tuesday', 'intersoccer-reports-rosters'); ?>">Tue</th>
                            <th title="<?php esc_attr_e('Wednesday', 'intersoccer-reports-rosters'); ?>">Wed</th>
                            <th title="<?php esc_attr_e('Thursday', 'intersoccer-reports-rosters'); ?>">Thu</th>
                            <th title="<?php esc_attr_e('Friday', 'intersoccer-reports-rosters'); ?>">Fri</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($report_data as $week => $cantons): ?>
                            <?php
                            if ($week === '__player_registration_totals__' || !is_array($cantons)) {
                                continue;
                            }
                            $week_venue_rows = [];
                            foreach ($cantons as $canton => $venues) {
                                if (!is_array($venues)) {
                                    continue;
                                }
                                foreach ($venues as $venue => $data) {
                                    if (!is_array($data)) {
                                        continue;
                                    }
                                    if ($urgency_only && function_exists('intersoccer_reports_camp_venue_is_urgent')
                                        && !intersoccer_reports_camp_venue_is_urgent($data)) {
                                        continue;
                                    }
                                    $week_venue_rows[] = [
                                        'canton' => $canton,
                                        'venue' => $venue,
                                        'data' => $data,
                                    ];
                                }
                            }
                            if (empty($week_venue_rows)) {
                                continue;
                            }
                            ?>
                            <tr class="week-header">
                                <td class="intersoccer-sticky-col intersoccer-sticky-col-canton"></td>
                                <td class="intersoccer-sticky-col intersoccer-sticky-col-venue"><?php echo esc_html($week); ?></td>
                                <td colspan="11"></td>
                            </tr>
                            <?php
                            $previous_canton = null;
                            foreach ($week_venue_rows as $venue_row):
                                $canton = $venue_row['canton'];
                                $venue = $venue_row['venue'];
                                $data = $venue_row['data'];
                                $full_day = function_exists('intersoccer_reports_normalize_camp_metrics')
                                    ? intersoccer_reports_normalize_camp_metrics($data['Full Day'] ?? null)
                                    : ($data['Full Day'] ?? []);
                                $is_repeat_canton = ($previous_canton === $canton);
                                ?>
                                <tr>
                                    <td class="intersoccer-sticky-col intersoccer-sticky-col-canton intersoccer-camp-canton-cell<?php echo $is_repeat_canton ? ' canton-repeat' : ' intersoccer-camp-canton-cell--first'; ?>"><?php echo esc_html($canton); ?></td>
                                    <td class="intersoccer-sticky-col intersoccer-sticky-col-venue intersoccer-camp-venue-cell"><?php
                                        echo esc_html($venue);
                                        if (function_exists('intersoccer_reports_camp_venue_metrics_has_deleted_product')
                                            && intersoccer_reports_camp_venue_metrics_has_deleted_product($data)) {
                                            intersoccer_reports_echo_final_deleted_product_marker();
                                        }
                                    ?></td>
                                    <?php intersoccer_reports_echo_camp_metrics_cells($full_day); ?>
                                </tr>
                                <?php $previous_canton = $canton; ?>
                            <?php endforeach; ?>
                        <?php endforeach; ?>

                        <?php if (is_array($camp_grand)) {
                            intersoccer_reports_echo_camp_grand_footer_rows($camp_grand, 'full_day');
                        } ?>
                    </tbody>
                </table>
                </div>
                </div>

                <!-- Mini – Half Day Camp Table -->
                <div id="camp-table-mini" class="camp-table-panel is-hidden" role="tabpanel" aria-labelledby="camp-tab-mini">
                <div class="table-responsive">
                <table class="widefat striped camp-reports-table">
                    <thead>
                        <tr class="intersoccer-camp-header-mini">
                            <th rowspan="2" class="intersoccer-sticky-col intersoccer-sticky-col-canton"><?php esc_html_e('Canton', 'intersoccer-reports-rosters'); ?></th>
                            <th rowspan="2" class="intersoccer-sticky-col intersoccer-sticky-col-venue"><?php esc_html_e('Venue / Week', 'intersoccer-reports-rosters'); ?></th>
                            <th><?php esc_html_e('Full Week', 'intersoccer-reports-rosters'); ?></th>
                            <th><?php esc_html_e('BuyClub', 'intersoccer-reports-rosters'); ?></th>
                            <th><?php esc_html_e('Unknown type', 'intersoccer-reports-rosters'); ?></th>
                            <th><?php esc_html_e('Days unknown', 'intersoccer-reports-rosters'); ?></th>
                            <th><?php esc_html_e('Single-day places', 'intersoccer-reports-rosters'); ?></th>
                            <th colspan="5"><?php esc_html_e('Day slots (not summed)', 'intersoccer-reports-rosters'); ?></th>
                            <th><?php esc_html_e('Total min-max', 'intersoccer-reports-rosters'); ?></th>
                        </tr>
                        <tr class="intersoccer-camp-header-subrow">
                            <th></th><th></th><th></th><th></th><th></th>
                            <th title="<?php esc_attr_e('Monday day slot', 'intersoccer-reports-rosters'); ?>">Mon</th>
                            <th title="<?php esc_attr_e('Tuesday', 'intersoccer-reports-rosters'); ?>">Tue</th>
                            <th title="<?php esc_attr_e('Wednesday', 'intersoccer-reports-rosters'); ?>">Wed</th>
                            <th title="<?php esc_attr_e('Thursday', 'intersoccer-reports-rosters'); ?>">Thu</th>
                            <th title="<?php esc_attr_e('Friday', 'intersoccer-reports-rosters'); ?>">Fri</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($report_data as $week => $cantons): ?>
                            <?php
                            if ($week === '__player_registration_totals__' || !is_array($cantons)) {
                                continue;
                            }
                            $week_venue_rows = [];
                            foreach ($cantons as $canton => $venues) {
                                if (!is_array($venues)) {
                                    continue;
                                }
                                foreach ($venues as $venue => $data) {
                                    if (!is_array($data)) {
                                        continue;
                                    }
                                    if ($urgency_only && function_exists('intersoccer_reports_camp_venue_is_urgent')
                                        && !intersoccer_reports_camp_venue_is_urgent($data)) {
                                        continue;
                                    }
                                    $week_venue_rows[] = [
                                        'canton' => $canton,
                                        'venue' => $venue,
                                        'data' => $data,
                                    ];
                                }
                            }
                            if (empty($week_venue_rows)) {
                                continue;
                            }
                            ?>
                            <tr class="week-header">
                                <td class="intersoccer-sticky-col intersoccer-sticky-col-canton"></td>
                                <td class="intersoccer-sticky-col intersoccer-sticky-col-venue"><?php echo esc_html($week); ?></td>
                                <td colspan="11"></td>
                            </tr>
                            <?php
                            $previous_canton = null;
                            foreach ($week_venue_rows as $venue_row):
                                $canton = $venue_row['canton'];
                                $venue = $venue_row['venue'];
                                $data = $venue_row['data'];
                                $mini = function_exists('intersoccer_reports_normalize_camp_metrics')
                                    ? intersoccer_reports_normalize_camp_metrics($data['Mini - Half Day'] ?? null)
                                    : ($data['Mini - Half Day'] ?? []);
                                $is_repeat_canton = ($previous_canton === $canton);
                                ?>
                                <tr>
                                    <td class="intersoccer-sticky-col intersoccer-sticky-col-canton intersoccer-camp-canton-cell<?php echo $is_repeat_canton ? ' canton-repeat' : ' intersoccer-camp-canton-cell--first'; ?>"><?php echo esc_html($canton); ?></td>
                                    <td class="intersoccer-sticky-col intersoccer-sticky-col-venue intersoccer-camp-venue-cell"><?php
                                        echo esc_html($venue);
                                        if (function_exists('intersoccer_reports_camp_venue_metrics_has_deleted_product')
                                            && intersoccer_reports_camp_venue_metrics_has_deleted_product($data)) {
                                            intersoccer_reports_echo_final_deleted_product_marker();
                                        }
                                    ?></td>
                                    <?php intersoccer_reports_echo_camp_metrics_cells($mini); ?>
                                </tr>
                                <?php $previous_canton = $canton; ?>
                            <?php endforeach; ?>
                        <?php endforeach; ?>

                        <?php if (is_array($camp_grand)) {
                            intersoccer_reports_echo_camp_grand_footer_rows($camp_grand, 'mini');
                        } ?>
                    </tbody>
                </table>
                </div>
                </div>
                <?php if ($camp_player_registration_totals !== null && !empty($camp_player_registration_totals['not_on_roster'])): ?>
                <table class="widefat striped camp-reports-table intersoccer-camp-not-on-roster-total">
                    <tbody>
                        <tr class="not-on-roster-total">
                            <td class="intersoccer-sticky-col intersoccer-sticky-col-canton"></td>
                            <td class="intersoccer-sticky-col intersoccer-sticky-col-venue intersoccer-camp-venue-cell"><?php esc_html_e('Not on roster', 'intersoccer-reports-rosters'); ?></td>
                            <td colspan="11"><?php echo esc_html((string) (int) $camp_player_registration_totals['not_on_roster']); ?></td>
                        </tr>
                    </tbody>
                </table>
                <?php endif; ?>
            <?php else: ?>
                <!-- Course Report Table: season → region → Mon–Sun -->
                <div class="table-responsive">
                <table class="widefat fixed course-reports-table">
                    <thead>
                        <tr>
                            <th class="intersoccer-sticky-col intersoccer-sticky-col-region"><?php _e('Region', 'intersoccer-reports-rosters'); ?></th>
                            <th class="intersoccer-sticky-col intersoccer-sticky-col-venue"><?php _e('Venue', 'intersoccer-reports-rosters'); ?></th>
                            <th><?php _e('Course Name', 'intersoccer-reports-rosters'); ?></th>
                            <th><?php _e('Course Day', 'intersoccer-reports-rosters'); ?></th>
                            <th><?php _e('Times', 'intersoccer-reports-rosters'); ?></th>
                            <th><?php _e('Registrations', 'intersoccer-reports-rosters'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        foreach ($report_data as $season => $regions): ?>
                            <?php if ($season === '__player_registration_totals__' || !is_array($regions)) { continue; } ?>
                            <?php
                            $region_blocks = [];
                            foreach ($regions as $region => $course_rows) {
                                if (!is_array($course_rows)) {
                                    continue;
                                }
                                $region_rows = [];
                                $region_regs = 0;
                                foreach ($course_rows as $course_data) {
                                    if (!is_array($course_data) || !isset($course_data['registrations'])) {
                                        continue;
                                    }
                                    if ($urgency_only && function_exists('intersoccer_reports_course_row_is_urgent')
                                        && !intersoccer_reports_course_row_is_urgent($course_data)) {
                                        continue;
                                    }
                                    $regs = (int) ($course_data['registrations'] ?? 0);
                                    $region_regs += $regs;
                                    $region_rows[] = [
                                        'venue' => $course_data['venue'] ?? '',
                                        'course_data' => $course_data,
                                    ];
                                }
                                if (empty($region_rows)) {
                                    continue;
                                }
                                $region_blocks[] = [
                                    'region' => $region,
                                    'regs' => $region_regs,
                                    'rows' => $region_rows,
                                ];
                            }
                            if (empty($region_blocks)) {
                                continue;
                            }
                            ?>
                            <tr class="season-header">
                                <td class="intersoccer-sticky-col intersoccer-sticky-col-region" colspan="2"><?php echo esc_html($season); ?></td>
                                <td colspan="4"></td>
                            </tr>
                            <?php foreach ($region_blocks as $block): ?>
                            <tr class="intersoccer-course-region-header">
                                <td class="intersoccer-sticky-col intersoccer-sticky-col-region" colspan="2"><?php echo esc_html($block['region']); ?> - TOTAL</td>
                                <td></td>
                                <td></td>
                                <td></td>
                                <?php
                                intersoccer_reports_render_urgency_heat_cell(
                                    (string) $block['regs'],
                                    function_exists('intersoccer_reports_urgency_band')
                                        ? intersoccer_reports_urgency_band($block['regs'])
                                        : 'count-critical'
                                );
                                ?>
                            </tr>
                            <?php foreach ($block['rows'] as $row): ?>
                                <?php
                                $course_data = $row['course_data'];
                                $regs = (int) ($course_data['registrations'] ?? 0);
                                $band = function_exists('intersoccer_reports_urgency_band')
                                    ? intersoccer_reports_urgency_band($regs)
                                    : 'count-critical';
                                $course_is_girls = !empty($course_data['girls_only']);
                                $venue_display = $row['venue'] . ($course_is_girls ? ' (Girls Only)' : '');
                                ?>
                                    <tr>
                                        <td class="intersoccer-sticky-col intersoccer-sticky-col-region"></td>
                                        <td class="intersoccer-sticky-col intersoccer-sticky-col-venue"><?php echo esc_html($venue_display); ?></td>
                                        <td><?php
                                            echo esc_html($course_data['course_name'] ?? 'Unknown');
                                            if (!empty($course_data['has_deleted_product'])) {
                                                intersoccer_reports_echo_final_deleted_product_marker();
                                            }
                                        ?></td>
                                        <td><?php echo esc_html($course_data['course_day'] ?? 'Unknown'); ?></td>
                                        <td><?php echo esc_html($course_data['times'] ?? '-'); ?></td>
                                        <?php intersoccer_reports_render_urgency_heat_cell((string) $regs, $band); ?>
                                    </tr>
                            <?php endforeach; ?>
                            <?php endforeach; ?>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                </div>

                <!-- Course Overall Totals -->
                <div class="intersoccer-course-totals-section">
                    <h3><?php _e('Overall Totals', 'intersoccer-reports-rosters'); ?></h3>
                    <p class="description"><?php _e('Grid and footer both count one completed registration per roster row after all filters (same basis as Courses Rosters).', 'intersoccer-reports-rosters'); ?></p>
                    <table class="widefat fixed">
                        <thead>
                            <tr>
                                <th><?php _e('Category', 'intersoccer-reports-rosters'); ?></th>
                                <th><?php _e('Registrations', 'intersoccer-reports-rosters'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr class="intersoccer-course-totals-row">
                                <td><?php _e('All Courses', 'intersoccer-reports-rosters'); ?></td>
                                <td><?php
                                    $course_fallback_total = isset($totals['all']['registrations']) ? (int) $totals['all']['registrations'] : 0;
                                    if (function_exists('intersoccer_reports_course_onscreen_all_total')) {
                                        $course_all_disp = intersoccer_reports_course_onscreen_all_total($report_data, !empty($urgency_only), $course_fallback_total);
                                    } else {
                                        $course_all_disp = $course_player_registration_totals !== null
                                            ? (int) $course_player_registration_totals['all']
                                            : $course_fallback_total;
                                    }
                                    echo esc_html($course_all_disp);
                                ?></td>
                            </tr>
                            <?php if ($course_player_registration_totals !== null && !empty($course_player_registration_totals['not_on_roster'])): ?>
                            <tr class="intersoccer-course-totals-row">
                                <td><?php esc_html_e('Not on roster', 'intersoccer-reports-rosters'); ?></td>
                                <td><?php echo esc_html((string) (int) $course_player_registration_totals['not_on_roster']); ?></td>
                            </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
    <script>
    jQuery(document).ready(function($) {
        // Handle final reports export
        $('#export-final-reports').click(function(e) {
            e.preventDefault();
            
            var $button = $(this);
            
            // Disable button and show loading state
            $button.prop('disabled', true).addClass('is-loading');
            $button.find('.intersoccer-export-btn-text').hide();
            $button.find('.intersoccer-export-btn-loading').show();
            
            // Get current filter values
            var year = $('input[name="year"]').val();
            var activity_type = $('select[name="activity_type"]').val();
            var season_type = $('select[name="season_type"]').val() || '';
            var region = $('select[name="region"]').val() || '';
            var exclude_buyclub = $('input[name="exclude_buyclub"]').is(':checked') ? 1 : 0;
            var urgency_only = $('input[name="urgency_only"]').is(':checked') ? 1 : 0;
            var live = <?php echo $live ? '1' : '0'; ?>;
            
            // If no select element (on specific camp/course pages), use the PHP variable
            if (!activity_type) {
                activity_type = '<?php echo esc_js($activity_type); ?>';
            }
            
            $.ajax({
                url: intersoccer_reports_ajax.ajax_url,
                type: 'POST',
                data: {
                    action: 'intersoccer_export_final_reports',
                    nonce: intersoccer_reports_ajax.nonce,
                    year: year,
                    activity_type: activity_type,
                    season_type: season_type,
                    region: region,
                    exclude_buyclub: exclude_buyclub,
                    urgency_only: urgency_only,
                    live: live,
                    sync_to_office365: $('#final-reports-sync-office365').is(':checked') ? 1 : 0
                },
                success: function(response) {
                    if (response.success) {
                        // Create and trigger download (same as booking reports)
                        var binary = atob(response.data.content);
                        var array = new Uint8Array(binary.length);
                        for (var i = 0; i < binary.length; i++) {
                            array[i] = binary.charCodeAt(i);
                        }
                        var blob = new Blob([array], {
                            type: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                        });
                        var link = document.createElement("a");
                        link.href = window.URL.createObjectURL(blob);
                        link.download = response.data.filename;
                        document.body.appendChild(link);
                        link.click();
                        document.body.removeChild(link);
                        
                        // Show success notification; include Office 365 sync status if present
                        var msg = "<?php echo esc_js(__('Export completed successfully!', 'intersoccer-reports-rosters')); ?>";
                        if (response.data.synced === true) {
                            msg = "<?php echo esc_js(__('Export completed and synced to Office 365.', 'intersoccer-reports-rosters')); ?>";
                        } else if (response.data.synced === false && response.data.sync_error) {
                            msg = "<?php echo esc_js(__('Export completed. Sync to Office 365 failed:', 'intersoccer-reports-rosters')); ?> " + response.data.sync_error;
                        }
                        showNotification(msg, response.data.synced === false && response.data.sync_error ? "warning" : "success");
                    } else {
                        var exportError = "<?php echo esc_js(__('Unknown error', 'intersoccer-reports-rosters')); ?>";
                        if (response && typeof response.data === 'string' && response.data) {
                            exportError = response.data;
                        } else if (response && response.data && response.data.message) {
                            exportError = response.data.message;
                        }
                        showNotification("<?php echo esc_js(__('Export failed:', 'intersoccer-reports-rosters')); ?> " + exportError, "error");
                        console.error("Export error:", exportError);
                    }
                },
                error: function(xhr, status, error) {
                    if (status === "timeout") {
                        showNotification("<?php _e('Export timeout. Please try again.', 'intersoccer-reports-rosters'); ?>", "error");
                    } else {
                        showNotification("<?php _e('Export failed: Connection error', 'intersoccer-reports-rosters'); ?>", "error");
                    }
                    console.error("AJAX export error:", error);
                },
                complete: function() {
                    $button.prop('disabled', false).removeClass('is-loading');
                    $button.find('.intersoccer-export-btn-text').show();
                    $button.find('.intersoccer-export-btn-loading').hide();
                }
            });
        });
        
        // Notification system (same as booking reports)
        function showNotification(message, type) {
            var $notification = $("<div class=\"notice notice-" + type + " is-dismissible\"><p>" + message + "</p></div>");
            $(".wrap h1").after($notification);
            setTimeout(function() {
                $notification.fadeOut();
            }, 5000);
        }

        // Camp type tab switching
        var activeCampType = 'full-day';

        $('.intersoccer-camp-type-tab').on('click', function() {
            var $tab = $(this);
            activeCampType = $tab.data('camp-type');

            // Update tab states
            $('.intersoccer-camp-type-tab').removeClass('active').attr('aria-selected', 'false');
            $tab.addClass('active').attr('aria-selected', 'true');

            // Show/hide panels via class (not inline style) so print CSS can override
            $('.camp-table-panel').addClass('is-hidden');
            if (activeCampType === 'full-day') {
                $('#camp-table-full-day').removeClass('is-hidden');
            } else if (activeCampType === 'mini') {
                $('#camp-table-mini').removeClass('is-hidden');
            }
        });

        // Print lifecycle: show both panels, hide tabs
        function prepareForPrint() {
            $('.intersoccer-camp-type-tabs-wrapper').addClass('print-hidden');
            $('.camp-table-panel').removeClass('is-hidden');
        }

        function restoreAfterPrint() {
            $('.intersoccer-camp-type-tabs-wrapper').removeClass('print-hidden');
            // Restore single-panel view based on last active tab
            $('.camp-table-panel').addClass('is-hidden');
            if (activeCampType === 'full-day') {
                $('#camp-table-full-day').removeClass('is-hidden');
            } else {
                $('#camp-table-mini').removeClass('is-hidden');
            }
        }

        // Standard print events
        $(window).on('beforeprint', prepareForPrint);
        $(window).on('afterprint', restoreAfterPrint);

        // Chrome matchMedia fallback (fires change event instead of beforeprint/afterprint)
        var printMediaQuery = window.matchMedia ? window.matchMedia('print') : null;
        if (printMediaQuery) {
            var handlePrintChange = function(mql) {
                if (mql.matches) {
                    prepareForPrint();
                } else {
                    restoreAfterPrint();
                }
            };
            // Modern browsers
            if (printMediaQuery.addEventListener) {
                printMediaQuery.addEventListener('change', handlePrintChange);
            } else if (printMediaQuery.addListener) {
                // Older browsers
                printMediaQuery.addListener(handlePrintChange);
            }
        }

        // Print button - rely on afterprint/matchMedia, not a racing timeout
        $('#camp-print-report').on('click', function() {
            prepareForPrint();
            window.print();
            // Do NOT use setTimeout fallback - it races print preview.
            // afterprint event or matchMedia('print') change to false will restore.
            // For browsers that fire neither (very old), user can refresh.
        });
    });
    </script>
    <?php
}

/**
 * Get rowspan for a week in the final reports table.
 */
function intersoccer_get_rowspan_for_week($week_data) {
    $count = 0;
    foreach ($week_data as $cantons) {
        foreach ($cantons as $venues) {
            $count += count($venues);
        }
    }
    return $count;
}

/**
 * Get rowspan for a canton in the final reports table.
 */
function intersoccer_get_rowspan_for_canton($canton_data) {
    $count = 0;
    foreach ($canton_data as $venues) {
        $count += count($venues);
    }
    return $count;
}

/**
 * Echo TOTAL + All registrations footer rows for one camp table (Full Day or Mini).
 *
 * @param array  $camp_grand From intersoccer_reports_camp_grand_totals().
 * @param string $bucket     full_day|mini
 */
function intersoccer_reports_echo_camp_grand_footer_rows(array $camp_grand, $bucket) {
    if (!isset($camp_grand[$bucket]) || !is_array($camp_grand[$bucket])) {
        return;
    }
    $b = $camp_grand[$bucket];
    ?>
    <tr class="grand-total">
        <td class="intersoccer-sticky-col intersoccer-sticky-col-canton"></td>
        <td class="intersoccer-sticky-col intersoccer-sticky-col-venue intersoccer-camp-venue-cell"><?php esc_html_e('TOTAL', 'intersoccer-reports-rosters'); ?></td>
        <td><?php echo esc_html((string) (int) $b['full_week']); ?></td>
        <td><?php echo esc_html((string) (int) $b['buyclub']); ?></td>
        <td><?php echo esc_html((string) (int) ($b['unknown_booking_type'] ?? 0)); ?></td>
        <td><?php echo esc_html((string) (int) ($b['days_unknown'] ?? 0)); ?></td>
        <td><?php echo esc_html((string) (int) ($b['single_day_places'] ?? 0)); ?></td>
        <td colspan="5"><?php echo esc_html((string) (int) $b['individual_day_slots']); ?></td>
        <td></td>
    </tr>
    <tr class="all-reg">
        <td class="intersoccer-sticky-col intersoccer-sticky-col-canton"></td>
        <td class="intersoccer-sticky-col intersoccer-sticky-col-venue intersoccer-camp-venue-cell"><?php esc_html_e('All registrations', 'intersoccer-reports-rosters'); ?></td>
        <td colspan="5"><?php echo esc_html((string) (int) ($b['all_registrations'] ?? 0)); ?></td>
        <td colspan="5"><?php echo esc_html((string) (int) $b['individual_day_slots']); ?></td>
        <td></td>
    </tr>
    <?php
}

/**
 * Echo a small Final Numbers marker for deleted catalogue product rows.
 */
function intersoccer_reports_echo_final_deleted_product_marker(): void {
    if (!function_exists('intersoccer_reports_final_row_deleted_product_marker_label')) {
        return;
    }
    echo ' <span class="intersoccer-final-deleted-product-marker">('
        . esc_html(intersoccer_reports_final_row_deleted_product_marker_label())
        . ')</span>';
}

/**
 * Echo Full Day or Mini metric cells: Full Week | BuyClub | M–F | Total min-max.
 *
 * @param array $metrics Camp metrics block.
 */
function intersoccer_reports_echo_camp_metrics_cells(array $metrics) {
    $m = function_exists('intersoccer_reports_normalize_camp_metrics')
        ? intersoccer_reports_normalize_camp_metrics($metrics)
        : $metrics;
    $band = function_exists('intersoccer_reports_camp_metrics_urgency_band')
        ? intersoccer_reports_camp_metrics_urgency_band($m)
        : 'count-critical';
    echo '<td class="intersoccer-camp-cell">' . esc_html((string) (int) $m['full_week']) . '</td>';
    echo '<td class="intersoccer-camp-cell">' . esc_html((string) (int) $m['buyclub']) . '</td>';
    echo '<td class="intersoccer-camp-cell">' . esc_html((string) (int) ($m['unknown_booking_type'] ?? 0)) . '</td>';
    echo '<td class="intersoccer-camp-cell">' . esc_html((string) (int) ($m['days_unknown'] ?? 0)) . '</td>';
    echo '<td class="intersoccer-camp-cell">' . esc_html((string) (int) ($m['single_day_places'] ?? 0)) . '</td>';
    foreach (['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'] as $day) {
        echo '<td class="intersoccer-camp-cell">' . esc_html((string) (int) ($m['individual_days'][$day] ?? 0)) . '</td>';
    }
    if (function_exists('intersoccer_reports_render_urgency_heat_cell')) {
        intersoccer_reports_render_urgency_heat_cell($m['min_max'] ?? '0-0', $band);
    } else {
        echo '<td class="intersoccer-camp-cell">' . esc_html((string) ($m['min_max'] ?? '0-0')) . '</td>';
    }
}

/**
 * Render the Final Camp Reports page (legacy).
 *
 * @deprecated Legacy slug now redirects via MenuManager. Kept for backward compat.
 */
function intersoccer_render_final_camp_reports_page() {
    $_GET['activity_type'] = 'Camp';
    intersoccer_render_final_reports_page('intersoccer-final-reports', true);
}

/**
 * Render the Final Course Reports page (legacy).
 *
 * @deprecated Legacy slug now redirects via MenuManager. Kept for backward compat.
 */
function intersoccer_render_final_course_reports_page() {
    $_GET['activity_type'] = 'Course';
    intersoccer_render_final_reports_page('intersoccer-final-reports', true);
}

/**
 * Render the Revenue by Product Type tab content.
 *
 * Displays revenue breakdown by product type (Course, Camp, Birthday, Tournament, Other/Unmapped)
 * with date filters and Excel export.
 */
function intersoccer_render_revenue_by_type_tab() {
    if (!function_exists('intersoccer_booking_report_site_today_ymd')) {
        require_once dirname(__FILE__) . '/financial-attribution-helpers.php';
    }
    $default_end_date = intersoccer_booking_report_site_today_ymd();
    $default_start_ymd = intersoccer_booking_report_normalize_ymd($default_end_date);
    $default_start_date = $default_start_ymd
        ? DateTime::createFromFormat('!Y-m-d', $default_start_ymd)->modify('-30 days')->format('Y-m-d')
        : date('Y-m-d', strtotime('-30 days'));

    $start_date = isset($_GET['rbt_start_date']) && !empty($_GET['rbt_start_date'])
        ? sanitize_text_field($_GET['rbt_start_date'])
        : $default_start_date;

    $end_date = isset($_GET['rbt_end_date']) && !empty($_GET['rbt_end_date'])
        ? sanitize_text_field($_GET['rbt_end_date'])
        : $default_end_date;

    $year = isset($_GET['rbt_year']) ? sanitize_text_field($_GET['rbt_year']) : date('Y');
    ?>
    <div class="wrap intersoccer-revenue-by-type-tab">
        <h1><?php _e('Revenue by Product Type', 'intersoccer-reports-rosters'); ?></h1>
        <p><?php _e('Breakdown of revenue by activity type: Course, Camp, Birthday, Tournament, Other/Unmapped.', 'intersoccer-reports-rosters'); ?></p>
        <p class="description" style="margin-bottom: 15px;">
            <?php _e('CHF only. BuyClub orders excluded. Net = Final − Refunds. Commissions not included.', 'intersoccer-reports-rosters'); ?>
        </p>

        <!-- Filter Panel -->
        <div class="intersoccer-filters" style="background: #f8f9fa; padding: 15px; margin-bottom: 20px; border-radius: 5px;">
            <h3 style="margin-top: 0;"><?php _e('Filter by Order Date', 'intersoccer-reports-rosters'); ?></h3>

            <div class="filter-row" style="display: flex; gap: 15px; flex-wrap: wrap; align-items: flex-end;">
                <div class="filter-group">
                    <label for="rbt_start_date"><?php _e('Start Date:', 'intersoccer-reports-rosters'); ?></label>
                    <input type="text" name="rbt_start_date" id="rbt_start_date" value="<?php echo esc_attr($start_date); ?>"
                           placeholder="YYYY-MM-DD" class="intersoccer-datepicker" />
                </div>
                <div class="filter-group">
                    <label for="rbt_end_date"><?php _e('End Date:', 'intersoccer-reports-rosters'); ?></label>
                    <input type="text" name="rbt_end_date" id="rbt_end_date" value="<?php echo esc_attr($end_date); ?>"
                           placeholder="YYYY-MM-DD" class="intersoccer-datepicker" />
                </div>
                <div class="filter-group">
                    <label for="rbt_year"><?php _e('Year (if no dates):', 'intersoccer-reports-rosters'); ?></label>
                    <input type="number" name="rbt_year" id="rbt_year" value="<?php echo esc_attr($year); ?>"
                           min="2020" max="<?php echo date('Y') + 2; ?>" style="width: 80px;" />
                </div>
                <button type="button" id="rbt-filter-btn" class="button button-primary"><?php _e('Apply Filter', 'intersoccer-reports-rosters'); ?></button>
            </div>

            <!-- Quick Date Range Buttons -->
            <div class="filter-row" style="margin-top: 10px;">
                <strong><?php _e('Quick Ranges:', 'intersoccer-reports-rosters'); ?></strong>
                <div class="quick-dates" style="display: inline-flex; gap: 5px; margin-left: 10px;">
                    <a href="#" class="rbt-quick-date-range button button-small" data-range="today"><?php _e('Today', 'intersoccer-reports-rosters'); ?></a>
                    <a href="#" class="rbt-quick-date-range button button-small" data-range="week"><?php _e('Last 7 Days', 'intersoccer-reports-rosters'); ?></a>
                    <a href="#" class="rbt-quick-date-range button button-small" data-range="month"><?php _e('Last 30 Days', 'intersoccer-reports-rosters'); ?></a>
                    <a href="#" class="rbt-quick-date-range button button-small" data-range="quarter"><?php _e('Last 3 Months', 'intersoccer-reports-rosters'); ?></a>
                    <a href="#" class="rbt-quick-date-range button button-small" data-range="year"><?php _e('Last Year', 'intersoccer-reports-rosters'); ?></a>
                    <a href="#" class="rbt-quick-date-range button button-small" data-range="clear"><?php _e('Clear Dates', 'intersoccer-reports-rosters'); ?></a>
                </div>
            </div>
        </div>

        <!-- Export Bar -->
        <div class="stats-bar" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 15px; padding: 10px; background: #fff; border: 1px solid #ddd; border-radius: 3px;">
            <div>
                <span id="rbt-loading-indicator" style="display: none;">🔄 <?php _e('Loading...', 'intersoccer-reports-rosters'); ?></span>
                <span id="rbt-record-count"></span>
            </div>
            <div style="display: flex; align-items: center; gap: 15px;">
                <button id="rbt-export-excel" class="button button-primary">
                    ↓ <?php _e('Export to Excel', 'intersoccer-reports-rosters'); ?>
                </button>
                <label><input type="checkbox" id="rbt-sync-office365" name="rbt_sync_to_office365" value="1" /> <?php _e('Also sync to Office 365', 'intersoccer-reports-rosters'); ?></label>
            </div>
        </div>

        <!-- Results Section -->
        <div id="rbt-results">
            <p style="color: #666; font-style: italic;"><?php _e('Click "Apply Filter" to load revenue breakdown.', 'intersoccer-reports-rosters'); ?></p>
        </div>
    </div>

    <script>
    jQuery(document).ready(function($) {
        // Use the same AJAX config as Booking Report (localized via reports.php)
        // intersoccer_reports_ajax.ajaxurl + intersoccer_reports_ajax.nonce (action: intersoccer_reports_filter)
        var rbtAjax = window.intersoccer_reports_ajax || {};
        var rbtAjaxUrl = rbtAjax.ajaxurl || (window.ajaxurl || '<?php echo esc_js(admin_url('admin-ajax.php')); ?>');
        var rbtNonce = rbtAjax.nonce || '';

        // Initialize datepickers if available
        if ($.fn.datepicker) {
            $('#rbt_start_date, #rbt_end_date').datepicker({
                dateFormat: 'yy-mm-dd',
                changeMonth: true,
                changeYear: true
            });
        }

        // Quick date range handler
        $('.rbt-quick-date-range').click(function(e) {
            e.preventDefault();
            var range = $(this).data('range');
            var today = new Date();
            var start, end;

            switch(range) {
                case 'today':
                    start = end = formatDate(today);
                    break;
                case 'week':
                    end = formatDate(today);
                    start = formatDate(new Date(today.getTime() - 7 * 24 * 60 * 60 * 1000));
                    break;
                case 'month':
                    end = formatDate(today);
                    start = formatDate(new Date(today.getTime() - 30 * 24 * 60 * 60 * 1000));
                    break;
                case 'quarter':
                    end = formatDate(today);
                    start = formatDate(new Date(today.getTime() - 90 * 24 * 60 * 60 * 1000));
                    break;
                case 'year':
                    end = formatDate(today);
                    start = formatDate(new Date(today.getTime() - 365 * 24 * 60 * 60 * 1000));
                    break;
                case 'clear':
                    start = end = '';
                    break;
            }

            $('#rbt_start_date').val(start);
            $('#rbt_end_date').val(end);
            loadRevenueByType();
        });

        function formatDate(d) {
            var month = '' + (d.getMonth() + 1);
            var day = '' + d.getDate();
            var year = d.getFullYear();
            if (month.length < 2) month = '0' + month;
            if (day.length < 2) day = '0' + day;
            return [year, month, day].join('-');
        }

        // Filter button click
        $('#rbt-filter-btn').click(function() {
            loadRevenueByType();
        });

        // Load revenue by type data
        function loadRevenueByType() {
            var $results = $('#rbt-results');
            var $loading = $('#rbt-loading-indicator');
            var $count = $('#rbt-record-count');

            $loading.show();
            $count.text('');
            $results.html('');

            if (!rbtNonce) {
                $loading.hide();
                $results.html('<div class="notice notice-error"><p><?php echo esc_js(__('AJAX configuration error: nonce not available. Please refresh the page.', 'intersoccer-reports-rosters')); ?></p></div>');
                return;
            }

            $.ajax({
                url: rbtAjaxUrl,
                type: 'POST',
                data: {
                    action: 'intersoccer_filter_revenue_by_type',
                    nonce: rbtNonce,
                    start_date: $('#rbt_start_date').val(),
                    end_date: $('#rbt_end_date').val(),
                    year: $('#rbt_year').val()
                },
                success: function(response) {
                    $loading.hide();
                    if (response.success) {
                        if (response.data.html) {
                            $results.html(response.data.html);
                        } else {
                            $results.html('<div class="notice notice-warning"><p><?php echo esc_js(__('No data returned.', 'intersoccer-reports-rosters')); ?></p></div>');
                        }
                        var countText = (response.data.record_count || 0) + ' <?php echo esc_js(__('bookings', 'intersoccer-reports-rosters')); ?>';
                        $count.text(countText);
                    } else {
                        var errMsg = (response.data && response.data.message) ? response.data.message : '<?php echo esc_js(__('Error loading data', 'intersoccer-reports-rosters')); ?>';
                        $results.html('<div class="notice notice-error"><p>' + errMsg + '</p></div>');
                    }
                },
                error: function(xhr, status, error) {
                    $loading.hide();
                    var errDetail = error || status || '<?php echo esc_js(__('Unknown error', 'intersoccer-reports-rosters')); ?>';
                    $results.html('<div class="notice notice-error"><p><?php echo esc_js(__('Connection error:', 'intersoccer-reports-rosters')); ?> ' + errDetail + '</p></div>');
                }
            });
        }

        // Export to Excel
        $('#rbt-export-excel').click(function(e) {
            e.preventDefault();
            var $button = $(this);

            if (!rbtNonce) {
                showNotification('<?php echo esc_js(__('AJAX configuration error: nonce not available.', 'intersoccer-reports-rosters')); ?>', 'error');
                return;
            }

            $button.prop('disabled', true).text('<?php echo esc_js(__('Exporting...', 'intersoccer-reports-rosters')); ?>');

            $.ajax({
                url: rbtAjaxUrl,
                type: 'POST',
                data: {
                    action: 'intersoccer_export_revenue_by_type',
                    nonce: rbtNonce,
                    start_date: $('#rbt_start_date').val(),
                    end_date: $('#rbt_end_date').val(),
                    year: $('#rbt_year').val(),
                    sync_to_office365: $('#rbt-sync-office365').is(':checked') ? 1 : 0
                },
                success: function(response) {
                    if (response.success && response.data.content) {
                        var binary = atob(response.data.content);
                        var array = new Uint8Array(binary.length);
                        for (var i = 0; i < binary.length; i++) {
                            array[i] = binary.charCodeAt(i);
                        }
                        var blob = new Blob([array], {
                            type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
                        });
                        var link = document.createElement('a');
                        link.href = window.URL.createObjectURL(blob);
                        link.download = response.data.filename;
                        document.body.appendChild(link);
                        link.click();
                        document.body.removeChild(link);

                        var msg = '<?php echo esc_js(__('Export completed!', 'intersoccer-reports-rosters')); ?>';
                        if (response.data.synced === true) {
                            msg = '<?php echo esc_js(__('Export completed and synced to Office 365.', 'intersoccer-reports-rosters')); ?>';
                        }
                        showNotification(msg, 'success');
                    } else {
                        var errMsg = (response.data && response.data.message) ? response.data.message : '<?php echo esc_js(__('Unknown error', 'intersoccer-reports-rosters')); ?>';
                        showNotification('<?php echo esc_js(__('Export failed:', 'intersoccer-reports-rosters')); ?> ' + errMsg, 'error');
                    }
                },
                error: function(xhr, status, error) {
                    var errDetail = error || status || '<?php echo esc_js(__('Unknown error', 'intersoccer-reports-rosters')); ?>';
                    showNotification('<?php echo esc_js(__('Export failed:', 'intersoccer-reports-rosters')); ?> ' + errDetail, 'error');
                },
                complete: function() {
                    $button.prop('disabled', false).html('↓ <?php echo esc_js(__('Export to Excel', 'intersoccer-reports-rosters')); ?>');
                }
            });
        });

        function showNotification(message, type) {
            var $notification = $('<div class="notice notice-' + type + ' is-dismissible"><p>' + message + '</p></div>');
            $('.intersoccer-revenue-by-type-tab h1').after($notification);
            setTimeout(function() {
                $notification.fadeOut();
            }, 5000);
        }

        // Auto-load on page ready
        loadRevenueByType();
    });
    </script>
    <?php
}