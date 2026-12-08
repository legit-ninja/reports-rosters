<?php
/**
 * Reports page for InterSoccer Reports and Rosters plugin.
 *
 * @package InterSoccer_Reports_Rosters
 * @version 1.3.98
 * @author Jeremy Lee
 */

defined('ABSPATH') or die('Restricted access');

// Start output buffering early - but NOT for AJAX requests
if (!defined('DOING_AJAX') || !DOING_AJAX) {
    ob_start();
}
require_once dirname(__FILE__) . '/reporting-discounts.php';
require_once dirname(__FILE__) . '/reports-ui.php';
require_once dirname(__FILE__) . '/reports-data.php';
require_once dirname(__FILE__) . '/reports-export.php';
require_once dirname(__FILE__) . '/reports-ajax.php';
require_once dirname(__FILE__) . '/booking-report-planning.php';
require_once dirname(__DIR__) . '/vendor/autoload.php';
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Cell\DataType;

/**
 * Enqueue jQuery UI Datepicker and AJAX for auto-apply filters.
 */
function intersoccer_enqueue_datepicker() {
    if (isset($_GET['page']) && $_GET['page'] === 'intersoccer-reports') {
        wp_enqueue_script('jquery-ui-datepicker');
        wp_enqueue_style('jquery-ui-css', '//code.jquery.com/ui/1.12.1/themes/base/jquery-ui.css');
        wp_enqueue_script('intersoccer-reports', plugin_dir_url(__FILE__) . '../js/reports.js', ['jquery'], '1.4.3', true);
        wp_localize_script('intersoccer-reports', 'intersoccer_reports_ajax', [
            'ajaxurl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('intersoccer_reports_filter'),
        ]);
        
        // Enhanced inline script with better UX
        wp_add_inline_script('intersoccer-reports', '
            jQuery(document).ready(function($) {
                console.log("InterSoccer: Reports JavaScript loaded and document ready");
                // Debounce timer shared by the column picker and planning options.
                let updateTimeout = null;
                // One filter request at a time: a new request aborts the one in flight.
                let intersoccerReportRequest = null;
                
                // Enhanced datepicker with better options
                $("#start_date, #end_date").datepicker({
                    dateFormat: "yy-mm-dd",
                    changeMonth: true,
                    changeYear: true,
                    yearRange: "2020:+2",
                    maxDate: "+1y",
                    onSelect: function() {
                        validateDateRange();
                        intersoccerUpdateReport();
                    }
                });
                
                // Also trigger update on manual input changes (for when users type dates)
                var dateUpdateTimeout;
                $("#start_date, #end_date").on("change blur", function() {
                    clearTimeout(dateUpdateTimeout);
                    dateUpdateTimeout = setTimeout(function() {
                        if (validateDateRange()) {
                            intersoccerUpdateReport();
                        }
                    }, 500); // Debounce manual input
                });
                
                // Auto-filter on input changes with debouncing
                $("#region, #year").on("change", function() {
                    intersoccerUpdateReport();
                });
                
                // Toggle columns panel visibility
                $("#toggle-columns").on("click", function(e) {
                    e.preventDefault();
                    $("#columns-panel").slideToggle(200);
                    var buttonText = $("#columns-panel").is(":visible") ? "Hide Columns" : "Show/Hide Columns";
                    $(this).text(buttonText);
                });
                
                // Debounced column checkbox changes
                $("input[name=\'columns[]\']").on("change", function() {
                    clearTimeout(updateTimeout);
                    updateTimeout = setTimeout(intersoccerUpdateReport, 300);
                });
                
                // Planning options refresh the report
                $("#include_cancelled, #event_start_from, #event_start_to, #planning_summary").on("change", function() {
                    clearTimeout(updateTimeout);
                    updateTimeout = setTimeout(intersoccerUpdateReport, 300);
                });

                // Date range validation
                function validateDateRange() {
                    var startDate = $("#start_date").val();
                    var endDate = $("#end_date").val();
                    var errorMsg = $("#date-error-message");
                    
                    if (startDate && endDate) {
                        if (new Date(startDate) > new Date(endDate)) {
                            errorMsg.show().text("Start date must be before end date");
                            $("#export-booking-report").prop("disabled", true);
                            return false;
                        }
                    }
                    errorMsg.hide();
                    $("#export-booking-report").prop("disabled", false);
                    return true;
                }
                
                function intersoccerFormatLocalYmd(dateObj) {
                    var y = dateObj.getFullYear();
                    var m = String(dateObj.getMonth() + 1).padStart(2, "0");
                    var d = String(dateObj.getDate()).padStart(2, "0");
                    return y + "-" + m + "-" + d;
                }
                
                // Quick date range buttons
                $(".quick-date-range").on("click", function(e) {
                    e.preventDefault();
                    var range = $(this).data("range");
                    var today = new Date();
                    var startDate, endDate;
                    
                    switch(range) {
                        case "today":
                            startDate = endDate = today;
                            break;
                        case "week":
                            startDate = new Date(today.getFullYear(), today.getMonth(), today.getDate() - 7);
                            endDate = today;
                            break;
                        case "month":
                            startDate = new Date(today.getFullYear(), today.getMonth() - 1, today.getDate());
                            endDate = today;
                            break;
                        case "quarter":
                            startDate = new Date(today.getFullYear(), today.getMonth() - 3, today.getDate());
                            endDate = today;
                            break;
                        case "year":
                            startDate = new Date(today.getFullYear() - 1, today.getMonth(), today.getDate());
                            endDate = today;
                            break;
                        case "clear":
                            $("#start_date, #end_date").val("");
                            intersoccerUpdateReport();
                            return;
                    }
                    
                    $("#start_date").val(intersoccerFormatLocalYmd(startDate));
                    $("#end_date").val(intersoccerFormatLocalYmd(endDate));
                    validateDateRange();
                    intersoccerUpdateReport();
                });
                
                // Enhanced update function with loading states
                function intersoccerUpdateReport() {
                    console.log("InterSoccer: intersoccerUpdateReport called");
                    if (!validateDateRange()) return;
                    
                    var $loadingIndicator = $("#loading-indicator");
                    var $tableContainer = $("#intersoccer-report-table");
                    var $totalsContainer = $("#intersoccer-report-totals");
                    
                    // Show loading state
                    $loadingIndicator.show();
                    $tableContainer.addClass("loading");
                    $("#export-booking-report").prop("disabled", true).text("Loading...");
                    
                    var formData = {
                        action: "intersoccer_filter_report",
                        nonce: intersoccer_reports_ajax.nonce,
                        start_date: $("#start_date").val(),
                        end_date: $("#end_date").val(),
                        year: $("#year").val(),
                        region: $("#region").val(),
                        columns: $("input[name=\'columns[]\']:checked").map(function() { 
                            return this.value; 
                        }).get(),
                        include_cancelled: $("#include_cancelled").is(":checked") ? 1 : 0,
                        event_start_from: $("#event_start_from").val() || "",
                        event_start_to: $("#event_start_to").val() || "",
                        planning_summary: $("#planning_summary").is(":checked") ? 1 : 0
                    };
                    
                    console.log("InterSoccer: Sending AJAX request with data:", formData);
                    
                    if (intersoccerReportRequest && typeof intersoccerReportRequest.abort === "function") {
                        intersoccerReportRequest.abort();
                    }
                    intersoccerReportRequest = $.ajax({
                        url: intersoccer_reports_ajax.ajaxurl,
                        type: "POST",
                        data: formData,
                        timeout: 30000,
                        success: function(response) {
                            console.log("InterSoccer: AJAX success response:", response);
                            if (response.success) {
                                $tableContainer.html(response.data.table).removeClass("loading");
                                $totalsContainer.html(response.data.totals);
                                
                                // Update record count (use provided count or count rows as fallback)
                                var recordCount = response.data.record_count || $(response.data.table).find("tbody tr").length;
                                $("#record-count").text(recordCount + " records found");
                                console.log("InterSoccer: Updated record count to " + recordCount);
                                
                            } else {
                                $tableContainer.html("<p class=\"error\">Error: " + (response.data.message || "Unknown error") + "</p>");
                                console.error("Filter error:", response.data.message);
                            }
                        },
                        error: function(xhr, status, error) {
                            if (status === "abort") {
                                return; // Replaced by a newer request.
                            }
                            console.error("AJAX error:", error, xhr.responseText);
                            $tableContainer.html("<p class=\"error\">Connection error. Please try again.</p>");
                            console.error("AJAX error:", error);
                        },
                        complete: function(xhr, status) {
                            if (status === "abort") {
                                return;
                            }
                            $loadingIndicator.hide();
                            $("#export-booking-report").prop("disabled", false).text("Export to Excel");
                        }
                    });
                }
                
                // Enhanced export with current filters
                $("#export-booking-report").on("click", function(e) {
                    e.preventDefault();
                    
                    if (!validateDateRange()) {
                        alert("Please fix date range errors before exporting.");
                        return;
                    }
                    
                    var $exportBtn = $(this);
                    $exportBtn.prop("disabled", true).text("Exporting...");
                    
                    // Always read the form as it is now: ticked columns, dates
                    // and planning options. Stored filters can be stale.
                    var exportData = {
                        start_date: $("#start_date").val(),
                        end_date: $("#end_date").val(),
                        year: $("#year").val(),
                        region: $("#region").val(),
                        columns: $("input[name=\'columns[]\']:checked").map(function() { 
                            return this.value; 
                        }).get(),
                        include_cancelled: $("#include_cancelled").is(":checked") ? 1 : 0,
                        event_start_from: $("#event_start_from").val() || "",
                        event_start_to: $("#event_start_to").val() || "",
                        planning_summary: $("#planning_summary").is(":checked") ? 1 : 0
                    };
                    
                    exportData.action = "intersoccer_export_booking_report";
                    exportData.nonce = intersoccer_reports_ajax.nonce;
                    exportData.sync_to_office365 = $("#sync-to-office365").is(":checked") ? 1 : 0;
                    
                    $.ajax({
                        url: intersoccer_reports_ajax.ajaxurl,
                        type: "POST",
                        data: exportData,
                        timeout: 60000,
                        success: function(response) {
                            if (response.success) {
                                // Create and trigger download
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
                                
                                // Show success message; include Office 365 sync status if present
                                var msg = "Export completed successfully!";
                                if (response.data.synced === true) {
                                    msg = "Export completed and synced to Office 365.";
                                } else if (response.data.synced === false && response.data.sync_error) {
                                    msg = "Export completed. Sync to Office 365 failed: " + response.data.sync_error;
                                }
                                showNotification(msg, response.data.synced === false && response.data.sync_error ? "warning" : "success");
                            } else {
                                showNotification("Export failed: " + (response.data.message || "Unknown error"), "error");
                                console.error("Export error:", response.data.message);
                            }
                        },
                        error: function(xhr, status, error) {
                            if (status === "timeout") {
                                showNotification("Export timeout. Please try with a smaller date range.", "error");
                            } else {
                                showNotification("Export failed: Connection error", "error");
                            }
                            console.error("AJAX export error:", error);
                        },
                        complete: function() {
                            $exportBtn.prop("disabled", false).text("Export to Excel");
                        }
                    });
                });
                
                // Notification system
                function showNotification(message, type) {
                    var $notification = $("<div class=\"notice notice-" + type + " is-dismissible\"><p>" + message + "</p></div>");
                    $(".wrap h1").after($notification);
                    setTimeout(function() {
                        $notification.fadeOut();
                    }, 5000);
                }
                
                // Initialize with current data
                // Set default dates if fields are empty on page load
                if (!$("#start_date").val() && !$("#end_date").val()) {
                    var today = new Date();
                    var thirtyDaysAgo = new Date(today.getFullYear(), today.getMonth(), today.getDate() - 30);
                    $("#start_date").val(intersoccerFormatLocalYmd(thirtyDaysAgo));
                    $("#end_date").val(intersoccerFormatLocalYmd(today));
                }
                console.log("InterSoccer: About to call initial intersoccerUpdateReport");
                intersoccerUpdateReport();
            });
        ');
        
        // Add custom CSS for better UX
        wp_add_inline_style('jquery-ui-css', '
            .intersoccer-filters {
                background: #f9f9f9;
                border: 1px solid #ddd;
                border-radius: 4px;
                padding: 20px;
                margin: 20px 0;
            }
            .filter-row {
                display: flex;
                gap: 15px;
                align-items: center;
                margin-bottom: 15px;
                flex-wrap: wrap;
            }
            .filter-group {
                display: flex;
                flex-direction: column;
                gap: 5px;
            }
            .filter-group label {
                font-weight: 600;
                font-size: 13px;
            }
            .intersoccer-filters .filter-row {
                align-items: flex-end;
            }
            .intersoccer-filters .filter-row > .filter-group {
                flex: 0 0 auto;
                min-width: 150px;
            }
            .intersoccer-filters .filter-group input[type="text"],
            .intersoccer-filters .filter-group input[type="number"] {
                box-sizing: border-box;
                width: 100%;
                max-width: 100%;
            }
            .quick-dates {
                display: flex;
                gap: 10px;
                flex-wrap: wrap;
            }
            .quick-date-range {
                padding: 4px 8px;
                font-size: 12px;
                border-radius: 3px;
                border: 1px solid #ccc;
                background: #fff;
                cursor: pointer;
                text-decoration: none;
            }
            .quick-date-range:hover {
                background: #f0f0f0;
            }
            .columns-grid {
                display: grid;
                grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
                gap: 10px;
                margin-top: 10px;
            }
            .column-checkbox {
                display: flex;
                align-items: center;
                gap: 8px;
                padding: 5px;
                background: #fff;
                border-radius: 3px;
                border: 1px solid #e0e0e0;
            }
            #loading-indicator {
                display: none;
                color: #0073aa;
                font-weight: 600;
            }
            .loading {
                opacity: 0.6;
                pointer-events: none;
            }
            #date-error-message {
                color: #d63638;
                font-size: 13px;
                margin-top: 5px;
                display: none;
            }
            .stats-bar {
                display: flex;
                justify-content: space-between;
                align-items: center;
                margin: 15px 0;
                padding: 10px;
                background: #fff;
                border-left: 4px solid #0073aa;
            }
            #record-count {
                font-weight: 600;
                color: #0073aa;
            }
            .intersoccer-reports-rosters-reports-tab h1 {
                display: flex;
                align-items: center;
                gap: 10px;
            }
            .intersoccer-reports-rosters-reports-tab p {
                color: #666;
                font-style: italic;
                margin-bottom: 20px;
            }
        ');
    }
}
add_action('admin_enqueue_scripts', 'intersoccer_enqueue_datepicker');

