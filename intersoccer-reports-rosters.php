<?php
/**
 * Plugin Name: InterSoccer Reports and Rosters
 * Description: Generates event rosters and reports for InterSoccer Switzerland admins using WooCommerce data.
 * Version: 2.12.7
 * Author: Jeremy Lee
 * Text Domain: intersoccer-reports-rosters
 * License: GPL-2.0+
 * License URI: http://www.gnu.org/licenses/gpl-2.0.txt
 * Requires at least: 5.0
 * Tested up to: 6.6
 * Requires PHP: 7.4
 * Update URI: https://plugins.underdogunlimited.com
 */

defined('ABSPATH') or die('Restricted access');

if (defined('INTERSOCCER_REPORTS_ROSTERS_LOADED')) {
    return; // Prevent duplicate loading
}
define('INTERSOCCER_REPORTS_ROSTERS_LOADED', true);

add_filter('deprecated_function_trigger_error', '__return_false', 10, 2);

/**
 * Shop Managers run day-to-day booking reports. Administrators keep access.
 * Subscribers with only `read` do not.
 */
function intersoccer_user_can_use_booking_reports() {
    return current_user_can('manage_options') || current_user_can('manage_woocommerce');
}

/**
 * Menu registration accepts one capability. Map it to the same check as the pages.
 */
function intersoccer_map_booking_reports_cap($allcaps, $caps) {
    if (!is_array($caps) || !in_array('intersoccer_use_booking_reports', $caps, true)) {
        return $allcaps;
    }
    if (!empty($allcaps['manage_options']) || !empty($allcaps['manage_woocommerce'])) {
        $allcaps['intersoccer_use_booking_reports'] = true;
    }
    return $allcaps;
}
add_filter('user_has_cap', 'intersoccer_map_booking_reports_cap', 10, 2);


// ============================================================================
// OOP BOOTSTRAP (OOP-only)
// ============================================================================

$autoloader = __DIR__ . '/vendor/autoload.php';
if (!file_exists($autoloader)) {
    add_action('admin_notices', function () use ($autoloader) {
        if (!current_user_can('activate_plugins')) {
            return;
        }
        printf(
            '<div class="notice notice-error"><p>%s</p></div>',
            esc_html(sprintf(
                __('InterSoccer Reports & Rosters is missing its Composer autoloader at %s. Please deploy the plugin with vendor/ included.', 'intersoccer-reports-rosters'),
                $autoloader
            ))
        );
    });
    add_action('admin_menu', function () use ($autoloader) {
        add_menu_page(
            __('InterSoccer Reports and Rosters', 'intersoccer-reports-rosters'),
            __('Reports and Rosters', 'intersoccer-reports-rosters'),
            'read',
            'intersoccer-reports-rosters',
            function () use ($autoloader) {
                echo '<div class="wrap"><h1>' . esc_html__('Reports and Rosters', 'intersoccer-reports-rosters') . '</h1>';
                echo '<div class="notice notice-error"><p>' . esc_html(sprintf(
                    __('InterSoccer Reports & Rosters is missing its Composer autoloader at %s. Please deploy the plugin with vendor/ included.', 'intersoccer-reports-rosters'),
                    $autoloader
                )) . '</p></div></div>';
            },
            'dashicons-chart-bar',
            30
        );
    }, 9);
    return;
}

require_once $autoloader;

$intersoccer_commercial_load = plugin_dir_path(__FILE__) . 'includes/commercial/load.php';
if (is_readable($intersoccer_commercial_load)) {
    require_once $intersoccer_commercial_load;
}

$intersoccer_rr_repair_contract = plugin_dir_path(__FILE__) . 'includes/repair-contract.php';
if (is_readable($intersoccer_rr_repair_contract)) {
    require_once $intersoccer_rr_repair_contract;
}

if (!defined('INTERSOCCER_ORDER_AUTO_COMPLETE_CRON_HOOK')) {
    define('INTERSOCCER_ORDER_AUTO_COMPLETE_CRON_HOOK', 'intersoccer_auto_complete_orders');
}

