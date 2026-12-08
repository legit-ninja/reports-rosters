<?php
/**
 * InterSoccer Reports - AJAX Functions
 *
 * @package InterSoccerReports
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Extract a div by id, including nested divs.
 *
 * A non-greedy match stops at the first inner closing tag and splits the financial summary.
 *
 * @param string $html
 * @param string $id
 * @return array{found:bool,inner:string,outer:string}
 */
function intersoccer_extract_balanced_div_by_id($html, $id) {
    $html = (string) $html;
    $id = (string) $id;
    $pattern = '/<div\b[^>]*\bid=["\']' . preg_quote($id, '/') . '["\'][^>]*>/i';
    if (!preg_match($pattern, $html, $open, PREG_OFFSET_CAPTURE)) {
        return ['found' => false, 'inner' => '', 'outer' => ''];
    }

    $start = (int) $open[0][1];
    $open_tag = (string) $open[0][0];
    $inner_start = $start + strlen($open_tag);
    $depth = 1;
    $offset = $inner_start;
    $length = strlen($html);

    while ($offset < $length && $depth > 0) {
        if (!preg_match('/<\/?div\b[^>]*>/i', $html, $tag, PREG_OFFSET_CAPTURE, $offset)) {
            break;
        }
        $tag_html = (string) $tag[0][0];
        $tag_pos = (int) $tag[0][1];
        $is_close = stripos($tag_html, '</div') === 0;
        if ($is_close) {
            $depth--;
            if ($depth === 0) {
                $outer_end = $tag_pos + strlen($tag_html);
                return [
                    'found' => true,
                    'inner' => substr($html, $inner_start, $tag_pos - $inner_start),
                    'outer' => substr($html, $start, $outer_end - $start),
                ];
            }
        } else {
            $depth++;
        }
        $offset = $tag_pos + strlen($tag_html);
    }

    return ['found' => false, 'inner' => '', 'outer' => ''];
}

/**
 * Handle AJAX filter request for booking report.
 */