/**
 * Handle AJAX filter request for booking report.
 */
add_action('wp_ajax_intersoccer_filter_report', 'intersoccer_filter_report_callback');

/**
 * Render the Booking Report tab content.
 */
function intersoccer_render_booking_report_tab() {
    if (!function_exists('intersoccer_booking_report_site_today_ymd')) {
        require_once dirname(__FILE__) . '/financial-attribution-helpers.php';
    }
    // Get current filters from URL or defaults
    $default_end_date = intersoccer_booking_report_site_today_ymd();
    $default_start_ymd = intersoccer_booking_report_normalize_ymd($default_end_date);
    $default_start_date = $default_start_ymd
        ? DateTime::createFromFormat('!Y-m-d', $default_start_ymd)->modify('-30 days')->format('Y-m-d')
        : date('Y-m-d', strtotime('-30 days'));

    $start_date = isset($_GET['start_date']) && !empty($_GET['start_date']) 
        ? sanitize_text_field($_GET['start_date']) 
        : $default_start_date;
        
    $end_date = isset($_GET['end_date']) && !empty($_GET['end_date']) 
        ? sanitize_text_field($_GET['end_date']) 
        : $default_end_date;

    // Also update the year logic to use current year as fallback only
    $year = isset($_GET['year']) ? sanitize_text_field($_GET['year']) : date('Y');
    
    // Default visible columns - focused view for finance team
    $default_columns = ['ref', 'booked', 'base_price', 'discount_amount', 'discounts_applied', 'stripe_fee', 'final_price', 
                       'class_name', 'venue', 'booker_email', 'booker_phone'];
    $visible_columns = isset($_GET['columns']) ? array_map('sanitize_text_field', (array)$_GET['columns']) : $default_columns;

    // Define all possible columns
    $all_columns = [
        'ref' => __('Reference', 'intersoccer-reports-rosters'),
        'booked' => __('Booking Date', 'intersoccer-reports-rosters'),
        'base_price' => __('Base Price (CHF)', 'intersoccer-reports-rosters'),
        'discount_amount' => __('Discount (listed) (CHF)', 'intersoccer-reports-rosters'),
        'discounts_applied' => __('Discounts Applied', 'intersoccer-reports-rosters'),
        'reimbursement' => __('Reimbursement (CHF)', 'intersoccer-reports-rosters'),
        'stripe_fee' => __('Stripe Fee (CHF)', 'intersoccer-reports-rosters'),
        'final_price' => __('Final Price (CHF)', 'intersoccer-reports-rosters'),
        'discount_codes' => __('Discount Codes Used', 'intersoccer-reports-rosters'),
        'class_name' => __('Event/Class Name', 'intersoccer-reports-rosters'),
        'start_date' => __('Event Start Date', 'intersoccer-reports-rosters'),
        'venue' => __('Venue', 'intersoccer-reports-rosters'),
        'booker_email' => __('Booker Email', 'intersoccer-reports-rosters'),
        'booker_phone' => __('Customer Phone', 'intersoccer-reports-rosters'),
        'attendee_name' => __('Child/Attendee Name', 'intersoccer-reports-rosters'),
        'attendee_age' => __('Attendee Age', 'intersoccer-reports-rosters'),
        'attendee_gender' => __('Attendee Gender', 'intersoccer-reports-rosters'),
        'parent_phone' => __('Emergency Phone', 'intersoccer-reports-rosters'),
    ];
    $all_columns = array_merge(
        $all_columns,
        intersoccer_brp_planning_columns(),
        function_exists('intersoccer_reports_discount_check_columns') ? intersoccer_reports_discount_check_columns() : []
    );
    ?>
    <div class="wrap intersoccer-reports-rosters-reports-tab">
        <h1><?php _e('Booking Report Dashboard', 'intersoccer-reports-rosters'); ?></h1>
        <p><?php _e('Filter and export detailed booking data with revenue analysis.', 'intersoccer-reports-rosters'); ?></p>
        
        <!-- Streamlined Filter Panel -->
        <div class="intersoccer-filters">
            <h3><?php _e('Filter Options', 'intersoccer-reports-rosters'); ?></h3>
            
            <!-- Primary Date Controls -->
            <div class="filter-row">
                <div class="filter-group">
                    <label for="start_date"><?php _e('Start Date:', 'intersoccer-reports-rosters'); ?></label>
                    <input type="text" name="start_date" id="start_date" value="<?php echo esc_attr($start_date); ?>" 
                           placeholder="YYYY-MM-DD" />
                </div>
                <div class="filter-group">
                    <label for="end_date"><?php _e('End Date:', 'intersoccer-reports-rosters'); ?></label>
                    <input type="text" name="end_date" id="end_date" value="<?php echo esc_attr($end_date); ?>" 
                           placeholder="YYYY-MM-DD" />
                </div>
                <div class="filter-group">
                    <label for="year"><?php _e('Year (if no dates):', 'intersoccer-reports-rosters'); ?></label>
                    <input type="number" name="year" id="year" value="<?php echo esc_attr($year); ?>" 
                           min="2020" max="<?php echo date('Y') + 2; ?>" />
                </div>
            </div>
            
            <!-- Quick Date Range Buttons -->
            <div class="filter-row">
                <strong><?php _e('Quick Ranges:', 'intersoccer-reports-rosters'); ?></strong>
                <div class="quick-dates">
                    <a href="#" class="quick-date-range button button-small" data-range="today"><?php _e('Today', 'intersoccer-reports-rosters'); ?></a>
                    <a href="#" class="quick-date-range button button-small" data-range="week"><?php _e('Last 7 Days', 'intersoccer-reports-rosters'); ?></a>
                    <a href="#" class="quick-date-range button button-small" data-range="month"><?php _e('Last 30 Days', 'intersoccer-reports-rosters'); ?></a>
                    <a href="#" class="quick-date-range button button-small" data-range="quarter"><?php _e('Last 3 Months', 'intersoccer-reports-rosters'); ?></a>
                    <a href="#" class="quick-date-range button button-small" data-range="year"><?php _e('Last Year', 'intersoccer-reports-rosters'); ?></a>
                    <a href="#" class="quick-date-range button button-small" data-range="clear"><?php _e('Clear Dates', 'intersoccer-reports-rosters'); ?></a>
                </div>
            </div>
            
            <div id="date-error-message"></div>
            
            <!-- Collapsible Column Selection -->
            <div class="filter-row" style="flex-direction: column; align-items: flex-start;">
                <div style="display: flex; align-items: center; gap: 10px;">
                    <h4 style="margin: 0;"><?php _e('Columns to Display', 'intersoccer-reports-rosters'); ?></h4>
                    <button type="button" id="toggle-columns" class="button button-small" style="font-size: 12px;">
                        <?php _e('Show/Hide Columns', 'intersoccer-reports-rosters'); ?>
                    </button>
                </div>
                <div id="columns-panel" class="columns-grid" style="display: none; margin-top: 10px;">
                    <?php foreach ($all_columns as $key => $label): ?>
                        <label class="column-checkbox">
                            <input type="checkbox" name="columns[]" value="<?php echo esc_attr($key); ?>" 
                                   <?php checked(in_array($key, $visible_columns)); ?> />
                            <span><?php echo esc_html($label); ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- Planning options: all off by default, so the default report is unchanged -->
            <div class="filter-row" id="planning-options">
                <strong><?php _e('Planning options:', 'intersoccer-reports-rosters'); ?></strong>
                <label><input type="checkbox" id="include_cancelled" value="1" /> <?php _e('Include cancelled orders (flagged)', 'intersoccer-reports-rosters'); ?></label>
                <label for="event_start_from"><?php _e('Event start from:', 'intersoccer-reports-rosters'); ?></label>
                <input type="date" id="event_start_from" value="" />
                <label for="event_start_to"><?php _e('to:', 'intersoccer-reports-rosters'); ?></label>
                <input type="date" id="event_start_to" value="" />
                <label><input type="checkbox" id="planning_summary" value="1" /> <?php _e('Show planning summary', 'intersoccer-reports-rosters'); ?></label>
            </div>
        </div>
        
        <!-- Stats and Export Bar -->
        <div class="stats-bar">
            <div>
                <span id="loading-indicator">🔄 Loading data...</span>
                <span id="record-count">0 records found</span>
            </div>
            <div style="display: flex; align-items: center; gap: 15px;">
                <small style="color: #666; font-style: italic;">
                    <?php _e('Note: All columns available in Excel export', 'intersoccer-reports-rosters'); ?>
                </small>
                <button id="export-booking-report" class="button button-primary">
                    ↓ <?php _e('Export to Excel', 'intersoccer-reports-rosters'); ?>
                </button>
                <label style="margin-left:10px;"><input type="checkbox" id="sync-to-office365" name="sync_to_office365" value="1" /> <?php _e('Also sync to Office 365', 'intersoccer-reports-rosters'); ?></label>
            </div>
        </div>
        
        <!-- Results Section -->
        <div id="intersoccer-report-totals"></div>
        <div id="intersoccer-report-table"></div>
    </div>
    <?php
}