if (!defined('INTERSOCCER_ORDER_AUTO_COMPLETE_SINGLE_HOOK')) {
    define('INTERSOCCER_ORDER_AUTO_COMPLETE_SINGLE_HOOK', 'intersoccer_auto_complete_order_single');
}

if (!defined('INTERSOCCER_ORDER_AUTO_COMPLETE_RECURRENCE')) {
    define('INTERSOCCER_ORDER_AUTO_COMPLETE_RECURRENCE', 'intersoccer_auto_complete_orders_interval');
}

// OOP-only: always active when bootstrap succeeds
if (!defined('INTERSOCCER_OOP_ENABLED')) {
    define('INTERSOCCER_OOP_ENABLED', true);
}

try {
    InterSoccer\ReportsRosters\Core\Plugin::get_instance(__FILE__);
    if (!defined('INTERSOCCER_OOP_ACTIVE')) {
        define('INTERSOCCER_OOP_ACTIVE', true);
    }
} catch (\Throwable $e) {
    if (!defined('INTERSOCCER_OOP_ACTIVE')) {
        define('INTERSOCCER_OOP_ACTIVE', false);
    }
    add_action('admin_notices', function () use ($e) {
        if (!current_user_can('activate_plugins')) {
            return;
        }
        printf(
            '<div class="notice notice-error"><p>%s</p></div>',
            esc_html(sprintf(
                __('InterSoccer Reports & Rosters failed to bootstrap: %s', 'intersoccer-reports-rosters'),
                $e->getMessage()
            ))
        );
    });
    return;
}

// Canonical roster field dual-read / keep-first write helpers (data-model).
$intersoccer_roster_canonical = plugin_dir_path(__FILE__) . 'includes/roster-canonical-fields.php';
if (file_exists($intersoccer_roster_canonical)) {
    require_once $intersoccer_roster_canonical;
}

require_once plugin_dir_path(__FILE__) . 'includes/medical-access.php';

if (!function_exists('intersoccer_roster_rebuild_statuses')) {
    /**
     * WooCommerce order statuses included in a full roster rebuild (upsert + obsolete cleanup).
     *
     * @return string[]
     */
    function intersoccer_roster_rebuild_statuses(): array {
        $default = ['completed', 'processing', 'on-hold'];
        $filtered = apply_filters('intersoccer_roster_rebuild_statuses', $default);

        return intersoccer_normalize_roster_rebuild_statuses($filtered);
    }
}

// Load OOP adapter/compat layer (kept small and will be further reduced).
$intersoccer_oop_adapter = plugin_dir_path(__FILE__) . 'includes/oop-adapter.php';
if (file_exists($intersoccer_oop_adapter)) {
    require_once $intersoccer_oop_adapter;
}

$order_meta_repair_hook = plugin_dir_path(__FILE__) . 'includes/order-meta-repair-hook.php';
if (file_exists($order_meta_repair_hook)) {
    require_once $order_meta_repair_hook;
}

$intersoccer_season_rename_admin = plugin_dir_path(__FILE__) . 'includes/season-rename-reconcile-admin.php';
if (is_admin() && file_exists($intersoccer_season_rename_admin)) {
    require_once $intersoccer_season_rename_admin;
}

$intersoccer_advanced_tools = plugin_dir_path(__FILE__) . 'includes/advanced-tools-admin.php';
if (is_admin() && file_exists($intersoccer_advanced_tools)) {
    require_once $intersoccer_advanced_tools;
}

// PCS / win-back cache warm-up: hook registration on every request; heavy report files load in cron/event callbacks only.
$intersoccer_pcs_cache_gate = plugin_dir_path(__FILE__) . 'includes/player-course-status-cache-gate.php';
if (file_exists($intersoccer_pcs_cache_gate)) {
    require_once $intersoccer_pcs_cache_gate;
}
$intersoccer_winback_cache_gate = plugin_dir_path(__FILE__) . 'includes/winback-report-cache-gate.php';
if (file_exists($intersoccer_winback_cache_gate)) {
    require_once $intersoccer_winback_cache_gate;
}
$intersoccer_winback_warmup = plugin_dir_path(__FILE__) . 'includes/winback-report-warmup.php';
if (file_exists($intersoccer_winback_warmup)) {
    require_once $intersoccer_winback_warmup;
}
$intersoccer_pcs_warmup = plugin_dir_path(__FILE__) . 'includes/player-course-status-warmup.php';
if (file_exists($intersoccer_pcs_warmup)) {
    require_once $intersoccer_pcs_warmup;
}