function intersoccer_filter_report_callback() {
    check_ajax_referer('intersoccer_reports_filter', 'nonce');

    $can_use_booking_reports = function_exists('intersoccer_user_can_use_booking_reports')
        ? intersoccer_user_can_use_booking_reports()
        : current_user_can('manage_options');
    if (!$can_use_booking_reports) {
        wp_send_json_error(['message' => __('You do not have sufficient permissions to access this report.', 'intersoccer-reports-rosters')]);
        return;
    }

    $start_date = isset($_POST['start_date']) ? sanitize_text_field($_POST['start_date']) : '';
    $end_date = isset($_POST['end_date']) ? sanitize_text_field($_POST['end_date']) : '';
    $year = isset($_POST['year']) ? sanitize_text_field($_POST['year']) : date('Y');
    $region = isset($_POST['region']) ? sanitize_text_field($_POST['region']) : '';

    $allowed_financial_columns = [
        'ref',
        'booked',
        'base_price',
        'discount_amount',
        'discounts_applied',
        'stripe_fee',
        'final_price',
        'discount_codes',
        'class_name',
        'venue',
        'booker_email',
        'booker_phone',
    ];
    $default_columns = [
        'ref', 'booked', 'base_price', 'discount_amount', 'discounts_applied', 'stripe_fee', 'final_price',
        'class_name', 'venue', 'booker_email', 'booker_phone',
    ];
    $planning_columns = function_exists('intersoccer_brp_planning_columns') ? intersoccer_brp_planning_columns() : [];
    $discount_check_columns = function_exists('intersoccer_reports_discount_check_columns') ? intersoccer_reports_discount_check_columns() : [];
    $allowed_financial_columns = array_merge($allowed_financial_columns, array_keys($planning_columns), array_keys($discount_check_columns));
    $requested_columns = isset($_POST['columns'])
        ? array_map('sanitize_text_field', (array) $_POST['columns'])
        : $default_columns;
    $visible_columns = array_values(array_intersect($requested_columns, $allowed_financial_columns));
    if ($visible_columns === []) {
        $visible_columns = $default_columns;
    }

    // Use the simplified financial reporting function
    $report_data = intersoccer_get_financial_booking_report($start_date, $end_date, $year, $region);

    // Planning fields: only when a planning column or option is asked for, so
    // the default screen does no extra work and shows the same rows and totals.
    $planning_options = function_exists('intersoccer_brp_read_options') ? intersoccer_brp_read_options($_POST) : [];
    $wants_planning = function_exists('intersoccer_brp_wants_planning')
        ? intersoccer_brp_wants_planning((array) $visible_columns, (array) $planning_options)
        : false;
    if ($wants_planning && function_exists('intersoccer_brp_apply')) {
        $report_data = intersoccer_brp_apply($report_data, $planning_options, $start_date, $end_date, $year);
    }
    $revenue_by_type = isset($report_data['revenue_by_type']) ? $report_data['revenue_by_type'] : null;

    ob_start();
    ?>
    <div id="intersoccer-report-totals" class="report-totals" style="margin-bottom: 20px;">
        <?php intersoccer_render_enhanced_booking_totals($report_data['totals'], $report_data['data'], $revenue_by_type); ?>
        <?php
        if (!empty($planning_options['planning_summary']) && isset($report_data['planning_summary']) && function_exists('intersoccer_brp_render_summary_html')) {
            // Built from esc_html() pieces.
            echo intersoccer_brp_render_summary_html((array) $report_data['planning_summary'], (array) $planning_options); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        }
        ?>
    </div>
    <div id="intersoccer-report-table">
        <?php if (empty($report_data['data'])): ?>
            <p><?php _e('No data available for the selected filters.', 'intersoccer-reports-rosters'); ?></p>
        <?php else: ?>
            <style>
                .intersoccer-reports-rosters-reports-tab table.widefat th,
                .intersoccer-reports-rosters-reports-tab table.widefat td {
                    padding: 8px 12px;
                    font-size: 13px;
                }
                .intersoccer-reports-rosters-reports-tab table.widefat th {
                    background: #f8f9fa;
                    font-weight: 600;
                    border-bottom: 2px solid #dee2e6;
                }
                .intersoccer-reports-rosters-reports-tab table.widefat tbody tr:nth-child(even) {
                    background: #f8f9fa;
                }
                .intersoccer-reports-rosters-reports-tab table.widefat tbody tr:hover {
                    background: #e9ecef;
                }
            </style>
            <table class="widefat fixed">
                <thead>
                    <tr>
                        <?php
                        $all_columns = [
                            'ref' => __('Ref', 'intersoccer-reports-rosters'),
                            'booked' => __('Booked', 'intersoccer-reports-rosters'),
                            'base_price' => __('Base Price', 'intersoccer-reports-rosters'),
                            'discount_amount' => __('Discount (listed)', 'intersoccer-reports-rosters'),
                            'discounts_applied' => __('Discounts Applied', 'intersoccer-reports-rosters'),
                            'stripe_fee' => __('Stripe Fee', 'intersoccer-reports-rosters'),
                            'final_price' => __('Final Price', 'intersoccer-reports-rosters'),
                            'discount_codes' => __('Discount Codes', 'intersoccer-reports-rosters'),
                            'class_name' => __('Event', 'intersoccer-reports-rosters'),
                            'venue' => __('Venue', 'intersoccer-reports-rosters'),
                            'booker_email' => __('Email', 'intersoccer-reports-rosters'),
                            'booker_phone' => __('Customer Phone', 'intersoccer-reports-rosters'),
                        ];
                        $all_columns = array_merge($all_columns, $planning_columns, $discount_check_columns);
                        foreach ($visible_columns as $key): ?>
                            <th><?php echo esc_html($all_columns[$key]); ?></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $brp_marker_column = function_exists('intersoccer_brp_cancelled_marker_column')
                        ? intersoccer_brp_cancelled_marker_column((array) $visible_columns)
                        : '';
                    ?>
                    <?php foreach ($report_data['data'] as $row): ?>
                        <tr>
                            <?php foreach ($visible_columns as $key): ?>
                                <td>
                                    <?php
                                    // Check if key exists in row data
                                    if (isset($row[$key])) {
                                        $value = $row[$key];
                                        if ($key === $brp_marker_column
                                            && function_exists('intersoccer_brp_row_needs_cancelled_marker')
                                            && intersoccer_brp_row_needs_cancelled_marker((array) $row, (array) $visible_columns)) {
                                            $value = intersoccer_brp_cancelled_marker_text($value);
                                        }
                                        // Enhanced display for discount-related columns
                                        if ($key === 'discounts_applied' || $key === 'discount_codes') {
                                            // Show full text on hover for long discount strings
                                            echo '<span title="' . esc_attr($value) . '">' . esc_html($value) . '</span>';
                                        } else {
                                            echo esc_html($value);
                                        }
                                    } else {
                                        // Key doesn't exist in row data
                                        echo '—';
                                    }
                                    ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
    <?php
    $output = ob_get_clean();
    
    // Extract totals HTML from the output, including nested summary divs.
    $totals_block = intersoccer_extract_balanced_div_by_id($output, 'intersoccer-report-totals');
    $totals_html = !empty($totals_block['found']) ? $totals_block['inner'] : '';

    // Remove totals from table output since they're handled separately.
    $table_html = $output;
    if (!empty($totals_block['found']) && $totals_block['outer'] !== '') {
        $table_html = str_replace($totals_block['outer'], '', $output);
    }
    
    // Calculate record count
    $record_count = isset($report_data['data']) ? count($report_data['data']) : 0;
    wp_send_json_success([
        'table' => $table_html, 
        'totals' => $totals_html,
        'record_count' => $record_count
    ]);
}