/**
 * Generate booking report Excel for given date range (for AJAX and scheduled sync).
 *
 * @param string      $start_date Start date Y-m-d.
 * @param string      $end_date   End date Y-m-d.
 * @param int         $year       Year.
 * @return array{filename: string, content: string}|null Null if no data.
 */
function intersoccer_office365_generate_booking_report_xlsx($start_date, $end_date, $year) {
    $report_data = intersoccer_get_financial_booking_report($start_date, $end_date, $year, '');
    if (empty($report_data['data'])) {
        return null;
    }
    $default_columns = [
        'ref', 'booked', 'base_price', 'discount_amount', 'reimbursement', 'stripe_fee', 'final_price', 'discount_codes',
        'class_name', 'start_date', 'venue', 'booker_email', 'attendee_name', 'attendee_age', 'attendee_gender', 'parent_phone'
    ];
    // No planning options are set for the scheduled export, so the planning
    // step (extra queries per line) is skipped and the file is the plain report.
    return intersoccer_office365_build_booking_report_xlsx($report_data, $start_date, $end_date, $year, $default_columns);
}

/**
 * Build booking report Excel from report data (shared by AJAX and cron).
 *
 * @param array       $report_data    From intersoccer_get_financial_booking_report.
 * @param string      $start_date     Start date.
 * @param string      $end_date       End date.
 * @param int         $year           Year.
 * @param array|null  $visible_columns Column keys; default if null.
 * @param array       $options        Optional: 'summary' => true adds the planning Summary sheet
 *                                    (needs $report_data['planning_summary']); planning options for its notes.
 * @return array{filename: string, content: string}
 */