// Final Numbers urgency + distressed variation-ID export (Campaign Offers calls this when present).
$final_reports_aggregation = plugin_dir_path(__FILE__) . 'includes/final-reports-aggregation.php';
if (file_exists($final_reports_aggregation)) {
    require_once $final_reports_aggregation;
}

$migration_meta_bootstrap = plugin_dir_path(__FILE__) . 'includes/migration-meta.php';
if (file_exists($migration_meta_bootstrap)) {
    require_once $migration_meta_bootstrap;
}
$order_meta_keys_bootstrap = plugin_dir_path(__FILE__) . 'includes/order-meta-keys.php';
if (file_exists($order_meta_keys_bootstrap)) {
    require_once $order_meta_keys_bootstrap;
}
$order_admin_line_item_meta_display = plugin_dir_path(__FILE__) . 'includes/order-admin-line-item-meta-display.php';
if (file_exists($order_admin_line_item_meta_display)) {
    require_once $order_admin_line_item_meta_display;
}

// Load Office 365 cron runner on init so the cron hook is registered (cron runs without admin).
$office365_cron_file = plugin_dir_path(__FILE__) . 'includes/office365-cron.php';
if (file_exists($office365_cron_file)) {
    require_once $office365_cron_file;
    add_action(INTERSOCCER_OFFICE365_CRON_HOOK, 'intersoccer_office365_run_scheduled_sync');
}

// Load reports.php on admin_init so AJAX handler is registered for admin-ajax.php requests.
// admin_menu does NOT run for admin-ajax, so we must use admin_init which does.
add_action('admin_init', function () {
    $reports_file = plugin_dir_path(__FILE__) . 'includes/reports.php';
    if (file_exists($reports_file)) {
        require_once $reports_file;
    }
    $office365_file = plugin_dir_path(__FILE__) . 'includes/office365-settings.php';
    if (file_exists($office365_file)) {
        require_once $office365_file;
    }
}, 0);