/**
 * Render enhanced booking report totals.
 *
 * @param array      $totals         Aggregated totals.
 * @param array|null $report_data    Optional row data for discount-type breakdown.
 * @param array|null $revenue_by_type Deprecated - no longer rendered here (moved to own tab).
 */
function intersoccer_render_enhanced_booking_totals($totals, $report_data = null, $revenue_by_type = null) {
    if (empty($totals)) {
        echo '<p>No totals available.</p>';
        return;
    }
    
    $net_revenue = $totals['final_price'] - $totals['reimbursement'];
    $avg_order_value = function_exists('intersoccer_brp_average_order_value')
        ? intersoccer_brp_average_order_value((array) $totals)
        : ($totals['bookings'] > 0 ? $totals['final_price'] / $totals['bookings'] : 0);
    $discount_type_totals = [];

    if (is_array($report_data) && !empty($report_data) && function_exists('intersoccer_calculate_discount_type_breakdown')) {
        $discount_type_totals = intersoccer_calculate_discount_type_breakdown(
            function_exists('intersoccer_brp_rows_for_money_totals') && is_array($report_data)
                ? intersoccer_brp_rows_for_money_totals($report_data)
                : $report_data
        );
    }
    
    ?>
    <div class="report-summary" style="background: #f8f9fa; padding: 15px; margin-bottom: 20px; border-radius: 5px;">
        <h3 style="margin-top: 0; color: #0073aa;">Financial Summary</h3>
        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px;">
            <div class="summary-item">
                <strong><?php esc_html_e('Total Bookings:', 'intersoccer-reports-rosters'); ?></strong>
                <?php
                $booking_rows = (int) ($totals['bookings'] ?? 0);
                $booking_places = (int) ($totals['places'] ?? $booking_rows);
                echo esc_html(
                    (function_exists('intersoccer_reports_booking_footer_bookings_places_display')
                        ? intersoccer_reports_booking_footer_bookings_places_display($booking_rows, $booking_places)
                        : number_format($booking_rows) . ' (' . number_format($booking_places) . ' places)')
                    . (function_exists('intersoccer_brp_cancelled_included_note')
                        ? intersoccer_brp_cancelled_included_note($totals)
                        : '')
                );
                ?>
            </div>
            <div class="summary-item">
                <?php
                echo esc_html(
                    function_exists('intersoccer_reports_zero_total_buyclub_bookings_footer_label')
                        ? intersoccer_reports_zero_total_buyclub_bookings_footer_label(
                            (int) ($totals['zero_total_buyclub_bookings'] ?? 0)
                        )
                        : sprintf('of which zero-total BuyClub bookings: %d', (int) ($totals['zero_total_buyclub_bookings'] ?? 0))
                );
                ?>
            </div>
            <div class="summary-item">
                <strong>Gross Revenue:</strong> CHF <?php echo number_format($totals['base_price'], 2); ?>
            </div>
            <div class="summary-item" style="border-top:1px solid #eee;padding-top:6px;margin-top:6px;">
                <strong><?php esc_html_e('Listed discounts (description only, not money)', 'intersoccer-reports-rosters'); ?></strong>
                <div style="padding-left:14px;font-size:12px;">
                    <strong>Total Discounts:</strong> CHF <?php echo number_format($totals['discount_amount'], 2); ?>
            <?php if (!empty($discount_type_totals)) : ?>
                <div class="summary-item">
                    <strong>Sibling Discounts:</strong> CHF <?php echo number_format($discount_type_totals['sibling'], 2); ?>
                </div>
                <div class="summary-item">
                    <strong>Same Season Discounts:</strong> CHF <?php echo number_format($discount_type_totals['same_season'], 2); ?>
                </div>
                <div class="summary-item">
                    <strong>Coupon Discounts:</strong> CHF <?php echo number_format($discount_type_totals['coupon'], 2); ?>
                </div>
                <div class="summary-item">
                    <strong>Referral Code Discounts:</strong> CHF <?php echo number_format($discount_type_totals['referral_first_order'], 2); ?>
                </div>
                <div class="summary-item">
                    <strong>Points Redemption:</strong> CHF <?php echo number_format($discount_type_totals['referral_points'], 2); ?>
                </div>
                <div class="summary-item">
                    <strong>Other Discounts:</strong> CHF <?php echo number_format($discount_type_totals['other'], 2); ?>
                </div>
            <?php endif; ?>
                </div>
            </div>
            <div class="summary-item">
                <strong><?php esc_html_e('Real Discounts (Base − Final):', 'intersoccer-reports-rosters'); ?></strong> CHF <?php echo number_format(function_exists('intersoccer_reports_totals_real_discount') ? intersoccer_reports_totals_real_discount((array) $totals) : max(0.0, (float) $totals['base_price'] - (float) $totals['final_price']), 2); ?>
            </div>
            <div class="summary-item">
                <strong>Final Revenue:</strong> CHF <?php echo number_format($totals['final_price'], 2); ?>
            </div>
            <div class="summary-item">
                <strong>Reimbursements:</strong> CHF <?php echo number_format($totals['reimbursement'], 2); ?>
            </div>
            <div class="summary-item">
                <strong>Net Revenue:</strong> CHF <?php echo number_format($net_revenue, 2); ?>
            </div>
            <div class="summary-item">
                <strong>Average Order Value:</strong> CHF <?php echo number_format($avg_order_value, 2); ?>
            </div>
        </div>
        <p style="margin: 10px 0 0; font-size: 12px; color: #666;">
            <?php esc_html_e('Stripe fees are not deducted from Final Revenue or Net Revenue. Real Discounts are Gross minus Final.', 'intersoccer-reports-rosters'); ?>
        </p>
    </div>
    <?php
}