function intersoccer_office365_build_booking_report_xlsx($report_data, $start_date, $end_date, $year, $visible_columns = null, array $options = []) {
    if ($visible_columns === null) {
        $visible_columns = [
            'ref', 'booked', 'base_price', 'discount_amount', 'reimbursement', 'stripe_fee', 'final_price', 'discount_codes',
            'class_name', 'start_date', 'venue', 'booker_email', 'attendee_name', 'attendee_age', 'attendee_gender', 'parent_phone'
        ];
    }

    $spreadsheet = new Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
        
        // Create descriptive sheet title
        $date_range = '';
        if ($start_date && $end_date) {
            $date_range = date_i18n('M j', strtotime($start_date)) . ' - ' . date_i18n('M j Y', strtotime($end_date));
        } else {
            $date_range = $year;
        }
        $sheet_title = 'Enhanced Bookings ' . $date_range;
        
        // Sanitize sheet title for Excel (remove invalid characters)
        // Excel sheet names cannot contain: : \ / ? * [ ]
        // Also remove spaces and dashes which cause issues in cell references (like "Sheet Name!A1")
        // Replace spaces and dashes with underscores for safety
        $sheet_title = str_replace([':', '\\', '/', '?', '*', '[', ']', "'", '"', ' ', '-'], '_', $sheet_title);
        // Remove multiple consecutive underscores
        $sheet_title = preg_replace('/_+/', '_', $sheet_title);
        // Remove leading/trailing underscores
        $sheet_title = trim($sheet_title, "_ \t\n\r\0\x0B");
        // Limit to 31 characters (Excel limit) - do this after sanitization
        $sheet_title = substr($sheet_title, 0, 31);
        // Final trim to ensure no leading/trailing underscores
        $sheet_title = trim($sheet_title, '_');
        // Ensure it's not empty
        if (empty($sheet_title)) {
            $sheet_title = 'Enhanced_Bookings';
        }
        // Ensure it doesn't start with a number (Excel doesn't allow this)
        if (preg_match('/^\d/', $sheet_title)) {
            $sheet_title = 'Bookings_' . $sheet_title;
            $sheet_title = substr($sheet_title, 0, 31);
        }
        
        try {
            $sheet->setTitle($sheet_title);
            error_log('InterSoccer ENHANCED: Set sheet title to: ' . $sheet_title);
        } catch (\Exception $e) {
            // Fallback to safe default if title setting fails
            error_log('InterSoccer ENHANCED: Failed to set sheet title "' . $sheet_title . '": ' . $e->getMessage());
            try {
                $sheet->setTitle('Enhanced Bookings');
            } catch (\Exception $e2) {
                error_log('InterSoccer ENHANCED: Failed to set fallback sheet title: ' . $e2->getMessage());
            }
        }
        
        // Define column headers with enhanced discount information
        $all_columns = [
            'ref' => __('Reference', 'intersoccer-reports-rosters'),
            'order_id' => __('Order ID', 'intersoccer-reports-rosters'),
            'booked' => __('Booking Date', 'intersoccer-reports-rosters'),
            'base_price' => __('Base Price (CHF)', 'intersoccer-reports-rosters'),
            'discount_amount' => __('Total Discount (listed) (CHF)', 'intersoccer-reports-rosters'),
            'discounts_applied' => __('Discounts Applied', 'intersoccer-reports-rosters'),
            'reimbursement' => __('Reimbursement (CHF)', 'intersoccer-reports-rosters'),
            'stripe_fee' => __('Stripe Fee (CHF)', 'intersoccer-reports-rosters'),
            'final_price' => __('Final Price (CHF)', 'intersoccer-reports-rosters'),
            'discount_codes' => __('Discount Details', 'intersoccer-reports-rosters'),
            'class_name' => __('Event/Class Name', 'intersoccer-reports-rosters'),
            'start_date' => __('Event Start Date', 'intersoccer-reports-rosters'),
            'venue' => __('Venue', 'intersoccer-reports-rosters'),
            'booker_email' => __('Booker Email', 'intersoccer-reports-rosters'),
            'booker_phone' => __('Customer Phone', 'intersoccer-reports-rosters'),
            'attendee_name' => __('Attendee Name', 'intersoccer-reports-rosters'),
            'attendee_age' => __('Age', 'intersoccer-reports-rosters'),
            'attendee_gender' => __('Gender', 'intersoccer-reports-rosters'),
            'parent_phone' => __('Emergency Phone', 'intersoccer-reports-rosters'),
        ];
        if (function_exists('intersoccer_brp_planning_columns')) {
            $all_columns = array_merge($all_columns, intersoccer_brp_planning_columns());
        }
        if (function_exists('intersoccer_reports_discount_check_columns')) {
            $all_columns = array_merge($all_columns, intersoccer_reports_discount_check_columns());
        }

        // Create header row
        $header_row = [];
        foreach ($visible_columns as $key) {
            if (isset($all_columns[$key])) {
                $header_row[] = $all_columns[$key];
            }
        }
        $sheet->fromArray($header_row, null, 'A1');

        // Style header row
        $header_range = 'A1:' . \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(max(1, count($header_row))) . '1';
        $sheet->getStyle($header_range)->getFont()->setBold(true);
        $sheet->getStyle($header_range)->getFill()
              ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
              ->getStartColor()->setARGB('FF4472C4');
        $sheet->getStyle($header_range)->getFont()->getColor()->setARGB('FFFFFFFF');

        // Add data rows
        $row_index = 2;
        $brp_marker_column = function_exists('intersoccer_brp_cancelled_marker_column')
            ? intersoccer_brp_cancelled_marker_column((array) $visible_columns)
            : '';
        foreach ($report_data['data'] as $data_row) {
            $excel_row = [];
            foreach ($visible_columns as $key) {
                $value = $data_row[$key] ?? '';
                
                // Clean numeric values for Excel
                if (in_array($key, ['base_price', 'discount_amount', 'discount_real', 'reimbursement', 'final_price'])) {
                    $excel_row[] = floatval(str_replace([',', ' CHF'], '', $value));
                } else {
                    if ($key === $brp_marker_column
                        && is_array($data_row)
                        && function_exists('intersoccer_brp_row_needs_cancelled_marker')
                        && intersoccer_brp_row_needs_cancelled_marker($data_row, (array) $visible_columns)) {
                        $value = intersoccer_brp_cancelled_marker_text($value);
                    }
                    $excel_row[] = $value;
                }
            }
            $sheet->fromArray($excel_row, null, 'A' . $row_index);
            $row_index++;
        }

        // Format currency columns
        foreach ($visible_columns as $col_index => $key) {
            if (in_array($key, ['base_price', 'discount_amount', 'discount_real', 'reimbursement', 'final_price'])) {
                $col_letter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col_index + 1);
                $range = $col_letter . '2:' . $col_letter . ($row_index - 1);
                $sheet->getStyle($range)->getNumberFormat()->setFormatCode('#,##0.00 "CHF"');
            }
        }

        // ENHANCED: Add comprehensive financial summary for finance team
        $totals_start = $row_index + 2;
        
        // Title row with error handling
        // Skip mergeCells to avoid PhpSpreadsheet internal reference issues
        // Just set the value in column A - it will display fine without merging
        try {
            // Use setCellValueExplicit to force text
            $title_text = 'FINANCIAL SUMMARY';
            $cell_ref = 'A' . $totals_start;
            $sheet->setCellValueExplicit($cell_ref, $title_text, DataType::TYPE_STRING);
            
            // Apply styling with individual try-catch for each operation
            try {
                $style = $sheet->getStyle($cell_ref);
                $style->getFont()->setBold(true)->setSize(14);
                $style->getFont()->getColor()->setARGB('FF0073AA');
            } catch (\Exception $e) {
                error_log('InterSoccer ENHANCED: Failed to style title row at ' . $cell_ref . ': ' . $e->getMessage());
            }
            
            // Skip mergeCells - it's causing issues with PhpSpreadsheet's internal reference handling
            // The text will display in column A, which is acceptable
        } catch (\Exception $e) {
            error_log('InterSoccer ENHANCED: Error setting title row at ' . $totals_start . ': ' . $e->getMessage());
            // Skip title row if it fails, but continue with summary
            $totals_start++;
        }
        
        // Enhanced summary with discount breakdowns
        // Safely calculate values with error handling
        $net_revenue = (float)$report_data['totals']['final_price'] - (float)$report_data['totals']['reimbursement'];
        $avg_order_value = function_exists('intersoccer_brp_average_order_value')
            ? intersoccer_brp_average_order_value((array) $report_data['totals'])
            : ($report_data['totals']['bookings'] > 0 ? (float)$report_data['totals']['final_price'] / (float)$report_data['totals']['bookings'] : 0);
        // Real discounts (Gross - Final); the listed amounts are for description only.
        $real_discount_total = function_exists('intersoccer_reports_totals_real_discount')
            ? intersoccer_reports_totals_real_discount((array) $report_data['totals'])
            : max(0.0, (float) $report_data['totals']['base_price'] - (float) $report_data['totals']['final_price']);
        $discount_rate = $report_data['totals']['base_price'] > 0 ? ($real_discount_total / (float)$report_data['totals']['base_price']) * 100 : 0;
        $refund_rate = $report_data['totals']['final_price'] > 0 ? ((float)$report_data['totals']['reimbursement'] / (float)$report_data['totals']['final_price']) * 100 : 0;
        
        // Ensure all calculated values are finite numbers
        $net_revenue = is_finite($net_revenue) ? $net_revenue : 0;
        $avg_order_value = is_finite($avg_order_value) ? $avg_order_value : 0;
        $discount_rate = is_finite($discount_rate) ? $discount_rate : 0;
        $refund_rate = is_finite($refund_rate) ? $refund_rate : 0;
        
        // Calculate discount type breakdowns
        $discount_type_totals = intersoccer_calculate_discount_type_breakdown(
            function_exists('intersoccer_brp_rows_for_money_totals')
                ? intersoccer_brp_rows_for_money_totals((array) $report_data['data'])
                : $report_data['data']
        );
        
        // Safely calculate discount effectiveness
        $discount_effectiveness = 0;
        if ($report_data['totals']['discount_amount'] > 0) {
            $discount_effectiveness = ((float)$discount_type_totals['sibling'] / (float)$report_data['totals']['discount_amount']) * 100;
            $discount_effectiveness = is_finite($discount_effectiveness) ? $discount_effectiveness : 0;
        }
        
        if (!function_exists('intersoccer_reports_booking_xlsx_summary_count_rows')) {
            require_once plugin_dir_path(__FILE__) . 'reporting-discounts.php';
        }
        $booking_count_rows = function_exists('intersoccer_reports_booking_xlsx_summary_count_rows')
            ? intersoccer_reports_booking_xlsx_summary_count_rows($report_data['totals'])
            : [
                ['Total Bookings:', (int) ($report_data['totals']['bookings'] ?? 0), 'Listed rows'],
                ['Total places:', (int) ($report_data['totals']['places'] ?? 0), 'Sum of line quantities'],
            ];

        $summary_data = [
            ['Metric', 'Value', 'Notes'],
            function_exists('intersoccer_brp_cancelled_included_note') && isset($report_data['totals'])
                ? array_replace($booking_count_rows[0], [2 => trim($booking_count_rows[0][2] . intersoccer_brp_cancelled_included_note((array) $report_data['totals']))])
                : $booking_count_rows[0],
            $booking_count_rows[1],
            [
                function_exists('intersoccer_reports_zero_total_buyclub_bookings_footer_label')
                    ? intersoccer_reports_zero_total_buyclub_bookings_footer_label(
                        (int) ($report_data['totals']['zero_total_buyclub_bookings'] ?? 0)
                    )
                    : sprintf(
                        'of which zero-total BuyClub bookings: %d',
                        (int) ($report_data['totals']['zero_total_buyclub_bookings'] ?? 0)
                    ),
                '',
                '',
            ],
            ['Gross Revenue:', (float)$report_data['totals']['base_price'], 'Before any discounts applied'],
            [__('Listed discounts (description only, not money)', 'intersoccer-reports-rosters'), '', ''],
            ['Total Discounts:', (float)$report_data['totals']['discount_amount'], 'Listed discount amounts, for description only'],
            ['Discount Effectiveness (listed):', $discount_effectiveness, 'Sibling share of the listed discounts, in percent (listed amounts, not money)'],
            ['- Sibling Discounts:', (float)$discount_type_totals['sibling'], 'Multi-child camp/course discounts'],
            ['- Same Season Discounts:', (float)$discount_type_totals['same_season'], '50% second course same season'],
            ['- Coupon Discounts:', (float)$discount_type_totals['coupon'], 'Promotional codes used'],
            ['- Referral Code Discounts:', (float)$discount_type_totals['referral_first_order'], 'First-order referral code discounts'],
            ['- Points Redemption:', (float)$discount_type_totals['referral_points'], 'Loyalty points redeemed at checkout'],
            ['- Other Discounts:', (float)$discount_type_totals['other'], 'Legacy and other discount types'],
            [__('Real Discounts (Base − Final):', 'intersoccer-reports-rosters'), $real_discount_total, 'Reduction actually taken off the line prices'],
            ['Final Revenue:', (float)$report_data['totals']['final_price'], 'Line totals after the real discounts (Gross - Final)'],
            ['Reimbursements:', (float)$report_data['totals']['reimbursement'], 'Refunds processed'],
            ['NET REVENUE:', $net_revenue, 'Final revenue minus refunds. Stripe fees are not deducted'],
            ['', '', ''], // Spacer
            ['Average Order Value:', $avg_order_value, 'Final revenue per booking'],
            ['Discount Rate:', $discount_rate, 'Real discounts as a percentage of gross revenue'],
            ['Refund Rate:', $refund_rate, 'Percentage of final revenue refunded']
        ];
        
        $current_row = $totals_start + 1;
        foreach ($summary_data as $index => $summary_row) {
            try {
                // Safely set cell values with error handling
                $sheet->setCellValue('A' . $current_row, $summary_row[0]);
                
                // For numeric values, ensure they're valid before setting
                $cell_b_value = $summary_row[1];
                if (is_numeric($cell_b_value) && !is_finite($cell_b_value)) {
                    $cell_b_value = 0; // Replace NaN/Infinity with 0
                }
                $sheet->setCellValue('B' . $current_row, $cell_b_value);
                
                $sheet->setCellValue('C' . $current_row, $summary_row[2]);
            } catch (\Exception $e) {
                error_log('InterSoccer ENHANCED: Error setting cell values at row ' . $current_row . ': ' . $e->getMessage());
                // Continue with next row even if this one fails
                $current_row++;
                continue;
            }
            
            // Format the header row
            if ($index === 0) {
                $range = 'A' . $current_row . ':C' . $current_row;
                $sheet->getStyle($range)->getFont()->setBold(true);
                $sheet->getStyle($range)->getFill()
                      ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
                      ->getStartColor()->setARGB('FFE6F3FF');
            }
            // Format NET REVENUE row specially
            elseif ($summary_row[0] === 'NET REVENUE:') {
                $range = 'A' . $current_row . ':C' . $current_row;
                $sheet->getStyle($range)->getFont()->setBold(true)->setSize(12);
                $sheet->getStyle($range)->getFill()
                      ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
                      ->getStartColor()->setARGB('FFFFEB3B');
            }
            // Format discount category rows
            elseif (strpos($summary_row[0], '- ') === 0) {
                $sheet->getStyle('A' . $current_row)->getFont()->setItalic(true);
            }
            
            // Format currency values
            try {
                $use_chf = function_exists('intersoccer_reports_booking_xlsx_summary_uses_chf_currency_format')
                    ? intersoccer_reports_booking_xlsx_summary_uses_chf_currency_format((string) $summary_row[0], $summary_row[1])
                    : (is_numeric($summary_row[1]) && $summary_row[1] > 0 && !strpos($summary_row[0], 'Rate') && !strpos($summary_row[0], 'Bookings') && !strpos($summary_row[0], 'Average') && !strpos($summary_row[0], 'Effectiveness') && stripos($summary_row[0], 'places') === false);
                if ($use_chf) {
                    $sheet->getStyle('B' . $current_row)->getNumberFormat()->setFormatCode('#,##0.00 "CHF"');
                }
                // Format percentage values
                elseif (strpos($summary_row[0], 'Rate') !== false || strpos($summary_row[0], 'Effectiveness') !== false) {
                    $sheet->getStyle('B' . $current_row)->getNumberFormat()->setFormatCode('0.0"%"');
                    // Safely convert percentage - ensure it's numeric and valid
                    $percentage_value = is_numeric($summary_row[1]) ? ($summary_row[1] / 100) : 0;
                    if (is_finite($percentage_value)) {
                        $sheet->setCellValue('B' . $current_row, $percentage_value); // Convert to decimal for Excel
                    } else {
                        $sheet->setCellValue('B' . $current_row, 0); // Fallback for invalid values
                    }
                }
                // Format average order value
                elseif (strpos($summary_row[0], 'Average') !== false) {
                    $sheet->getStyle('B' . $current_row)->getNumberFormat()->setFormatCode('#,##0.00 "CHF"');
                }
            } catch (\Exception $e) {
                error_log('InterSoccer ENHANCED: Error formatting cell B' . $current_row . ': ' . $e->getMessage());
                // Continue even if formatting fails
            }
            
            $current_row++;
        }
        
        // Add Revenue by Product Type section
        $revenue_by_type = isset($report_data['revenue_by_type']) ? $report_data['revenue_by_type'] : null;
        if (!empty($revenue_by_type)) {
            try {
                $current_row += 2; // Add spacing
                
                // Section title
                $sheet->setCellValueExplicit('A' . $current_row, 'REVENUE BY PRODUCT TYPE', DataType::TYPE_STRING);
                $sheet->getStyle('A' . $current_row)->getFont()->setBold(true)->setSize(14);
                $sheet->getStyle('A' . $current_row)->getFont()->getColor()->setARGB('FF856404');
                $current_row++;
                
                // Note
                $sheet->setCellValueExplicit('A' . $current_row, 'CHF only, BuyClub excluded. Net = Final − Refunds.', DataType::TYPE_STRING);
                $sheet->getStyle('A' . $current_row)->getFont()->setItalic(true)->setSize(10);
                $current_row++;
                
                // Header row
                $type_headers = ['Product Type', 'Gross (CHF)', 'Final (CHF)', 'Net (CHF)', '% of Net', 'Bookings'];
                foreach ($type_headers as $col_idx => $header) {
                    $col_letter = chr(65 + $col_idx); // A, B, C, D, E, F
                    $sheet->setCellValue($col_letter . $current_row, $header);
                }
                $header_range = 'A' . $current_row . ':F' . $current_row;
                $sheet->getStyle($header_range)->getFont()->setBold(true);
                $sheet->getStyle($header_range)->getFill()
                      ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
                      ->getStartColor()->setARGB('FFFFEEBA');
                $current_row++;
                
                // Data rows
                foreach ($revenue_by_type as $type => $values) {
                    // Skip empty Other/Unmapped unless it has data
                    if ($type === 'Other/Unmapped' && $values['count'] === 0) {
                        continue;
                    }
                    
                    $sheet->setCellValue('A' . $current_row, $type);
                    $sheet->setCellValue('B' . $current_row, $values['gross']);
                    $sheet->setCellValue('C' . $current_row, $values['final']);
                    $sheet->setCellValue('D' . $current_row, $values['net']);
                    $sheet->setCellValue('E' . $current_row, $values['net_percent'] / 100); // Store as decimal 0-1
                    $sheet->setCellValue('F' . $current_row, $values['count']);
                    
                    // Format currency columns
                    $sheet->getStyle('B' . $current_row . ':D' . $current_row)->getNumberFormat()->setFormatCode('#,##0.00 "CHF"');
                    $sheet->getStyle('E' . $current_row)->getNumberFormat()->setFormatCode('0.0%');
                    
                    $current_row++;
                }
                
                // Total row
                $sheet->setCellValue('A' . $current_row, 'TOTAL');
                $sheet->setCellValue('B' . $current_row, (float)$report_data['totals']['base_price']);
                $sheet->setCellValue('C' . $current_row, (float)$report_data['totals']['final_price']);
                $sheet->setCellValue('D' . $current_row, $net_revenue);
                $sheet->setCellValue('E' . $current_row, 1); // 100%
                $sheet->setCellValue('F' . $current_row, (int)$report_data['totals']['bookings']);
                
                $total_range = 'A' . $current_row . ':F' . $current_row;
                $sheet->getStyle($total_range)->getFont()->setBold(true);
                $sheet->getStyle($total_range)->getFill()
                      ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
                      ->getStartColor()->setARGB('FFFFEEBA');
                $sheet->getStyle('B' . $current_row . ':D' . $current_row)->getNumberFormat()->setFormatCode('#,##0.00 "CHF"');
                $sheet->getStyle('E' . $current_row)->getNumberFormat()->setFormatCode('0.0%');
                
                $current_row++;
                $zero_buyclub_label = function_exists('intersoccer_reports_zero_total_buyclub_bookings_footer_label')
                    ? intersoccer_reports_zero_total_buyclub_bookings_footer_label(
                        (int) ($report_data['totals']['zero_total_buyclub_bookings'] ?? 0)
                    )
                    : sprintf(
                        'of which zero-total BuyClub bookings: %d',
                        (int) ($report_data['totals']['zero_total_buyclub_bookings'] ?? 0)
                    );
                $sheet->setCellValueExplicit('A' . $current_row, $zero_buyclub_label, DataType::TYPE_STRING);
                $current_row++;
            } catch (\Exception $e) {
                error_log('InterSoccer ENHANCED: Error adding revenue by type section: ' . $e->getMessage());
            }
        }

        // Add generation info at the bottom
        try {
            $info_row = $current_row + 1;
            $generation_info = 'Enhanced Report Generated: ' . date('Y-m-d H:i:s') . ' | ';
            if ($start_date && $end_date) {
                $generation_info .= "Period: {$start_date} to {$end_date} | ";
            } else {
                $generation_info .= "Year: {$year} | ";
            }
            $generation_info .= 'Records: ' . count($report_data['data']) . ' | Discount System: Enhanced | Product Type Breakdown: Included';
            
            // Use setCellValueExplicit to ensure it's treated as text, not formula
            $cell_ref = 'A' . $info_row;
            $sheet->setCellValueExplicit($cell_ref, $generation_info, DataType::TYPE_STRING);
            
            // Apply styling with error handling
            try {
                $style = $sheet->getStyle($cell_ref);
                $style->getFont()->setItalic(true)->setSize(10);
            } catch (\Exception $e) {
                error_log('InterSoccer ENHANCED: Failed to style generation info at ' . $cell_ref . ': ' . $e->getMessage());
            }
            
            // Skip mergeCells - it's causing issues with PhpSpreadsheet's internal reference handling
            // The text will display in column A, which is acceptable
        } catch (\Exception $e) {
            error_log('InterSoccer ENHANCED: Error adding generation info: ' . $e->getMessage());
            // Continue even if this fails
        }

        // Auto-size columns (with error handling)
        try {
            $max_cols = max(count($header_row), 4);
            // Ensure we don't exceed Excel's column limit (XFD = column 16384)
            $max_cols = min($max_cols, 40); // Planning columns can take the report past column Z
            for ($col_number = 1; $col_number <= $max_cols; $col_number++) {
                $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col_number);
                try {
                    $sheet->getColumnDimension($col)->setAutoSize(true);
                } catch (\Exception $e) {
                    // Log but continue if auto-size fails for a column
                    error_log('InterSoccer ENHANCED: Failed to auto-size column ' . $col . ': ' . $e->getMessage());
                }
            }
        } catch (\Exception $e) {
            // Log but continue if auto-size fails entirely
            error_log('InterSoccer ENHANCED: Failed to auto-size columns: ' . $e->getMessage());
        }

        if (!empty($options['summary']) && isset($report_data['planning_summary']) && function_exists('intersoccer_brp_add_summary_sheet')) {
            try {
                intersoccer_brp_add_summary_sheet($spreadsheet, (array) $report_data['planning_summary'], $options);
            } catch (\Throwable $e) {
                error_log('InterSoccer ENHANCED: Failed to add planning summary sheet: ' . $e->getMessage());
            }
        }

        // Generate and send file
        try {
            $writer = new Xlsx($spreadsheet);
            ob_start();
            $writer->save('php://output');
            $content = ob_get_clean();
            
            if (empty($content)) {
                throw new \Exception('Failed to generate Excel file content');
            }
        } catch (\Throwable $e) {
            ob_end_clean(); // Clean up output buffer
            error_log('InterSoccer ENHANCED: Excel generation error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            throw $e; // Re-throw to be caught by outer try-catch
        }

        // Create descriptive filename
        $filename_parts = ['enhanced_booking_report'];
        if ($start_date && $end_date) {
            $filename_parts[] = date('Y-m-d', strtotime($start_date)) . '_to_' . date('Y-m-d', strtotime($end_date));
        } else {
            $filename_parts[] = $year;
        }
        $filename_parts[] = date('Y-m-d_H-i-s');
        $filename = implode('_', $filename_parts) . '.xlsx';

    return ['content' => $content, 'filename' => $filename];
}