// Register strings for WPML translation on init to ensure WPML is loaded
add_action('init', function () {
    if (function_exists('icl_register_string')) {
        // Day names
        $days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];
        foreach ($days as $day) {
            icl_register_string('intersoccer-reports-rosters', $day, $day);
        }

        // Common translatable strings
        $strings = [
            'InterSoccer Reports & Rosters',
            'InterSoccer Reports and Rosters - Overview',
            'InterSoccer Overview',
            'Booking Reports',
            'Final Camp Reports',
            'Final Course Reports',
            'All Rosters',
            'Camps',
            'Courses',
            'Girls Only',
            'Restricted',
            'N/A',
            'Tournaments',
            'Other Events',
            'InterSoccer Settings',
            'Settings',
            'Reports and Rosters',
            'Booking Report',
            'Final Numbers',
            'Current Attendance by Venue',
            'Attendees by Region',
            'Age Distribution',
            'Gender Distribution',
            'Weekly Attendance Trends',
            'Roster Details',
            'Roster Details for ',
            'Order Date',
            'Name',
            'Surname',
            'Gender',
            'Phone',
            'Email',
            'Age',
            'Medical/Dietary',
            'Late Pickup',
            'Late Pickup Days',
            'Booking Type',
            'Age Group',
            'Shirt Size',
            'Shorts Size',
            'Event Details',
            'Product Name: ',
            'Venue: ',
            'Age Group: ',
            'Tournament Day: ',
            'Course Day: ',
            'Camp Terms: ',
            'Tournament Time: ',
            'Camp Times: ',
            'Course Times: ',
            'Girls Only: ',
            'Status: ',
            'Closed',
            'Total Players',
            'Permission denied.',
            'You do not have sufficient permissions to access this page.',
            'Invalid parameters provided.',
            'No rosters found for the provided parameters.',
            '%d Unknown Attendee entry found. Please update player assignments in the Player Management UI.',
            '%d Unknown Attendee entries found. Please update player assignments in the Player Management UI.',
            'Unknown Event',
            'Tournament Date (pa_date)',
            'General',
            'Advanced',
            'Tools',
            'General Settings',
            'Schema Version',
            'Migration Engine',
            'Database operations and advanced tools are available in the Advanced and Tools tabs.',
            'Database Management',
            'Perform database upgrades or maintenance tasks.',
            'Upgrade Database',
            'This will modify the database structure and backfill data. Are you sure?',
            'Note: This action adds new columns (e.g., financial fields, girls_only) and backfills data. Use with caution.',
            'Roster Management',
            'Process Orders',
            'Note: This will populate missing rosters for existing orders (e.g., processing or on-hold) and complete them if fully populated.',
            'Reconcile Rosters',
            'Note: This syncs the rosters table with orders, adding missing entries, updating incomplete data, and removing obsolete ones. No order statuses are changed.',
            'Rebuild Event Signatures',
            'Note: This will regenerate event signatures for all existing rosters to ensure proper grouping across languages.',
            'Rebuild Rosters',
            'Note: This will recreate the rosters table and repopulate it with current order data.',
            'Export Options',
            'Export All Rosters (CSV)',
            'Are you sure you want to rebuild the rosters table? This will delete all existing data in the table, recreate it from current WooCommerce orders. This is a last resort action and may cause temporary data inconsistencies until completed.',
            'Starting: Rebuilding rosters...',
            'Running...',
            'Finished: ',
            'Rosters rebuilt successfully.',
            'Failed: ',
            'Unknown error occurred.',
            'Are you sure you want to reconcile rosters? This will sync data from orders, potentially updating existing entries.',
            'Starting: Reconciling rosters...',
            'Rosters reconciled successfully.',
            'Reconcile Rosters',
            'Are you sure you want to rebuild event signatures? This will regenerate signatures for all roster records to ensure proper grouping.',
            'Starting: Rebuilding event signatures...',
            'Event signatures rebuilt successfully.',
            'Rebuild Event Signatures',
            'Starting: Processing orders...',
            'Orders processed successfully.',
            'Process Orders',
            'OOP Migrator',
            'Legacy Migrator',
        ];

        foreach ($strings as $string) {
            icl_register_string('intersoccer-reports-rosters', $string, $string);
        }
    }
}, 20); // Priority 20 to ensure includes are loaded

/**
 * Render the plugin overview page with charts and statistics.
 */