/**
 * Handle AJAX filter request for Revenue by Product Type tab.
 */
function intersoccer_filter_revenue_by_type_callback() {
    check_ajax_referer('intersoccer_reports_filter', 'nonce');

    $can_use_booking_reports = function_exists('intersoccer_user_can_use_booking_reports')
        ? intersoccer_user_can_use_booking_reports()
        : current_user_can('manage_options');
    if (!$can_use_booking_reports) {
        wp_send_json_error(['message' => __('You do not have sufficient permissions.', 'intersoccer-reports-rosters')]);
        return;
    }

    $start_date = isset($_POST['start_date']) ? sanitize_text_field($_POST['start_date']) : '';
    $end_date = isset($_POST['end_date']) ? sanitize_text_field($_POST['end_date']) : '';
    $year = isset($_POST['year']) ? sanitize_text_field($_POST['year']) : date('Y');

    $report_data = intersoccer_get_financial_booking_report($start_date, $end_date, $year, '');
    $revenue_by_type = isset($report_data['revenue_by_type']) ? $report_data['revenue_by_type'] : [];
    $totals = isset($report_data['totals']) ? $report_data['totals'] : [];

    ob_start();
    intersoccer_render_revenue_by_type_table($revenue_by_type, $totals);
    $html = ob_get_clean();

    $record_count = isset($totals['bookings']) ? (int) $totals['bookings'] : 0;

    wp_send_json_success([
        'html' => $html,
        'record_count' => $record_count,
    ]);
}
add_action('wp_ajax_intersoccer_filter_revenue_by_type', 'intersoccer_filter_revenue_by_type_callback');