/**
 * Handle AJAX export request for booking report.
 */
function intersoccer_export_booking_report_callback() {
    check_ajax_referer('intersoccer_reports_filter', 'nonce');

    $can_use_booking_reports = function_exists('intersoccer_user_can_use_booking_reports')
        ? intersoccer_user_can_use_booking_reports()
        : current_user_can('manage_options');
    if (!$can_use_booking_reports) {
        wp_send_json_error(['message' => __('You do not have sufficient permissions to export this report.', 'intersoccer-reports-rosters')]);
        return;
    }

    $start_date = isset($_POST['start_date']) ? sanitize_text_field($_POST['start_date']) : '';
    $end_date = isset($_POST['end_date']) ? sanitize_text_field($_POST['end_date']) : '';
    $year = isset($_POST['year']) ? absint($_POST['year']) : date('Y');
    $visible_columns = isset($_POST['columns']) ? array_map('sanitize_text_field', (array)$_POST['columns']) : [
        'ref', 'booked', 'base_price', 'discount_amount', 'reimbursement', 'stripe_fee', 'final_price', 'discount_codes',
        'class_name', 'start_date', 'venue', 'booker_email', 'attendee_name', 'attendee_age', 'attendee_gender', 'parent_phone'
    ];

    if ($start_date && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $start_date)) {
        wp_send_json_error(['message' => 'Invalid start date format. Use YYYY-MM-DD.']);
    }
    if ($end_date && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end_date)) {
        wp_send_json_error(['message' => 'Invalid end date format. Use YYYY-MM-DD.']);
    }
    if ($start_date && $end_date && strtotime($start_date) > strtotime($end_date)) {
        wp_send_json_error(['message' => 'Start date must be before or equal to end date.']);
    }

    $planning_options = intersoccer_brp_read_options($_POST);

    try {
        $report_data = intersoccer_get_financial_booking_report($start_date, $end_date, $year, '');
        $report_data = intersoccer_brp_apply($report_data, $planning_options, $start_date, $end_date, $year);
        if (empty($report_data['data'])) {
            wp_send_json_error(['message' => __('No data available for export with current filters.', 'intersoccer-reports-rosters')]);
        }
        $result = intersoccer_office365_build_booking_report_xlsx(
            $report_data,
            $start_date,
            $end_date,
            $year,
            $visible_columns,
            // The Summary sheet comes only with a planning column or option.
            array_merge($planning_options, ['summary' => intersoccer_brp_wants_planning($visible_columns, $planning_options)])
        );
        $content = $result['content'];
        $filename = $result['filename'];

        $payload = [
            'content' => base64_encode($content),
            'filename' => $filename,
            'record_count' => count($report_data['data']),
            'file_size' => strlen($content),
            'enhancement' => 'Enhanced discount tracking enabled',
        ];
        if (!empty($_POST['sync_to_office365']) && class_exists('InterSoccer\ReportsRosters\Office365\SyncService')) {
            $service = new \InterSoccer\ReportsRosters\Office365\SyncService();
            if ($service->isEnabled()) {
                $upload = $service->uploadFile($filename, $content);
                $payload['synced'] = $upload['success'];
                $payload['sync_error'] = isset($upload['error']) ? $upload['error'] : null;
            }
        }
        wp_send_json_success($payload);
    } catch (\Throwable $e) {
        error_log('InterSoccer ENHANCED: Export error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
        wp_send_json_error([
            'message' => __('Enhanced export failed: ', 'intersoccer-reports-rosters') . $e->getMessage()
        ]);
    }
}
add_action('wp_ajax_intersoccer_export_booking_report', 'intersoccer_export_booking_report_callback');