if (!function_exists('intersoccer_render_plugin_overview_page')) {
function intersoccer_render_plugin_overview_page() {
    if (!intersoccer_user_can_use_booking_reports()) {
        wp_die(__('You do not have sufficient permissions to access this page.', 'intersoccer-reports-rosters'));
    }

    global $wpdb;
    $rosters_table = $wpdb->prefix . 'intersoccer_rosters';

    // Fetch data for charts (excluding placeholders if column exists)
    $filter = function_exists('intersoccer_roster_placeholder_where') ? intersoccer_roster_placeholder_where() : '';
    $current_venue_data = $wpdb->get_results("SELECT venue, COUNT(*) as count FROM $rosters_table WHERE start_date <= CURDATE() AND end_date >= CURDATE(){$filter} GROUP BY venue", ARRAY_A);
    $region_data = $wpdb->get_results("SELECT venue, COUNT(*) as count FROM $rosters_table WHERE 1=1{$filter} GROUP BY venue", ARRAY_A);
    $age_data = $wpdb->get_results("SELECT age_group, COUNT(*) as count FROM $rosters_table WHERE age_group != 'N/A'{$filter} GROUP BY age_group", ARRAY_A);
    $gender_data = $wpdb->get_results("SELECT gender, COUNT(*) as count FROM $rosters_table WHERE gender != 'N/A'{$filter} GROUP BY gender", ARRAY_A);
    $weekly_trends = $wpdb->get_results("SELECT DATE(start_date) as week_start, COUNT(*) as count FROM $rosters_table WHERE start_date IS NOT NULL{$filter} GROUP BY DATE(start_date) ORDER BY start_date", ARRAY_A);

    // Manually order: male, female, other
    $ordered_genders = ['male', 'female', 'other'];
    $ordered_gender_labels = [];
    $ordered_gender_values = [];

    foreach ($ordered_genders as $gender) {
        $found = false;
        foreach ($gender_data as $entry) {
            if (strtolower($entry['gender']) === $gender) {
                $ordered_gender_labels[] = ucfirst($gender); // Capitalize for display
                $ordered_gender_values[] = $entry['count'];
                $found = true;
                break;
            }
        }
        if (!$found) {
            $ordered_gender_labels[] = ucfirst($gender);
            $ordered_gender_values[] = 0;
        }
    }

    $current_venue_labels = wp_json_encode(array_column($current_venue_data, 'venue'));
    $current_venue_values = wp_json_encode(array_column($current_venue_data, 'count'));
    $region_labels = wp_json_encode(array_column($region_data, 'venue'));
    $region_values = wp_json_encode(array_column($region_data, 'count'));
    $age_labels = wp_json_encode(array_column($age_data, 'age_group'));
    $age_values = wp_json_encode(array_column($age_data, 'count'));
    $gender_labels = wp_json_encode($ordered_gender_labels);
    $gender_values = wp_json_encode($ordered_gender_values);
    $weekly_labels = wp_json_encode(array_column($weekly_trends, 'week_start'));
    $weekly_values = wp_json_encode(array_column($weekly_trends, 'count'));

    ?>
    <div class="wrap">
        <h1><?php _e('InterSoccer Reports and Rosters - Overview', 'intersoccer-reports-rosters'); ?></h1>

        <div class="chart-container">
            <div class="chart-box">
                <h2><?php _e('Current Attendance by Venue', 'intersoccer-reports-rosters'); ?></h2>
                <canvas id="currentVenueChart" width="400" height="200"></canvas>
                <script>
                    var currentVenueChartData = {
                        labels: <?php echo $current_venue_labels; ?>,
                        values: <?php echo $current_venue_values; ?>
                    };
                </script>
            </div>

            <div class="chart-box">
                <h2><?php _e('Attendees by Region', 'intersoccer-reports-rosters'); ?></h2>
                <canvas id="regionChart" width="400" height="200"></canvas>
                <script>
                    var regionChartData = {
                        labels: <?php echo $region_labels; ?>,
                        values: <?php echo $region_values; ?>
                    };
                </script>
            </div>

            <div class="chart-box">
                <h2><?php _e('Age Distribution', 'intersoccer-reports-rosters'); ?></h2>
                <canvas id="ageChart" width="400" height="200"></canvas>
                <script>
                    var ageChartData = {
                        labels: <?php echo $age_labels; ?>,
                        values: <?php echo $age_values; ?>
                    };
                </script>
            </div>

            <div class="chart-box">
                <h2><?php _e('Gender Distribution', 'intersoccer-reports-rosters'); ?></h2>
                <canvas id="genderChart" width="400" height="200"></canvas>
                <script>
                    var genderChartData = {
                        labels: <?php echo $gender_labels; ?>,
                        values: <?php echo $gender_values; ?>
                    };
                </script>
            </div>

            <div class="chart-box">
                <h2><?php _e('Weekly Attendance Trends', 'intersoccer-reports-rosters'); ?></h2>
                <canvas id="weeklyTrendsChart" width="400" height="200"></canvas>
                <script>
                    var weeklyTrendsChartData = {
                        labels: <?php echo $weekly_labels; ?>,
                        values: <?php echo $weekly_values; ?>
                    };
                </script>
            </div>
        </div>
    </div>
    <?php
}
}