/**
 * Render the Revenue by Product Type table for AJAX response.
 *
 * @param array $revenue_by_type Revenue breakdown by product type.
 * @param array $totals          Overall totals.
 */
function intersoccer_render_revenue_by_type_table($revenue_by_type, $totals) {
    if (empty($revenue_by_type)) {
        echo '<p>' . esc_html__('No data available for the selected filters.', 'intersoccer-reports-rosters') . '</p>';
        return;
    }

    $net_revenue = isset($totals['final_price'], $totals['reimbursement'])
        ? $totals['final_price'] - $totals['reimbursement']
        : 0;
    ?>
    <div class="revenue-by-type-table-wrapper" style="background: #fff; padding: 20px; border: 1px solid #ddd; border-radius: 5px;">
        <h3 style="margin-top: 0; color: #0073aa;"><?php _e('Revenue Breakdown', 'intersoccer-reports-rosters'); ?></h3>
        <p style="margin: 0 0 15px; font-size: 12px; color: #666;">
            <?php _e('Gross = line subtotal (pre-discount). Final = the line total after the discounts really taken off the price, so the real discount is Gross − Final. Discount labels and listed amounts are for description only, and a discount already in the line price is never taken off again. Net = Final − refunds. Stripe fees are not deducted.', 'intersoccer-reports-rosters'); ?>
            <?php _e('The "Listed discount not taken from price" column shows Yes in two cases: a listed discount that was never taken off the price, and a discount that is already in the line price and is not deducted again.', 'intersoccer-reports-rosters'); ?>
        </p>
        <table class="widefat fixed" style="margin-bottom: 0;">
            <thead>
                <tr style="background: #f8f9fa;">
                    <th style="width: 25%;"><?php _e('Product Type', 'intersoccer-reports-rosters'); ?></th>
                    <th style="text-align: right;"><?php _e('Gross (CHF)', 'intersoccer-reports-rosters'); ?></th>
                    <th style="text-align: right;"><?php _e('Final (CHF)', 'intersoccer-reports-rosters'); ?></th>
                    <th style="text-align: right;"><?php _e('Net (CHF)', 'intersoccer-reports-rosters'); ?></th>
                    <th style="text-align: right;"><?php _e('% of Net', 'intersoccer-reports-rosters'); ?></th>
                    <th style="text-align: right;"><?php _e('Bookings', 'intersoccer-reports-rosters'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($revenue_by_type as $type => $values) : ?>
                    <?php if ($values['count'] > 0 || $type !== 'Other/Unmapped') : ?>
                    <tr>
                        <td><strong><?php echo esc_html($type); ?></strong></td>
                        <td style="text-align: right;"><?php echo number_format($values['gross'], 2); ?></td>
                        <td style="text-align: right;"><?php echo number_format($values['final'], 2); ?></td>
                        <td style="text-align: right;"><?php echo number_format($values['net'], 2); ?></td>
                        <td style="text-align: right;"><?php echo number_format($values['net_percent'], 1); ?>%</td>
                        <td style="text-align: right;"><?php echo number_format($values['count']); ?></td>
                    </tr>
                    <?php endif; ?>
                <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr style="background: #f8f9fa; font-weight: bold;">
                    <td><?php _e('TOTAL', 'intersoccer-reports-rosters'); ?></td>
                    <td style="text-align: right;"><?php echo number_format($totals['base_price'] ?? 0, 2); ?></td>
                    <td style="text-align: right;"><?php echo number_format($totals['final_price'] ?? 0, 2); ?></td>
                    <td style="text-align: right;"><?php echo number_format($net_revenue, 2); ?></td>
                    <td style="text-align: right;">100.0%</td>
                    <td style="text-align: right;"><?php echo number_format($totals['bookings'] ?? 0); ?></td>
                </tr>
                <tr>
                    <td colspan="5">
                        <?php
                        echo esc_html(
                            function_exists('intersoccer_reports_zero_total_buyclub_bookings_footer_label')
                                ? intersoccer_reports_zero_total_buyclub_bookings_footer_label(
                                    (int) ($totals['zero_total_buyclub_bookings'] ?? 0)
                                )
                                : sprintf(
                                    'of which zero-total BuyClub bookings: %d',
                                    (int) ($totals['zero_total_buyclub_bookings'] ?? 0)
                                )
                        );
                        ?>
                    </td>
                    <td></td>
                </tr>
            </tfoot>
        </table>
    </div>
    <?php
}

/**
 * Handle AJAX export request for Revenue by Product Type.
 */
function intersoccer_export_revenue_by_type_callback() {
    check_ajax_referer('intersoccer_reports_filter', 'nonce');

    $can_use_booking_reports = function_exists('intersoccer_user_can_use_booking_reports')
        ? intersoccer_user_can_use_booking_reports()
        : current_user_can('manage_options');
    if (!$can_use_booking_reports) {
        wp_send_json_error(['message' => __('You do not have sufficient permissions.', 'intersoccer-reports-rosters')]);
        return;
    }

    $start_date = isset($_POST['start_date']) ? sanitize_text_field($_POST['start_date']) : '';
    $end_date = isset($_POST['end_date']) ? sanitize_text_field($_POST['end_date']) : '';
    $year = isset($_POST['year']) ? sanitize_text_field($_POST['year']) : date('Y');
    $sync_to_office365 = !empty($_POST['sync_to_office365']);

    $report_data = intersoccer_get_financial_booking_report($start_date, $end_date, $year, '');

    if (empty($report_data['revenue_by_type'])) {
        wp_send_json_error(['message' => __('No data to export.', 'intersoccer-reports-rosters')]);
        return;
    }

    $result = intersoccer_build_revenue_by_type_xlsx($report_data, $start_date, $end_date, $year);

    if (!$result) {
        wp_send_json_error(['message' => __('Failed to generate Excel file.', 'intersoccer-reports-rosters')]);
        return;
    }

    $response = [
        'filename' => $result['filename'],
        'content' => $result['content'],
    ];

    if ($sync_to_office365 && function_exists('intersoccer_office365_sync_xlsx')) {
        $sync_result = intersoccer_office365_sync_xlsx($result['filename'], base64_decode($result['content']));
        $response['synced'] = $sync_result === true;
        if ($sync_result !== true) {
            $response['sync_error'] = is_string($sync_result) ? $sync_result : __('Unknown sync error', 'intersoccer-reports-rosters');
        }
    }

    wp_send_json_success($response);
}
add_action('wp_ajax_intersoccer_export_revenue_by_type', 'intersoccer_export_revenue_by_type_callback');

/**
 * Build Revenue by Product Type Excel file.
 *
 * @param array  $report_data Full booking report data with revenue_by_type.
 * @param string $start_date  Start date.
 * @param string $end_date    End date.
 * @param string $year        Year.
 * @return array{filename: string, content: string}|null
 */
function intersoccer_build_revenue_by_type_xlsx($report_data, $start_date, $end_date, $year) {
    if (!class_exists('PhpOffice\\PhpSpreadsheet\\Spreadsheet')) {
        require_once dirname(__DIR__) . '/vendor/autoload.php';
    }

    $revenue_by_type = $report_data['revenue_by_type'] ?? [];
    $totals = $report_data['totals'] ?? [];

    if (empty($revenue_by_type)) {
        return null;
    }

    $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Revenue by Product Type');

    $current_row = 1;

    // Title
    $sheet->setCellValue('A' . $current_row, 'REVENUE BY PRODUCT TYPE');
    $sheet->getStyle('A' . $current_row)->getFont()->setBold(true)->setSize(14);
    $current_row += 2;

    // Report parameters
    $date_range = '';
    if ($start_date && $end_date) {
        $date_range = $start_date . ' to ' . $end_date;
    } elseif ($year) {
        $date_range = 'Year: ' . $year;
    }
    $sheet->setCellValue('A' . $current_row, 'Date Range: ' . $date_range);
    $current_row++;
    $sheet->setCellValue('A' . $current_row, 'Generated: ' . date('Y-m-d H:i:s'));
    $current_row++;
    $sheet->setCellValue('A' . $current_row, 'Currency: CHF | BuyClub: Excluded | Commissions: Not included');
    $current_row++;
    $sheet->setCellValue('A' . $current_row, 'Net = Final - Refunds (attributed line refunds)');
    $current_row += 2;

    // Headers
    $headers = ['Product Type', 'Gross (CHF)', 'Final (CHF)', 'Net (CHF)', '% of Net', 'Bookings'];
    $col = 'A';
    foreach ($headers as $header) {
        $sheet->setCellValue($col . $current_row, $header);
        $col++;
    }
    $header_range = 'A' . $current_row . ':F' . $current_row;
    $sheet->getStyle($header_range)->getFont()->setBold(true);
    $sheet->getStyle($header_range)->getFill()
          ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
          ->getStartColor()->setARGB('FFF8F9FA');
    $current_row++;

    // Data rows
    foreach ($revenue_by_type as $type => $values) {
        if ($type === 'Other/Unmapped' && $values['count'] === 0) {
            continue;
        }

        $sheet->setCellValue('A' . $current_row, $type);
        $sheet->setCellValue('B' . $current_row, $values['gross']);
        $sheet->setCellValue('C' . $current_row, $values['final']);
        $sheet->setCellValue('D' . $current_row, $values['net']);
        $sheet->setCellValue('E' . $current_row, $values['net_percent'] / 100);
        $sheet->setCellValue('F' . $current_row, $values['count']);

        $sheet->getStyle('B' . $current_row . ':D' . $current_row)->getNumberFormat()->setFormatCode('#,##0.00 "CHF"');
        $sheet->getStyle('E' . $current_row)->getNumberFormat()->setFormatCode('0.0%');

        $current_row++;
    }

    // Total row
    $net_revenue = ($totals['final_price'] ?? 0) - ($totals['reimbursement'] ?? 0);
    $sheet->setCellValue('A' . $current_row, 'TOTAL');
    $sheet->setCellValue('B' . $current_row, (float)($totals['base_price'] ?? 0));
    $sheet->setCellValue('C' . $current_row, (float)($totals['final_price'] ?? 0));
    $sheet->setCellValue('D' . $current_row, $net_revenue);
    $sheet->setCellValue('E' . $current_row, 1);
    $sheet->setCellValue('F' . $current_row, (int)($totals['bookings'] ?? 0));

    $total_range = 'A' . $current_row . ':F' . $current_row;
    $sheet->getStyle($total_range)->getFont()->setBold(true);
    $sheet->getStyle($total_range)->getFill()
          ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
          ->getStartColor()->setARGB('FFF8F9FA');
    $sheet->getStyle('B' . $current_row . ':D' . $current_row)->getNumberFormat()->setFormatCode('#,##0.00 "CHF"');
    $sheet->getStyle('E' . $current_row)->getNumberFormat()->setFormatCode('0.0%');

    $current_row++;
    $zero_buyclub_label = function_exists('intersoccer_reports_zero_total_buyclub_bookings_footer_label')
        ? intersoccer_reports_zero_total_buyclub_bookings_footer_label((int) ($totals['zero_total_buyclub_bookings'] ?? 0))
        : sprintf('of which zero-total BuyClub bookings: %d', (int) ($totals['zero_total_buyclub_bookings'] ?? 0));
    $sheet->setCellValue('A' . $current_row, $zero_buyclub_label);

    // Auto-size columns
    foreach (range('A', 'F') as $col) {
        $sheet->getColumnDimension($col)->setAutoSize(true);
    }

    // Generate file
    $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
    ob_start();
    $writer->save('php://output');
    $content = ob_get_clean();

    $filename = 'Revenue_By_Type_';
    if ($start_date && $end_date) {
        $filename .= str_replace('-', '', $start_date) . '_' . str_replace('-', '', $end_date);
    } else {
        $filename .= $year;
    }
    $filename .= '_' . date('Ymd_His') . '.xlsx';

    return [
        'filename' => $filename,
        'content' => base64_encode($content),
    ];
}
