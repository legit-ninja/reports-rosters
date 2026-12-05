<?php
/**
 * Rosters pages for InterSoccer Reports and Rosters plugin.
 *
 * @package InterSoccer_Reports_Rosters
 * @version 1.0.7
 * @author Jeremy Lee
 */

$persist_roster_filters = dirname(__FILE__) . '/roster-list-filter-persistence.php';
if (is_readable($persist_roster_filters)) {
    require_once $persist_roster_filters;
}

require_once dirname(__FILE__) . '/reports-ui.php';

if (!function_exists('intersoccer_user_can_view_roster_admin')) {
    /**
     * Rosters, other events, birthdays, and roster details.
     * Administrators, coaches, and shop managers. Not every user with `read`.
     */
    function intersoccer_user_can_view_roster_admin() {
        return current_user_can('manage_options')
            || current_user_can('coach')
            || current_user_can('manage_woocommerce')
            || current_user_can('manage_intersoccer_rosters');
    }
}


/**
 * Helper: Get placeholder filter for WHERE clause
 */
function intersoccer_roster_placeholder_where() {
    global $wpdb;
    static $filter = null;
    
    if ($filter === null) {
        $rosters_table = $wpdb->prefix . 'intersoccer_rosters';
        $columns = $wpdb->get_col("DESCRIBE $rosters_table", 0);
        $has_column = in_array('is_placeholder', $columns);
        $filter = $has_column ? " AND (is_placeholder = 0 OR is_placeholder IS NULL)" : "";
    }
    
    return $filter;
}

/**
 * Helper: Get closed roster filter for WHERE clause
 * @param string|bool $status 'closed' to show only closed, 'all' to show all, false/default to exclude closed
 * @return string SQL WHERE clause fragment
 */
function intersoccer_roster_closed_where($status = false) {
    global $wpdb;
    static $has_column = null;
    
    if ($has_column === null) {
        $rosters_table = $wpdb->prefix . 'intersoccer_rosters';
        try {
            $columns = $wpdb->get_col("DESCRIBE $rosters_table", 0);
            $has_column = is_array($columns) && in_array('event_completed', $columns);
        } catch (Exception $e) {
            // If DESCRIBE fails, assume column doesn't exist
            error_log('InterSoccer: Error checking for event_completed column: ' . $e->getMessage());
            $has_column = false;
        }
    }
    
    if (!$has_column) {
        return "";
    }
    
    // If showing all or closed only, don't filter by closed status
    if ($status === 'all' || $status === 'closed') {
        // For 'closed', we'll filter in the query itself
        return "";
    }
    
    // Otherwise, exclude closed rosters by default
    return " AND (event_completed = 0 OR event_completed IS NULL)";
}

/**
 * Add improved inline CSS for better layout
 */
add_action('admin_head', function () {
    echo '<style>
        /* Conditional formatting for participant counts - uses design token urgency palette */
        .count-number.count-critical {
            background: linear-gradient(135deg, var(--intersoccer-urgency-critical, #dc2626), var(--intersoccer-urgency-critical, #dc2626));
            animation: pulse-red 2s infinite;
        }

        .count-number.count-low {
            background: linear-gradient(135deg, var(--intersoccer-urgency-low, #d97706), var(--intersoccer-urgency-low, #d97706));
        }

        .count-number.count-good {
            background: linear-gradient(135deg, var(--intersoccer-urgency-good, #059669), var(--intersoccer-urgency-good, #059669));
        }

        .count-number.count-optimal {
            background: linear-gradient(135deg, var(--intersoccer-urgency-optimal, #1d4ed8), var(--intersoccer-urgency-optimal, #1d4ed8));
        }

        @keyframes pulse-red {
            0%, 100% { transform: scale(1); }
            50% { transform: scale(1.05); }
        }

        /* Add tooltip for critical counts */
        .count-critical::after {
            content: "Event may be canceled";
            position: absolute;
            bottom: -25px;
            left: 50%;
            transform: translateX(-50%);
            background: rgba(0, 0, 0, 0.8);
            color: var(--intersoccer-bg-surface, #fff);
            padding: var(--intersoccer-space-xs, 4px) var(--intersoccer-space-sm, 8px);
            border-radius: var(--intersoccer-radius-md, 4px);
            font-size: var(--intersoccer-font-size-xs, 11px);
            white-space: nowrap;
            opacity: 0;
            transition: opacity var(--intersoccer-transition-slow, 0.3s ease);
            pointer-events: none;
        }

        .count-critical:hover::after {
            opacity: 1;
        }

        .player-count {
            position: relative;
        }
        .intersoccer-rosters-page {
            all: initial;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Oxygen, Ubuntu, Cantarell, sans-serif;
            line-height: 1.5;
            color: var(--intersoccer-text-primary, #1d2327);
            background: linear-gradient(135deg, var(--intersoccer-bg-subtle, #f6f7f7) 0%, var(--intersoccer-bg-muted, #f0f0f1) 100%);
            min-height: 100vh;
            margin: 0 -20px 0 -22px;
            position: relative;
            box-sizing: border-box;
        }
        
        .intersoccer-rosters-page * {
            box-sizing: border-box;
        }
        
        /* Hide WordPress admin notices within our custom pages */
        .intersoccer-rosters-page .notice,
        .intersoccer-rosters-page .updated,
        .intersoccer-rosters-page .error,
        .intersoccer-rosters-page .update-nag {
            display: none !important;
        }
        
        /* Ensure our content container has proper spacing */
        .intersoccer-rosters-page .wrap {
            margin: 0;
            padding: var(--intersoccer-space-2xl, 24px);
            max-width: none;
        }
        
        .roster-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: var(--intersoccer-space-2xl, 24px);
            padding-bottom: var(--intersoccer-space-lg, 16px);
            border-bottom: 3px solid var(--intersoccer-text-link, #2271b1);
            flex-wrap: wrap;
            gap: var(--intersoccer-space-lg, 16px);
        }
        
        .roster-header h1 {
            margin: 0;
            color: var(--intersoccer-text-primary, #1d2327);
            font-size: var(--intersoccer-font-size-2xl, 18px);
        }
        
        .header-actions {
            display: flex;
            gap: var(--intersoccer-space-sm, 8px);
            align-items: center;
            flex-wrap: wrap;
        }
        
        /* Improved filter styling - aligned with Final Numbers */
        .roster-filters {
            background: var(--intersoccer-bg-row-alt, #f8f9fa);
            padding: var(--intersoccer-space-xl, 20px);
            margin: var(--intersoccer-space-xl, 20px) 0;
            border-radius: var(--intersoccer-radius-lg, 6px);
            border: 1px solid var(--intersoccer-border-light, #e1e1e1);
        }
        
        .filter-form {
            display: flex;
            flex-wrap: wrap;
            gap: var(--intersoccer-space-xl, 20px);
            align-items: flex-end;
        }

        /* The note sits on its own line so it does not raise this dropdown. */
        .filter-form > p.description {
            order: 1;
            flex-basis: 100%;
        }
        
        .filter-group {
            display: flex;
            flex-direction: column;
            min-width: 180px;
            flex: 1;
            max-width: 250px;
        }
        
        .filter-group label {
            font-weight: 600;
            margin-bottom: var(--intersoccer-space-xs, 4px);
            color: var(--intersoccer-text-primary, #1d2327);
            font-size: var(--intersoccer-font-size-md, 13px);
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        
        .filter-group select {
            width: 100%;
            padding: var(--intersoccer-space-sm, 8px) var(--intersoccer-space-md, 12px);
            border: 2px solid var(--intersoccer-border-subtle, #ddd);
            border-radius: var(--intersoccer-radius-lg, 6px);
            background: var(--intersoccer-bg-surface, #fff);
            font-size: var(--intersoccer-font-size-lg, 14px);
            box-sizing: border-box;
            transition: all var(--intersoccer-transition-normal, 0.2s ease);
        }
        
        .filter-group select:focus {
            border-color: var(--intersoccer-text-link, #2271b1);
            outline: var(--intersoccer-focus-ring, 2px solid #2271b1);
            outline-offset: var(--intersoccer-focus-ring-offset, 1px);
            box-shadow: var(--intersoccer-focus-shadow, 0 0 0 2px rgba(0, 115, 170, 0.1));
        }
        
        .filter-group select:hover {
            border-color: var(--intersoccer-text-link, #2271b1);
        }
        
        /* Sports roster layout improvements */
        .sports-rosters {
            margin-top: var(--intersoccer-space-2xl, 24px);
        }
        
        .roster-week, .roster-season {
            margin-bottom: var(--intersoccer-space-2xl, 24px);
            background: var(--intersoccer-bg-surface, #fff);
            border-radius: var(--intersoccer-radius-lg, 6px);
            box-shadow: var(--intersoccer-shadow-elevated, 0 4px 12px rgba(0, 0, 0, 0.1));
            overflow: hidden;
            border: 1px solid var(--intersoccer-border-light, #e1e1e1);
        }
        
        .week-header, .season-header {
            background: linear-gradient(135deg, var(--intersoccer-text-link, #2271b1) 0%, var(--intersoccer-text-link-hover, #135e96) 100%);
            color: var(--intersoccer-bg-surface, #fff);
            padding: var(--intersoccer-space-2xl, 24px);
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: var(--intersoccer-space-lg, 16px);
        }
        
        .week-title, .season-title {
            margin: 0;
            font-size: var(--intersoccer-font-size-2xl, 18px);
            font-weight: 600;
        }

        .season-title {
            color: var(--intersoccer-bg-surface, #fff);
        }
        
        .week-date {
            font-size: var(--intersoccer-font-size-lg, 14px);
            opacity: 0.9;
            font-weight: 300;
            margin-left: var(--intersoccer-space-sm, 8px);
        }
        
        .week-stats, .season-stats {
            display: flex;
            gap: var(--intersoccer-space-2xl, 24px);
            flex-wrap: wrap;
        }
        
        .stat-item {
            background: rgba(255,255,255,0.15);
            padding: var(--intersoccer-space-sm, 8px) var(--intersoccer-space-md, 12px);
            border-radius: var(--intersoccer-radius-pill, 13px);
            font-size: var(--intersoccer-font-size-md, 13px);
            font-weight: 500;
            white-space: nowrap;
        }
        
        /* Grid layouts */
        .camps-grid, .courses-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
            gap: var(--intersoccer-space-xl, 20px);
            padding: var(--intersoccer-space-2xl, 24px);
            background: var(--intersoccer-bg-subtle, #f6f7f7);
        }
        
        .camp-card, .course-card {
            background: var(--intersoccer-bg-surface, #fff);
            border: 1px solid var(--intersoccer-border-light, #e1e1e1);
            border-radius: var(--intersoccer-radius-lg, 6px);
            overflow: hidden;
            transition: all var(--intersoccer-transition-slow, 0.3s ease);
            position: relative;
        }
        
        .camp-card:hover, .course-card:hover {
            transform: translateY(-3px);
            box-shadow: var(--intersoccer-shadow-elevated, 0 4px 12px rgba(0, 0, 0, 0.1));
            border-color: var(--intersoccer-text-link, #2271b1);
        }
        
        .camp-header, .course-header {
            padding: var(--intersoccer-space-lg, 16px) var(--intersoccer-space-xl, 20px);
            background: var(--intersoccer-bg-row-alt, #f8f9fa);
            border-bottom: 1px solid var(--intersoccer-border-light, #e1e1e1);
        }
        
        .camp-venue, .course-venue {
            margin: 0;
            font-size: var(--intersoccer-font-size-xl, 16px);
            font-weight: 600;
            color: var(--intersoccer-text-primary, #1d2327);
        }
        
        .camp-type {
            position: absolute;
            top: var(--intersoccer-space-lg, 16px);
            right: var(--intersoccer-space-lg, 16px);
            background: var(--intersoccer-text-link, #2271b1);
            color: var(--intersoccer-bg-surface, #fff);
            padding: var(--intersoccer-space-xs, 4px) var(--intersoccer-space-sm, 8px);
            border-radius: var(--intersoccer-radius-pill, 13px);
            font-size: var(--intersoccer-font-size-xs, 11px);
            font-weight: 500;
        }

        .roster-badge {
            position: absolute;
            top: var(--intersoccer-space-lg, 16px);
            right: var(--intersoccer-space-lg, 16px);
            color: var(--intersoccer-bg-surface, #fff);
            padding: var(--intersoccer-space-xs, 4px) var(--intersoccer-space-sm, 8px);
            border-radius: var(--intersoccer-radius-pill, 13px);
            font-size: var(--intersoccer-font-size-xs, 11px);
            font-weight: 600;
            line-height: 1.3;
            z-index: 1;
        }

        .roster-badge--girls-only {
            background: var(--intersoccer-accent-girls, #7c3aed);
        }

        .camp-card--girls-only,
        .course-card--girls-only {
            border-left: 4px solid var(--intersoccer-accent-girls, #7c3aed);
        }
        
        .camp-details, .course-details {
            padding: var(--intersoccer-space-xl, 20px);
        }
        
        .detail-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: var(--intersoccer-space-md, 12px);
            padding-bottom: var(--intersoccer-space-sm, 8px);
            border-bottom: 1px solid var(--intersoccer-bg-muted, #f0f0f1);
        }
        
        .detail-row:last-child {
            border-bottom: none;
            margin-bottom: 0;
        }
        
        .detail-label {
            font-weight: 600;
            color: var(--intersoccer-text-secondary, #646970);
            font-size: var(--intersoccer-font-size-md, 13px);
        }
        
        .detail-value {
            color: var(--intersoccer-text-primary, #1d2327);
            font-weight: 500;
            text-align: right;
            max-width: 60%;
            word-wrap: break-word;
        }
        
        .camp-footer, .course-footer {
            padding: var(--intersoccer-space-lg, 16px) var(--intersoccer-space-xl, 20px);
            background: var(--intersoccer-bg-row-alt, #f8f9fa);
            display: flex;
            justify-content: space-between;
            align-items: center;
            border-top: 1px solid var(--intersoccer-border-light, #e1e1e1);
        }
        
        .player-count {
            display: flex;
            align-items: center;
            gap: var(--intersoccer-space-sm, 8px);
        }
        
        .count-number {
            background: var(--intersoccer-text-link, #2271b1);
            color: var(--intersoccer-bg-surface, #fff);
            padding: var(--intersoccer-space-sm, 8px) var(--intersoccer-space-md, 12px);
            border-radius: var(--intersoccer-radius-pill, 13px);
            font-weight: 600;
            font-size: var(--intersoccer-font-size-lg, 14px);
            min-width: 35px;
            text-align: center;
        }
        
        .count-label {
            color: var(--intersoccer-text-secondary, #646970);
            font-size: var(--intersoccer-font-size-md, 13px);
            font-weight: 500;
        }
        
        .button-roster-view {
            background: var(--intersoccer-text-link, #2271b1);
            color: var(--intersoccer-bg-surface, #fff);
            padding: var(--intersoccer-space-sm, 8px) var(--intersoccer-space-lg, 16px);
            border-radius: var(--intersoccer-radius-lg, 6px);
            text-decoration: none;
            font-weight: 500;
            font-size: var(--intersoccer-font-size-md, 13px);
            transition: all var(--intersoccer-transition-normal, 0.2s ease);
            border: none;
        }
        
        .button-roster-view:hover {
            background: var(--intersoccer-text-link-hover, #135e96);
            color: var(--intersoccer-bg-surface, #fff);
            text-decoration: none;
            transform: translateY(-1px);
            margin-right: var(--intersoccer-space-sm, 8px);
        }
        
        .button-roster-view:focus {
            outline: var(--intersoccer-focus-ring, 2px solid #2271b1);
            outline-offset: var(--intersoccer-focus-ring-offset, 1px);
        }
        
        .close-roster-btn, .reopen-roster-btn {
            background: var(--intersoccer-danger, #d63638);
            color: var(--intersoccer-bg-surface, #fff);
            padding: var(--intersoccer-space-sm, 8px);
            border-radius: var(--intersoccer-radius-lg, 6px);
            border: none;
            cursor: pointer;
            font-size: var(--intersoccer-font-size-xl, 16px);
            line-height: 1;
            transition: all var(--intersoccer-transition-normal, 0.2s ease);
            width: 32px;
            height: 32px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            text-indent: -9999px;
            position: relative;
        }
        
        .close-roster-btn::before {
            content: "\\00D7";
            position: absolute;
            text-indent: 0;
            font-size: 24px;
            font-weight: bold;
            line-height: 1;
        }
        
        .close-roster-btn:hover {
            background: var(--intersoccer-danger-hover, #b32d2e);
            transform: translateY(-1px);
        }
        
        .close-roster-btn:focus, .reopen-roster-btn:focus {
            outline: var(--intersoccer-focus-ring, 2px solid #2271b1);
            outline-offset: var(--intersoccer-focus-ring-offset, 1px);
        }
        
        .reopen-roster-btn {
            background: var(--intersoccer-success, #00a32a);
        }
        
        .reopen-roster-btn::before {
            content: "\\21BB";
            position: absolute;
            text-indent: 0;
            font-size: 18px;
        }
        
        .reopen-roster-btn:hover {
            background: var(--intersoccer-success-hover, #008a20);
            transform: translateY(-1px);
        }
        
        .camp-actions, .course-actions {
            display: flex;
            align-items: center;
            gap: var(--intersoccer-space-sm, 8px);
        }
        
        /* Bulk actions */
        .bulk-actions-bar {
            background: var(--intersoccer-bg-row-alt, #f8f9fa);
            padding: var(--intersoccer-space-lg, 16px) var(--intersoccer-space-xl, 20px);
            border-radius: var(--intersoccer-radius-lg, 6px);
            margin-bottom: var(--intersoccer-space-xl, 20px);
            display: none;
            align-items: center;
            gap: var(--intersoccer-space-lg, 16px);
            border: 1px solid var(--intersoccer-border-subtle, #ddd);
        }
        
        .bulk-actions-bar.active {
            display: flex;
        }
        
        .bulk-actions-bar .selected-count {
            font-weight: 600;
            color: var(--intersoccer-text-link, #2271b1);
        }
        
        .roster-checkbox {
            margin-right: var(--intersoccer-space-sm, 8px);
            width: 18px;
            height: 18px;
            cursor: pointer;
        }
        
        .roster-checkbox:focus {
            outline: var(--intersoccer-focus-ring, 2px solid #2271b1);
            outline-offset: var(--intersoccer-focus-ring-offset, 1px);
        }
        
        .camp-card, .course-card {
            position: relative;
        }
        
        .camp-card .roster-checkbox,
        .course-card .roster-checkbox {
            position: absolute;
            top: var(--intersoccer-space-sm, 8px);
            right: var(--intersoccer-space-sm, 8px);
            z-index: 10;
        }
        
        /* All Rosters table styling */
        .intersoccer-all-rosters-table-wrap {
            padding: var(--intersoccer-space-2xl, 24px);
        }
        .intersoccer-all-rosters-table {
            border-radius: var(--intersoccer-radius-lg, 6px);
            overflow: hidden;
        }
        .intersoccer-all-rosters-table thead {
            background: var(--intersoccer-bg-row-alt, #f8f9fa);
        }
        .intersoccer-all-rosters-table th {
            padding: var(--intersoccer-space-lg, 16px);
        }
        
        /* Day groups for courses */
        .day-group {
            margin-bottom: var(--intersoccer-space-2xl, 24px);
        }
        
        .day-group h3 {
            background: var(--intersoccer-bg-muted, #f0f0f1);
            margin: 0;
            padding: var(--intersoccer-space-lg, 16px) var(--intersoccer-space-2xl, 24px);
            font-size: var(--intersoccer-font-size-2xl, 18px);
            color: var(--intersoccer-text-primary, #1d2327);
            border-left: 4px solid var(--intersoccer-text-link, #2271b1);
        }
        
        /* Export buttons styling */
        .export-buttons {
            display: flex;
            gap: var(--intersoccer-space-md, 12px);
            margin-bottom: var(--intersoccer-space-2xl, 24px);
            flex-wrap: wrap;
        }
        
        .export-buttons form {
            display: inline-block;
        }
        
        .export-buttons .button-primary {
            background: var(--intersoccer-text-link, #2271b1);
            border-color: var(--intersoccer-text-link, #2271b1);
            padding: var(--intersoccer-space-sm, 8px) var(--intersoccer-space-lg, 16px);
            font-weight: 500;
        }
        
        .export-buttons .button-primary:hover {
            background: var(--intersoccer-text-link-hover, #135e96);
            border-color: var(--intersoccer-text-link-hover, #135e96);
        }
        
        .export-buttons .button-primary:focus {
            outline: var(--intersoccer-focus-ring, 2px solid #2271b1);
            outline-offset: var(--intersoccer-focus-ring-offset, 1px);
        }
        
        /* Responsive design */
        @media (max-width: 1200px) {
            .camps-grid, .courses-grid {
                grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
                gap: var(--intersoccer-space-lg, 16px);
                padding: var(--intersoccer-space-xl, 20px);
            }
        }
        
        @media (max-width: 768px) {
            .roster-header {
                flex-direction: column;
                align-items: flex-start;
            }
            
            .filter-form {
                flex-direction: column;
                gap: var(--intersoccer-space-lg, 16px);
            }
            
            .filter-group {
                max-width: 100%;
                min-width: 100%;
            }
            
            .camps-grid, .courses-grid {
                grid-template-columns: 1fr;
                padding: var(--intersoccer-space-lg, 16px);
            }
            
            .week-header, .season-header {
                flex-direction: column;
                align-items: flex-start;
                gap: var(--intersoccer-space-sm, 8px);
            }
            
            .week-stats, .season-stats {
                gap: var(--intersoccer-space-lg, 16px);
            }
            
            .export-buttons {
                flex-direction: column;
                width: 100%;
            }
            
            .export-buttons form {
                width: 100%;
            }
            
            .export-buttons .button-primary {
                width: 100%;
                text-align: center;
            }
        }
    </style>';
});

/**
 * Inline admin JS for camps/courses roster cards (close, reopen, bulk, season close).
 */
function intersoccer_roster_listing_page_scripts() {
    ?>
    <script type="text/javascript">
    jQuery(document).ready(function($) {
        var intersoccerAjaxUrl = (typeof ajaxurl !== 'undefined' && ajaxurl) ? ajaxurl : '<?php echo esc_js(admin_url('admin-ajax.php')); ?>';
        function intersoccerSignaturesFromData($el) {
            var raw = $el.attr('data-event-signatures');
            var out = [];
            if (raw) {
                raw.split(',').forEach(function(s) {
                    s = $.trim(s);
                    if (s) { out.push(s); }
                });
            }
            if (!out.length) {
                var one = $el.attr('data-event-signature') || $el.data('event-signature') || $el.data('eventSignature');
                if (one) { out.push(one); }
            }
            return out;
        }
        // Close roster handler
        $(document).on('click', '.close-roster-btn', function(e) {
            e.preventDefault();
            var $btn = $(this);
            var sigs = intersoccerSignaturesFromData($btn);
            if (!sigs.length) {
                alert('<?php echo esc_js(__('Error: Missing event signature', 'intersoccer-reports-rosters')); ?>');
                return;
            }
            if (!confirm('<?php echo esc_js(__('Are you sure you want to close out this roster? This will mark the event as completed.', 'intersoccer-reports-rosters')); ?>')) {
                return;
            }
            $btn.prop('disabled', true);
            function onCloseSuccess() {
                $btn.removeClass('close-roster-btn').addClass('reopen-roster-btn')
                    .attr('title', '<?php echo esc_js(__('Reopen Roster', 'intersoccer-reports-rosters')); ?>')
                    .prop('disabled', false);
                location.reload();
            }
            if (sigs.length === 1) {
                $.ajax({
                    url: intersoccerAjaxUrl,
                    type: 'POST',
                    data: {
                        action: 'intersoccer_close_out_roster',
                        nonce: '<?php echo wp_create_nonce('intersoccer_reports_rosters_nonce'); ?>',
                        event_signature: sigs[0],
                        source_page: 'girls-only-list'
                    },
                    success: function(response) {
                        if (response.success) { onCloseSuccess(); }
                        else {
                            alert(response.data.message || '<?php echo esc_js(__('Failed to close roster.', 'intersoccer-reports-rosters')); ?>');
                            $btn.prop('disabled', false);
                        }
                    },
                    error: function() {
                        alert('<?php echo esc_js(__('An error occurred. Please try again.', 'intersoccer-reports-rosters')); ?>');
                        $btn.prop('disabled', false);
                    }
                });
            } else {
                $.ajax({
                    url: intersoccerAjaxUrl,
                    type: 'POST',
                    data: {
                        action: 'intersoccer_bulk_close_rosters',
                        nonce: '<?php echo wp_create_nonce('intersoccer_reports_rosters_nonce'); ?>',
                        event_signatures: sigs,
                        source_page: 'girls-only-list'
                    },
                    success: function(response) {
                        if (response.success) { onCloseSuccess(); }
                        else {
                            alert(response.data.message || '<?php echo esc_js(__('Failed to close roster.', 'intersoccer-reports-rosters')); ?>');
                            $btn.prop('disabled', false);
                        }
                    },
                    error: function() {
                        alert('<?php echo esc_js(__('An error occurred. Please try again.', 'intersoccer-reports-rosters')); ?>');
                        $btn.prop('disabled', false);
                    }
                });
            }
        });
        // Reopen roster handler
        $(document).on('click', '.reopen-roster-btn', function(e) {
            e.preventDefault();
            var $btn = $(this);
            var sigs = intersoccerSignaturesFromData($btn);
            if (!sigs.length) {
                alert('<?php echo esc_js(__('Error: Missing event signature', 'intersoccer-reports-rosters')); ?>');
                return;
            }
            if (!confirm('<?php echo esc_js(__('Are you sure you want to reopen this roster?', 'intersoccer-reports-rosters')); ?>')) {
                return;
            }
            $btn.prop('disabled', true).text('<?php echo esc_js(__('Reopening...', 'intersoccer-reports-rosters')); ?>');
            function onReopenSuccess() {
                $btn.removeClass('reopen-roster-btn').addClass('close-roster-btn')
                    .text('<?php echo esc_js(__('Close Out', 'intersoccer-reports-rosters')); ?>')
                    .prop('disabled', false);
                location.reload();
            }
            if (sigs.length === 1) {
                $.ajax({
                    url: intersoccerAjaxUrl,
                    type: 'POST',
                    data: {
                        action: 'intersoccer_reopen_roster',
                        nonce: '<?php echo wp_create_nonce('intersoccer_reports_rosters_nonce'); ?>',
                        event_signature: sigs[0],
                        source_page: 'girls-only-list'
                    },
                    success: function(response) {
                        if (response.success) { onReopenSuccess(); }
                        else {
                            alert(response.data.message || '<?php echo esc_js(__('Failed to reopen roster.', 'intersoccer-reports-rosters')); ?>');
                            $btn.prop('disabled', false).text('<?php echo esc_js(__('Reopen', 'intersoccer-reports-rosters')); ?>');
                        }
                    },
                    error: function() {
                        alert('<?php echo esc_js(__('An error occurred. Please try again.', 'intersoccer-reports-rosters')); ?>');
                        $btn.prop('disabled', false).text('<?php echo esc_js(__('Reopen', 'intersoccer-reports-rosters')); ?>');
                    }
                });
            } else {
                $.ajax({
                    url: intersoccerAjaxUrl,
                    type: 'POST',
                    data: {
                        action: 'intersoccer_bulk_reopen_rosters',
                        nonce: '<?php echo wp_create_nonce('intersoccer_reports_rosters_nonce'); ?>',
                        event_signatures: sigs,
                        source_page: 'girls-only-list'
                    },
                    success: function(response) {
                        if (response.success) { onReopenSuccess(); }
                        else {
                            alert(response.data.message || '<?php echo esc_js(__('Failed to reopen roster.', 'intersoccer-reports-rosters')); ?>');
                            $btn.prop('disabled', false).text('<?php echo esc_js(__('Reopen', 'intersoccer-reports-rosters')); ?>');
                        }
                    },
                    error: function() {
                        alert('<?php echo esc_js(__('An error occurred. Please try again.', 'intersoccer-reports-rosters')); ?>');
                        $btn.prop('disabled', false).text('<?php echo esc_js(__('Reopen', 'intersoccer-reports-rosters')); ?>');
                    }
                });
            }
        });

        // Girls-only fallback handlers: mirror roster-details single-signature behavior.
        // These run on dedicated classes to avoid ambiguity with multi-signature listing logic.
        $(document).on('click', '.girls-only-close-btn', function(e) {
            e.preventDefault();
            var $btn = $(this);
            var eventSignature = $btn.attr('data-event-signature') || $btn.data('event-signature');
            if (!eventSignature) {
                alert('<?php echo esc_js(__('Error: Missing event signature', 'intersoccer-reports-rosters')); ?>');
                return;
            }
            if (!confirm('<?php echo esc_js(__('Are you sure you want to close out this roster? This will mark the event as completed.', 'intersoccer-reports-rosters')); ?>')) {
                return;
            }
            $btn.prop('disabled', true).text('<?php echo esc_js(__('Closing...', 'intersoccer-reports-rosters')); ?>');
            $.ajax({
                url: intersoccerAjaxUrl,
                type: 'POST',
                data: {
                    action: 'intersoccer_close_out_roster',
                    nonce: '<?php echo wp_create_nonce('intersoccer_reports_rosters_nonce'); ?>',
                    event_signature: eventSignature,
                    source_page: 'girls-only-list-fallback'
                },
                success: function(response) {
                    if (response && response.success) {
                        location.reload();
                    } else {
                        alert((response && response.data && response.data.message) ? response.data.message : '<?php echo esc_js(__('Failed to close roster.', 'intersoccer-reports-rosters')); ?>');
                        $btn.prop('disabled', false).text('<?php echo esc_js(__('Close Out', 'intersoccer-reports-rosters')); ?>');
                    }
                },
                error: function() {
                    alert('<?php echo esc_js(__('An error occurred. Please try again.', 'intersoccer-reports-rosters')); ?>');
                    $btn.prop('disabled', false).text('<?php echo esc_js(__('Close Out', 'intersoccer-reports-rosters')); ?>');
                }
            });
        });

        $(document).on('click', '.girls-only-reopen-btn', function(e) {
            e.preventDefault();
            var $btn = $(this);
            var eventSignature = $btn.attr('data-event-signature') || $btn.data('event-signature');
            if (!eventSignature) {
                alert('<?php echo esc_js(__('Error: Missing event signature', 'intersoccer-reports-rosters')); ?>');
                return;
            }
            if (!confirm('<?php echo esc_js(__('Are you sure you want to reopen this roster?', 'intersoccer-reports-rosters')); ?>')) {
                return;
            }
            $btn.prop('disabled', true).text('<?php echo esc_js(__('Reopening...', 'intersoccer-reports-rosters')); ?>');
            $.ajax({
                url: intersoccerAjaxUrl,
                type: 'POST',
                data: {
                    action: 'intersoccer_reopen_roster',
                    nonce: '<?php echo wp_create_nonce('intersoccer_reports_rosters_nonce'); ?>',
                    event_signature: eventSignature,
                    source_page: 'girls-only-list-fallback'
                },
                success: function(response) {
                    if (response && response.success) {
                        location.reload();
                    } else {
                        alert((response && response.data && response.data.message) ? response.data.message : '<?php echo esc_js(__('Failed to reopen roster.', 'intersoccer-reports-rosters')); ?>');
                        $btn.prop('disabled', false).text('<?php echo esc_js(__('Reopen', 'intersoccer-reports-rosters')); ?>');
                    }
                },
                error: function() {
                    alert('<?php echo esc_js(__('An error occurred. Please try again.', 'intersoccer-reports-rosters')); ?>');
                    $btn.prop('disabled', false).text('<?php echo esc_js(__('Reopen', 'intersoccer-reports-rosters')); ?>');
                }
            });
        });
        // Bulk actions
        var $bulkBar = $('#bulk-actions-bar');
        var $checkboxes = $('.roster-checkbox');
        var $selectedCount = $('#selected-count');
        var $bulkCloseBtn = $('#bulk-close-btn');
        var $bulkReopenBtn = $('#bulk-reopen-btn');
        var $clearSelectionBtn = $('#clear-selection-btn');
        function updateBulkBar() {
            var selected = $checkboxes.filter(':checked');
            var count = selected.length;
            if (count > 0) {
                $bulkBar.addClass('active');
                $selectedCount.text(count + ' <?php echo esc_js(__('selected', 'intersoccer-reports-rosters')); ?>');
                var hasClosed = selected.filter(function() {
                    return $(this).data('is-closed') == '1';
                }).length > 0;
                var hasOpen = selected.filter(function() {
                    return $(this).data('is-closed') == '0';
                }).length > 0;
                $bulkCloseBtn.prop('disabled', !hasOpen);
                $bulkReopenBtn.prop('disabled', !hasClosed);
            } else {
                $bulkBar.removeClass('active');
            }
        }
        $checkboxes.on('change', updateBulkBar);
        $clearSelectionBtn.on('click', function() {
            $checkboxes.prop('checked', false);
            updateBulkBar();
        });
        $bulkCloseBtn.on('click', function() {
            var selected = $checkboxes.filter(':checked').filter(function() {
                return $(this).data('is-closed') == '0';
            });
            if (selected.length === 0) {
                alert('<?php echo esc_js(__('Please select at least one open roster to close.', 'intersoccer-reports-rosters')); ?>');
                return;
            }
            if (!confirm('<?php echo esc_js(__('Are you sure you want to close', 'intersoccer-reports-rosters')); ?> ' + selected.length + ' <?php echo esc_js(__('roster(s)?', 'intersoccer-reports-rosters')); ?>')) {
                return;
            }
            var eventSignatures = [];
            selected.each(function() {
                intersoccerSignaturesFromData($(this)).forEach(function(s) {
                    if (eventSignatures.indexOf(s) === -1) { eventSignatures.push(s); }
                });
            });
            $bulkCloseBtn.prop('disabled', true).text('<?php echo esc_js(__('Closing...', 'intersoccer-reports-rosters')); ?>');
            $.ajax({
                url: ajaxurl,
                type: 'POST',
                data: {
                    action: 'intersoccer_bulk_close_rosters',
                    nonce: '<?php echo wp_create_nonce('intersoccer_reports_rosters_nonce'); ?>',
                    event_signatures: eventSignatures
                },
                success: function(response) {
                    if (response.success) {
                        alert(response.data.message || '<?php echo esc_js(__('Rosters closed successfully.', 'intersoccer-reports-rosters')); ?>');
                        location.reload();
                    } else {
                        alert(response.data.message || '<?php echo esc_js(__('Failed to close rosters.', 'intersoccer-reports-rosters')); ?>');
                        $bulkCloseBtn.prop('disabled', false).text('<?php echo esc_js(__('Close Selected Rosters', 'intersoccer-reports-rosters')); ?>');
                    }
                },
                error: function() {
                    alert('<?php echo esc_js(__('An error occurred. Please try again.', 'intersoccer-reports-rosters')); ?>');
                    $bulkCloseBtn.prop('disabled', false).text('<?php echo esc_js(__('Close Selected Rosters', 'intersoccer-reports-rosters')); ?>');
                }
            });
        });
        $bulkReopenBtn.on('click', function() {
            var selected = $checkboxes.filter(':checked').filter(function() {
                return $(this).data('is-closed') == '1';
            });
            if (selected.length === 0) {
                alert('<?php echo esc_js(__('Please select at least one closed roster to reopen.', 'intersoccer-reports-rosters')); ?>');
                return;
            }
            if (!confirm('<?php echo esc_js(__('Are you sure you want to reopen', 'intersoccer-reports-rosters')); ?> ' + selected.length + ' <?php echo esc_js(__('roster(s)?', 'intersoccer-reports-rosters')); ?>')) {
                return;
            }
            var eventSignatures = [];
            selected.each(function() {
                intersoccerSignaturesFromData($(this)).forEach(function(s) {
                    if (eventSignatures.indexOf(s) === -1) { eventSignatures.push(s); }
                });
            });
            $bulkReopenBtn.prop('disabled', true).text('<?php echo esc_js(__('Reopening...', 'intersoccer-reports-rosters')); ?>');
            $.ajax({
                url: ajaxurl,
                type: 'POST',
                data: {
                    action: 'intersoccer_bulk_reopen_rosters',
                    nonce: '<?php echo wp_create_nonce('intersoccer_reports_rosters_nonce'); ?>',
                    event_signatures: eventSignatures
                },
                success: function(response) {
                    if (response.success) {
                        alert(response.data.message || '<?php echo esc_js(__('Rosters reopened successfully.', 'intersoccer-reports-rosters')); ?>');
                        location.reload();
                    } else {
                        alert(response.data.message || '<?php echo esc_js(__('Failed to reopen rosters.', 'intersoccer-reports-rosters')); ?>');
                        $bulkReopenBtn.prop('disabled', false).text('<?php echo esc_js(__('Reopen Selected Rosters', 'intersoccer-reports-rosters')); ?>');
                    }
                },
                error: function() {
                    alert('<?php echo esc_js(__('An error occurred. Please try again.', 'intersoccer-reports-rosters')); ?>');
                    $bulkReopenBtn.prop('disabled', false).text('<?php echo esc_js(__('Reopen Selected Rosters', 'intersoccer-reports-rosters')); ?>');
                }
            });
        });
        $(document).on('click', '.close-season-btn', function(e) {
            e.preventDefault();
            var $btn = $(this);
            var season = $btn.data('season');
            var page = $btn.data('page') || 'camps';
            var year = parseInt($btn.data('year'), 10) || 0;
            if (!year && season) {
                var yearMatch = String(season).match(/\b(20\d{2})\b/);
                if (yearMatch) {
                    year = parseInt(yearMatch[1], 10);
                }
            }
            if (!year) {
                alert('<?php echo esc_js(__('Year is required to close a season. Filter or label the season with a year (e.g. Autumn 2026) before closing.', 'intersoccer-reports-rosters')); ?>');
                return;
            }
            if (!confirm('<?php echo esc_js(__('Are you sure you want to close ALL active rosters in this season for the selected year? This action cannot be undone.', 'intersoccer-reports-rosters')); ?>')) {
                return;
            }
            $btn.prop('disabled', true).text('<?php echo esc_js(__('Closing...', 'intersoccer-reports-rosters')); ?>');
            $.ajax({
                url: ajaxurl,
                type: 'POST',
                data: {
                    action: 'intersoccer_close_season_rosters',
                    nonce: '<?php echo wp_create_nonce('intersoccer_reports_rosters_nonce'); ?>',
                    season: season,
                    year: year,
                    page: page
                },
                success: function(response) {
                    if (response.success) {
                        alert(response.data.message || '<?php echo esc_js(__('All rosters in season closed successfully.', 'intersoccer-reports-rosters')); ?>');
                        location.reload();
                    } else {
                        alert(response.data.message || '<?php echo esc_js(__('Failed to close rosters in season.', 'intersoccer-reports-rosters')); ?>');
                        $btn.prop('disabled', false).text('<?php echo esc_js(__('Close All in Season', 'intersoccer-reports-rosters')); ?>');
                    }
                },
                error: function() {
                    alert('<?php echo esc_js(__('An error occurred. Please try again.', 'intersoccer-reports-rosters')); ?>');
                    $btn.prop('disabled', false).text('<?php echo esc_js(__('Close All in Season', 'intersoccer-reports-rosters')); ?>');
                }
            });
        });
    });
    </script>
    <?php
}

/**
 * Whether admin camps/courses roster lists use consolidated (all languages) grouping.
 * Defaults to true; consolidated=0 opts into per-event_signature (WPML split) view.
 *
 * @return bool
 */
function intersoccer_roster_admin_consolidated_view_from_request() {
    if (!isset($_GET['consolidated'])) {
        return true;
    }
    $raw = sanitize_text_field(wp_unslash($_GET['consolidated']));
    if ($raw === '' || $raw === '0' || strtolower($raw) === 'false') {
        return false;
    }
    return true;
}

/**
 * Human-readable roster status filter (matches Camps/Courses Status dropdown).
 *
 * @param string $status_filter Raw query value: '', 'closed', or 'all'.
 */
function intersoccer_rosters_admin_status_filter_label($status_filter) {
    switch ($status_filter) {
        case 'closed':
            return __('Closed Only', 'intersoccer-reports-rosters');
        case 'all':
            return __('All', 'intersoccer-reports-rosters');
        default:
            return __('Active Only', 'intersoccer-reports-rosters');
    }
}

/**
 * Girls Only attribute filter for Camps/Courses listings.
 *
 * Backed by rosters.girls_only (from pa_girls-only Yes/No). Modes:
 * - all: no girls_only restriction (default)
 * - girls_only / yes: girls_only = 1
 * - mixed / no: girls_only = 0 (non–girls-only rows)
 *
 * @return string mixed|all|girls_only
 */
function intersoccer_rosters_admin_girls_only_mode_from_request() {
    $raw = isset($_GET['girls_only_mode']) ? sanitize_key(wp_unslash((string) $_GET['girls_only_mode'])) : '';
    if (in_array($raw, ['yes', 'girls_only'], true)) {
        return 'girls_only';
    }
    if (in_array($raw, ['no', 'mixed'], true)) {
        return 'mixed';
    }
    if ($raw === 'all') {
        return 'all';
    }

    return 'all';
}

/**
 * @param string $girls_only_mode mixed|all|girls_only
 */
function intersoccer_rosters_admin_girls_only_mode_filter_label($girls_only_mode) {
    switch ($girls_only_mode) {
        case 'girls_only':
            return __('Yes', 'intersoccer-reports-rosters');
        case 'mixed':
            return __('No', 'intersoccer-reports-rosters');
        default:
            return __('All', 'intersoccer-reports-rosters');
    }
}

/**
 * Allowed Activity Type values for the unified Rosters admin page.
 * Girls Only is a separate Yes/No attribute filter, not an activity type.
 *
 * @return string[]
 */
function intersoccer_rosters_admin_activity_types() {
    return ['camps', 'courses', 'tournaments'];
}

/**
 * Activity Type filter for the unified Rosters page (default camps).
 *
 * Obsolete activity_type=girls_only is remapped to camps + girls_only_mode=yes.
 *
 * @return string camps|courses|tournaments
 */
function intersoccer_rosters_admin_activity_type_from_request() {
    $raw = isset($_GET['activity_type']) ? sanitize_key(wp_unslash((string) $_GET['activity_type'])) : '';
    if ($raw === 'girls_only') {
        if (!isset($_GET['girls_only_mode']) || (string) $_GET['girls_only_mode'] === '') {
            $_GET['girls_only_mode'] = 'yes';
            $_REQUEST['girls_only_mode'] = 'yes';
        }
        $_GET['activity_type'] = 'camps';
        $_REQUEST['activity_type'] = 'camps';

        return 'camps';
    }
    if (in_array($raw, intersoccer_rosters_admin_activity_types(), true)) {
        return $raw;
    }

    return 'camps';
}

/**
 * @param string $activity_type camps|courses|tournaments
 */
function intersoccer_rosters_admin_activity_type_filter_label($activity_type) {
    switch ($activity_type) {
        case 'courses':
            return __('Courses', 'intersoccer-reports-rosters');
        case 'tournaments':
            return __('Tournaments', 'intersoccer-reports-rosters');
        default:
            return __('Camps', 'intersoccer-reports-rosters');
    }
}

/**
 * Whether the current admin request is the unified Rosters page.
 */
function intersoccer_rosters_is_unified_page() {
    $page = isset($_GET['page']) ? sanitize_key(wp_unslash((string) $_GET['page'])) : '';

    return $page === 'intersoccer-rosters';
}

/**
 * Admin page slug for roster list forms/links (unified or legacy).
 *
 * @param string $legacy_slug e.g. intersoccer-camps
 */
function intersoccer_rosters_list_page_slug($legacy_slug = 'intersoccer-camps') {
    if (intersoccer_rosters_is_unified_page()) {
        return 'intersoccer-rosters';
    }

    return $legacy_slug;
}

/**
 * Map legacy list page slugs → activity_type.
 * intersoccer-girls-only redirects to camps + Girls Only = Yes (handled in redirect helper).
 *
 * @return array<string,string>
 */
function intersoccer_rosters_legacy_page_activity_type_map() {
    return [
        'intersoccer-camps' => 'camps',
        'intersoccer-courses' => 'courses',
        'intersoccer-tournaments' => 'tournaments',
    ];
}

/**
 * Build unified Rosters URL, optionally preserving safe GET filters.
 *
 * @param string               $activity_type camps|courses|tournaments
 * @param array<string,mixed>  $source_get    Usually $_GET from a legacy bookmark.
 */
function intersoccer_rosters_unified_url($activity_type, array $source_get = []) {
    $activity_type = sanitize_key((string) $activity_type);
    if ($activity_type === 'girls_only') {
        $activity_type = 'camps';
        if (!isset($source_get['girls_only_mode']) || (string) $source_get['girls_only_mode'] === '') {
            $source_get['girls_only_mode'] = 'yes';
        }
    }
    if (!in_array($activity_type, intersoccer_rosters_admin_activity_types(), true)) {
        $activity_type = 'camps';
    }

    $args = [
        'page' => 'intersoccer-rosters',
        'activity_type' => $activity_type,
    ];

    $preserve = [
        'season',
        'venue',
        'camp_terms',
        'course_day',
        'age_group',
        'city',
        'status',
        'times',
        'type',
        'girls_only_mode',
        'consolidated',
        'action',
        '_wpnonce',
    ];
    foreach ($preserve as $key) {
        if (!isset($source_get[$key])) {
            continue;
        }
        $val = sanitize_text_field(wp_unslash((string) $source_get[$key]));
        if ($val !== '') {
            $args[$key] = $val;
        }
    }

    return add_query_arg($args, admin_url('admin.php'));
}

/**
 * Redirect legacy Camps/Courses/Girls Only/Tournaments bookmarks to Rosters.
 *
 * @param string $page Current admin page slug.
 * @return bool True when a redirect was issued (does not return).
 */
function intersoccer_rosters_maybe_redirect_legacy_list_page($page) {
    $page = sanitize_key((string) $page);
    if ($page === 'intersoccer-girls-only') {
        if (headers_sent()) {
            return false;
        }
        $get = $_GET;
        $get['girls_only_mode'] = 'yes';
        wp_safe_redirect(intersoccer_rosters_unified_url('camps', $get));
        exit;
    }

    $map = intersoccer_rosters_legacy_page_activity_type_map();
    if (!isset($map[$page])) {
        return false;
    }

    if (headers_sent()) {
        return false;
    }

    wp_safe_redirect(intersoccer_rosters_unified_url($map[$page], $_GET));
    exit;
}

/**
 * Print the Activity Type filter for the unified Rosters page.
 *
 * Activity Type is Camps | Courses | Tournaments. Girls Only is a separate Yes/No filter
 * (pa_girls-only attribute → rosters.girls_only).
 *
 * @param string $current camps|courses|tournaments
 */
function intersoccer_rosters_admin_print_activity_type_filter($current) {
    $current = sanitize_key((string) $current);
    if (!in_array($current, intersoccer_rosters_admin_activity_types(), true)) {
        $current = 'camps';
    }
    ?>
    <div class="filter-group">
        <label><?php esc_html_e('Activity Type', 'intersoccer-reports-rosters'); ?></label>
        <select name="activity_type" onchange="this.form.submit()">
            <option value="camps" <?php selected($current, 'camps'); ?>><?php esc_html_e('Camps', 'intersoccer-reports-rosters'); ?></option>
            <option value="courses" <?php selected($current, 'courses'); ?>><?php esc_html_e('Courses', 'intersoccer-reports-rosters'); ?></option>
            <option value="tournaments" <?php selected($current, 'tournaments'); ?>><?php esc_html_e('Tournaments', 'intersoccer-reports-rosters'); ?></option>
        </select>
    </div>
    <?php
}

/**
 * Print Girls Only Yes/No/All filter (product attribute → rosters.girls_only).
 *
 * @param string $current mixed|all|girls_only
 */
function intersoccer_rosters_admin_print_girls_only_filter($current) {
    $current = sanitize_key((string) $current);
    if (!in_array($current, ['all', 'mixed', 'girls_only'], true)) {
        $current = 'all';
    }
    ?>
    <div class="filter-group">
        <label><?php esc_html_e('Girls Only', 'intersoccer-reports-rosters'); ?></label>
        <select name="girls_only_mode" onchange="this.form.submit()">
            <option value="all" <?php selected($current, 'all'); ?>><?php esc_html_e('All', 'intersoccer-reports-rosters'); ?></option>
            <option value="yes" <?php selected($current, 'girls_only'); ?>><?php esc_html_e('Yes', 'intersoccer-reports-rosters'); ?></option>
            <option value="no" <?php selected($current, 'mixed'); ?>><?php esc_html_e('No', 'intersoccer-reports-rosters'); ?></option>
        </select>
    </div>
    <?php
}

/**
 * Whether a Program Year value should show Clear Filters.
 * An empty value and "all" are All Years. No Year and a calendar year are active.
 *
 * @param mixed $program_year
 * @return bool
 */
function intersoccer_rosters_program_year_filter_is_active($program_year) {
    $value = sanitize_text_field((string) $program_year);
    if ($value === '' || strcasecmp($value, 'all') === 0) {
        return false;
    }

    return true;
}

/**
 * Narrowing-notice label for an active Program Year filter.
 *
 * @param mixed $program_year
 * @return string
 */
function intersoccer_rosters_program_year_active_filter_label($program_year) {
    if (!intersoccer_rosters_program_year_filter_is_active($program_year)) {
        return '';
    }
    $value = sanitize_text_field((string) $program_year);
    $unknown = function_exists('intersoccer_roster_program_year_unknown_value')
        ? intersoccer_roster_program_year_unknown_value()
        : 'unknown';
    $display = ($value === $unknown)
        ? __('No Year', 'intersoccer-reports-rosters')
        : $value;

    return sprintf(
        /* translators: %s: calendar year or No Year */
        __('Program Year: %s', 'intersoccer-reports-rosters'),
        $display
    );
}

/**
 * Print the Program Year dropdown. English admin label. Value "unknown" means SQL NULL.
 *
 * @param string             $selected
 * @param array<int,int|string> $years
 */
function intersoccer_rosters_admin_print_program_year_filter($selected, array $years) {
    if (function_exists('intersoccer_rosters_program_year_column_exists')
        && !intersoccer_rosters_program_year_column_exists()) {
        return;
    }
    $selected = sanitize_text_field((string) $selected);
    $unknown = function_exists('intersoccer_roster_program_year_unknown_value')
        ? intersoccer_roster_program_year_unknown_value()
        : 'unknown';
    $clean = [];
    foreach ($years as $year) {
        $year = (int) $year;
        if ($year >= 1900 && $year <= 2100) {
            $clean[$year] = $year;
        }
    }
    rsort($clean, SORT_NUMERIC);
    if (preg_match('/^(19|20)\d{2}$/', $selected) && !isset($clean[(int) $selected])) {
        $clean[(int) $selected] = (int) $selected;
        rsort($clean, SORT_NUMERIC);
    }
    ?>
    <div class="filter-group">
        <label>Program Year</label>
        <select name="program_year" onchange="this.form.submit()" aria-describedby="intersoccer-program-year-filter-note">
            <option value="">All Years</option>
            <?php foreach ($clean as $year) : ?>
                <option value="<?php echo esc_attr((string) $year); ?>" <?php selected($selected, (string) $year); ?>><?php echo esc_html((string) $year); ?></option>
            <?php endforeach; ?>
            <option value="<?php echo esc_attr($unknown); ?>" <?php selected($selected, $unknown); ?>>No Year</option>
        </select>
    </div>
    <p id="intersoccer-program-year-filter-note" class="description"><?php esc_html_e('The Other Events export and the All Rosters export ignore the Program Year filter.', 'intersoccer-reports-rosters'); ?></p>
    <?php
}

/**
 * Unified Rosters admin page — dispatches by Activity Type (Camps / Courses / Tournaments).
 *
 * Girls Only is filtered via girls_only_mode (All / Yes / No), not a peer Activity Type.
 */
function intersoccer_render_rosters_page() {
    if (!intersoccer_user_can_view_roster_admin()) {
        wp_die(__('Permission denied.', 'intersoccer-reports-rosters'));
    }

    $activity_type = intersoccer_rosters_admin_activity_type_from_request();
    $_GET['activity_type'] = $activity_type;
    $_REQUEST['activity_type'] = $activity_type;

    switch ($activity_type) {
        case 'courses':
            intersoccer_render_courses_page();
            return;
        case 'tournaments':
            intersoccer_render_tournaments_page();
            return;
        default:
            intersoccer_render_camps_page();
    }
}

/**
 * Admin notice when roster list filters hide some aggregated event groups (runtime: fewer rows than loaded groups).
 *
 * @param string $page_slug Admin page query value (e.g. intersoccer-camps).
 * @param int    $shown     Count of groups after UI filters.
 * @param int    $total     Count of groups before UI filters (same roster load).
 * @param array  $active_filter_labels Human-readable active filter lines (non-empty only).
 */
function intersoccer_rosters_admin_narrowing_notice($page_slug, $shown, $total, array $active_filter_labels) {
    if ($shown >= $total || $total < 1) {
        return;
    }
    $clear_url = function_exists('intersoccer_rosters_clear_filters_url')
        ? intersoccer_rosters_clear_filters_url($page_slug)
        : admin_url('admin.php?page=' . rawurlencode($page_slug) . '&clear_isrr_filters=1');
    echo '<div class="notice notice-info inline"><p>';
    echo esc_html(
        sprintf(
            /* translators: 1: number of table rows, 2: total event groups for this load */
            __('Showing %1$d event row(s) out of %2$d for the current camp/course load. Some rows are hidden by the filters below.', 'intersoccer-reports-rosters'),
            $shown,
            $total
        )
    );
    if ($active_filter_labels) {
        echo ' <strong>' . esc_html__('Active filters:', 'intersoccer-reports-rosters') . '</strong> ';
        echo esc_html(implode('; ', $active_filter_labels));
    }
    echo ' ';
    echo '<a href="' . esc_url($clear_url) . '">' . esc_html__('Clear all filters', 'intersoccer-reports-rosters') . '</a>';
    echo '</p></div>';
}

/**
 * Updated Camps page with improved formatting, no booking_type split, and City display
 */
function intersoccer_render_camps_page() {
    if (!intersoccer_user_can_view_roster_admin()) {
        wp_die(__('Permission denied.', 'intersoccer-reports-rosters'));
    }

    $unified = intersoccer_rosters_is_unified_page();
    $page_slug = intersoccer_rosters_list_page_slug('intersoccer-camps');
    $activity_type = $unified ? intersoccer_rosters_admin_activity_type_from_request() : 'camps';

    if (function_exists('intersoccer_rosters_bootstrap_saved_list_filters')) {
        $filter_keys = ['season', 'venue', 'camp_terms', 'age_group', 'city', 'status', 'girls_only_mode', 'program_year'];
        if ($unified) {
            $filter_keys[] = 'activity_type';
            intersoccer_rosters_bootstrap_saved_list_filters('rosters_camps', $filter_keys, true);
        } else {
            intersoccer_rosters_bootstrap_saved_list_filters('camps', $filter_keys, true);
        }
    }

    // Check if user is a coach and filter venues accordingly
    $current_user = wp_get_current_user();
    $is_coach = in_array('coach', $current_user->roles);
    $coach_accessible_venues = [];

    if ($is_coach) {
        // Include the coach assignments class
        if (!class_exists('InterSoccer_Admin_Coach_Assignments')) {
            $crs_coach = WP_PLUGIN_DIR . '/customer-referral-system/includes/class-admin-coach-assignments.php';
            if (file_exists($crs_coach)) {
                require_once $crs_coach;
            }
        }
        if (class_exists('InterSoccer_Admin_Coach_Assignments')) {
            $coach_accessible_venues = InterSoccer_Admin_Coach_Assignments::get_coach_accessible_venues($current_user->ID);
        }
    }

    $selected_season = isset($_GET['season']) ? sanitize_text_field($_GET['season']) : '';
    $selected_program_year = isset($_GET['program_year']) ? sanitize_text_field($_GET['program_year']) : '';
    $program_year_filter_active = intersoccer_rosters_program_year_filter_is_active($selected_program_year);
    $selected_venue = isset($_GET['venue']) ? sanitize_text_field($_GET['venue']) : '';
    $selected_camp_terms = isset($_GET['camp_terms']) ? sanitize_text_field($_GET['camp_terms']) : '';
    $selected_age_group = isset($_GET['age_group']) ? sanitize_text_field($_GET['age_group']) : '';
    $selected_city = isset($_GET['city']) ? sanitize_text_field($_GET['city']) : '';
    $status_filter = isset($_GET['status']) ? sanitize_text_field($_GET['status']) : '';
    $girls_only_mode = intersoccer_rosters_admin_girls_only_mode_from_request();
    $show_closed = ($status_filter === 'closed' || $status_filter === 'all') ? $status_filter : false;
    $consolidated_view = intersoccer_roster_admin_consolidated_view_from_request();

    $service = intersoccer_oop_get_roster_listing_service();
    $result = $service->getCampListings(
        [
            'season' => $selected_season,
            'program_year' => $selected_program_year,
            'venue' => $selected_venue,
            'camp_terms' => $selected_camp_terms,
            'age_group' => $selected_age_group,
            'city' => $selected_city,
            'status' => $status_filter,
            'girls_only_mode' => $girls_only_mode,
        ],
        [
            'is_coach' => $is_coach,
            'accessible_venues' => $coach_accessible_venues,
        ],
        false,
        $consolidated_view
    );

    $query_time = $result['query_time'];
    $all_groups = $result['all_groups'];
    $display_groups = $result['display_groups'];
    $grouped = $result['grouped'];
    $all_seasons = $result['filters']['seasons'];
    $all_program_years = isset($result['filters']['program_years']) ? (array) $result['filters']['program_years'] : [];
    $all_venues = $result['filters']['venues'];
    $all_camp_terms = $result['filters']['camp_terms'];
    $all_age_groups = $result['filters']['age_groups'];
    $all_cities = $result['filters']['cities'];

    if (defined('WP_DEBUG') && WP_DEBUG) {
        error_log(sprintf(
            'InterSoccer OOP: Camps aggregation time %.4f seconds (%d groups shown / %d total)',
            $query_time,
            count($display_groups),
            count($all_groups)
        ));
    }

    $camp_group_total = count($all_groups);
    $camp_group_shown = count($display_groups);
    $camp_active_filter_labels = [];
    if ($selected_season !== '') {
        $camp_active_filter_labels[] = sprintf(
            /* translators: %s: season slug */
            __('Season: %s', 'intersoccer-reports-rosters'),
            intersoccer_normalize_season_for_display($selected_season)
        );
    }
    $program_year_label = intersoccer_rosters_program_year_active_filter_label($selected_program_year);
    if ($program_year_label !== '') {
        $camp_active_filter_labels[] = $program_year_label;
    }
    if ($selected_venue !== '') {
        $vn = function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($selected_venue, 'pa_intersoccer-venues') : $selected_venue;
        $camp_active_filter_labels[] = sprintf(__('Venue: %s', 'intersoccer-reports-rosters'), $vn);
    }
    if ($selected_camp_terms !== '') {
        $tn = function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($selected_camp_terms, 'pa_camp-terms') : $selected_camp_terms;
        $camp_active_filter_labels[] = sprintf(__('Camp term: %s', 'intersoccer-reports-rosters'), $tn);
    }
    if ($selected_age_group !== '') {
        $an = function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($selected_age_group, 'pa_age-group') : $selected_age_group;
        $camp_active_filter_labels[] = sprintf(__('Age group: %s', 'intersoccer-reports-rosters'), $an);
    }
    if ($selected_city !== '') {
        $camp_active_filter_labels[] = sprintf(__('City: %s', 'intersoccer-reports-rosters'), $selected_city);
    }
    if ($status_filter !== '') {
        $camp_active_filter_labels[] = sprintf(
            __('Status: %s', 'intersoccer-reports-rosters'),
            intersoccer_rosters_admin_status_filter_label($status_filter)
        );
    }
    if ($unified) {
        $camp_active_filter_labels[] = sprintf(
            /* translators: %s: activity type label */
            __('Activity Type: %s', 'intersoccer-reports-rosters'),
            intersoccer_rosters_admin_activity_type_filter_label($activity_type)
        );
    }
    if ($girls_only_mode !== 'all') {
        $camp_active_filter_labels[] = sprintf(
            /* translators: %s: All, Yes, or No */
            __('Girls Only: %s', 'intersoccer-reports-rosters'),
            intersoccer_rosters_admin_girls_only_mode_filter_label($girls_only_mode)
        );
    }

    $clear_filters_url = function_exists('intersoccer_rosters_clear_filters_url')
        ? intersoccer_rosters_clear_filters_url($page_slug, $unified ? ['activity_type' => $activity_type] : [])
        : admin_url('admin.php?page=' . rawurlencode($page_slug) . '&clear_isrr_filters=1');

    // Render the page
    ?>
    <div class="wrap intersoccer-rosters-page">
        <div class="roster-header">
            <h1>⚽ <?php echo esc_html($unified ? __('Rosters', 'intersoccer-reports-rosters') : __('Camps', 'intersoccer-reports-rosters')); ?></h1>
        </div>
        <?php intersoccer_rosters_admin_narrowing_notice($page_slug, $camp_group_shown, $camp_group_total, $camp_active_filter_labels); ?>

        <div class="export-buttons">
            <form method="post" action="<?php echo esc_url(admin_url('admin-ajax.php')); ?>" target="_blank">
                <input type="hidden" name="action" value="intersoccer_export_all_rosters">
                <input type="hidden" name="export_type" value="camps">
                <input type="hidden" name="nonce" value="<?php echo esc_attr(wp_create_nonce('intersoccer_reports_rosters_nonce')); ?>">
                <?php
                if (function_exists('intersoccer_rosters_print_export_filter_hidden_fields')) {
                    intersoccer_rosters_print_export_filter_hidden_fields([
                        'season' => $selected_season,
                        'program_year' => $selected_program_year,
                        'venue' => $selected_venue,
                        'camp_terms' => $selected_camp_terms,
                        'age_group' => $selected_age_group,
                        'city' => $selected_city,
                        'status' => $status_filter,
                        'girls_only_mode' => $girls_only_mode,
                        'consolidated' => $consolidated_view ? '1' : '0',
                    ]);
                }
                ?>
                <input type="submit" name="export_camps" class="button button-primary" 
                    value="<?php _e('↓ Export All Camps', 'intersoccer-reports-rosters'); ?>">
            </form>
        </div>

        <div class="roster-filters">
            <form method="get" class="filter-form" action="<?php echo esc_url(admin_url('admin.php')); ?>">
                <input type="hidden" name="page" value="<?php echo esc_attr($page_slug); ?>">
                <?php
                // Ensure selected values appear in option lists so dropdowns persist after filter (and support combining filters)
                if ($selected_season !== '' && !in_array($selected_season, (array) $all_seasons, true)) {
                    $all_seasons = array_merge([$selected_season], (array) $all_seasons);
                    $all_seasons = array_unique($all_seasons);
                    sort($all_seasons, SORT_NATURAL | SORT_FLAG_CASE);
                }
                if ($selected_venue !== '' && !in_array($selected_venue, (array) $all_venues, true)) {
                    $all_venues = array_merge([$selected_venue], (array) $all_venues);
                    $all_venues = array_unique($all_venues);
                    sort($all_venues, SORT_NATURAL | SORT_FLAG_CASE);
                }
                if ($selected_camp_terms !== '' && !in_array($selected_camp_terms, (array) $all_camp_terms, true)) {
                    $all_camp_terms = array_merge([$selected_camp_terms], (array) $all_camp_terms);
                    $all_camp_terms = array_unique($all_camp_terms);
                    sort($all_camp_terms, SORT_NATURAL | SORT_FLAG_CASE);
                }
                if ($selected_age_group !== '' && !in_array($selected_age_group, (array) $all_age_groups, true)) {
                    $all_age_groups = array_merge([$selected_age_group], (array) $all_age_groups);
                    $all_age_groups = array_unique($all_age_groups);
                    sort($all_age_groups, SORT_NATURAL | SORT_FLAG_CASE);
                }
                if ($selected_city !== '' && !in_array($selected_city, (array) $all_cities, true)) {
                    $all_cities = array_merge([$selected_city], (array) $all_cities);
                    $all_cities = array_unique($all_cities);
                    sort($all_cities, SORT_NATURAL | SORT_FLAG_CASE);
                }
                if ($unified) {
                    intersoccer_rosters_admin_print_activity_type_filter($activity_type);
                }
                ?>
                <div class="filter-group">
            <label>Season</label>
            <select name="season" onchange="this.form.submit()">
                <option value="">All Seasons</option>
                <?php foreach ($all_seasons as $season): ?>
                    <option value="<?php echo esc_attr($season); ?>" <?php selected($selected_season, $season); ?>>
                        <?php echo esc_html(intersoccer_normalize_season_for_display($season)); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php intersoccer_rosters_admin_print_program_year_filter($selected_program_year, $all_program_years); ?>
        <div class="filter-group">
            <label>Venue</label>
            <select name="venue" onchange="this.form.submit()">
                <option value="">All Venues</option>
                <?php foreach ($all_venues as $venue): ?>
                    <option value="<?php echo esc_attr($venue); ?>" <?php selected($selected_venue, $venue); ?>>
                        <?php echo esc_html(function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($venue, 'pa_intersoccer-venues') : $venue); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="filter-group">
            <label>Camp Term</label>
            <select name="camp_terms" onchange="this.form.submit()">
                <option value="">All Camp Terms</option>
                <?php foreach ($all_camp_terms as $camp_term): ?>
                    <option value="<?php echo esc_attr($camp_term); ?>" <?php selected($selected_camp_terms, $camp_term); ?>>
                        <?php echo esc_html(function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($camp_term, 'pa_camp-terms') : $camp_term); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="filter-group">
            <label>Age Group</label>
            <select name="age_group" onchange="this.form.submit()">
                <option value="">All Age Groups</option>
                <?php foreach ($all_age_groups as $age_group): ?>
                    <option value="<?php echo esc_attr($age_group); ?>" <?php selected($selected_age_group, $age_group); ?>>
                        <?php echo esc_html(function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($age_group, 'pa_age-group') : $age_group); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="filter-group">
            <label>City</label>
            <select name="city" onchange="this.form.submit()">
                <option value="">All Cities</option>
                <?php foreach ($all_cities as $city): ?>
                    <option value="<?php echo esc_attr($city); ?>" <?php selected($selected_city, $city); ?>>
                        <?php echo esc_html($city); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="filter-group">
            <label>Status</label>
            <select name="status" onchange="this.form.submit()">
                <option value="">Active Only</option>
                <option value="closed" <?php selected($status_filter, 'closed'); ?>>Closed Only</option>
                <option value="all" <?php selected($status_filter, 'all'); ?>>All</option>
            </select>
        </div>
        <?php intersoccer_rosters_admin_print_girls_only_filter($girls_only_mode); ?>
        <div class="filter-group">
            <label style="display:flex;align-items:center;gap:6px;">
                <input type="hidden" name="consolidated" value="0" />
                <input type="checkbox" name="consolidated" value="1" <?php checked($consolidated_view); ?> onchange="this.form.submit()" />
                <?php _e('Consolidated (all languages)', 'intersoccer-reports-rosters'); ?>
            </label>
        </div>
        <?php if ($selected_season || $selected_venue || $selected_camp_terms || $selected_age_group || $selected_city || $status_filter || $girls_only_mode !== 'all' || $program_year_filter_active): ?>
                <div class="filter-group">
                    <a href="<?php echo esc_url($clear_filters_url); ?>" class="button button-secondary">
                        ↻ <?php _e('Clear Filters', 'intersoccer-reports-rosters'); ?>
                    </a>
                </div>
                <?php endif; ?>
            </form>
        </div>

        <div class="sports-rosters">
            <?php if (empty($grouped)): ?>
                <?php
                $has_active_filters = $selected_season || $selected_venue || $selected_camp_terms || $selected_age_group || $selected_city || $status_filter || $girls_only_mode !== 'all' || $program_year_filter_active;
                if ($has_active_filters) {
                    intersoccer_render_empty_state([
                        'title'        => __('No camps match these filters', 'intersoccer-reports-rosters'),
                        'message'      => __('Try adjusting your filters or clear them to see all camps.', 'intersoccer-reports-rosters'),
                        'icon'         => 'dashicons-groups',
                        'variant'      => 'no-results',
                        'action_label' => __('Clear Filters', 'intersoccer-reports-rosters'),
                        'action_url'   => $clear_filters_url,
                    ]);
                } else {
                    intersoccer_render_empty_state([
                        'title'        => __('No camps found', 'intersoccer-reports-rosters'),
                        'message'      => __('No roster rows are listed for this view yet.', 'intersoccer-reports-rosters'),
                        'icon'         => 'dashicons-groups',
                        'variant'      => 'empty',
                    ]);
                }
                ?>
            <?php else: ?>
                <?php foreach ($grouped as $season => $camps): ?>
                    <div class="roster-season">
                        <div class="season-header">
                            <h2 class="season-title">
                                <?php echo esc_html(intersoccer_normalize_season_for_display($season)); ?>
                            </h2>
                            <div class="season-stats">
                                <?php 
                                $season_total = array_sum(array_column($camps, 'total_players'));
                                $camp_count = count($camps);
                                $active_count = count(array_filter($camps, function($camp) { return empty($camp['event_completed']); }));
                                ?>
                                <span class="stat-item">
                                    Players: <?php echo $season_total; ?> <?php _e('players', 'intersoccer-reports-rosters'); ?>
                                </span>
                                <span class="stat-item">
                                    Camps: <?php echo $camp_count; ?> <?php _e('camps', 'intersoccer-reports-rosters'); ?>
                                </span>
                            </div>
                            <div class="season-actions">
                                <?php if ($active_count > 0): ?>
                                    <?php
                                    $close_year = function_exists('intersoccer_resolve_program_year')
                                        ? intersoccer_resolve_program_year([], 0, 0, $season)
                                        : (function_exists('intersoccer_extract_year_from_season')
                                            ? intersoccer_extract_year_from_season($season)
                                            : null);
                                    if ($close_year === null && !empty($camps) && function_exists('intersoccer_reports_resolve_program_year')) {
                                        $years = [];
                                        foreach ($camps as $camp_row) {
                                            $y = intersoccer_reports_resolve_program_year(is_array($camp_row) ? $camp_row : (array) $camp_row);
                                            if ($y !== null) {
                                                $years[$y] = true;
                                            }
                                        }
                                        if (count($years) === 1) {
                                            $close_year = (int) array_key_first($years);
                                        }
                                    }
                                    ?>
                                    <button type="button" class="close-season-btn" 
                                            data-season="<?php echo esc_attr($season); ?>"
                                            data-year="<?php echo esc_attr($close_year !== null ? (string) (int) $close_year : ''); ?>"
                                            data-page="camps"
                                            title="<?php esc_attr_e('Close all active rosters in this season', 'intersoccer-reports-rosters'); ?>">
                                        <?php _e('Close All in Season', 'intersoccer-reports-rosters'); ?>
                                    </button>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="camps-grid">
                            <?php foreach ($camps as $camp): ?>
                                <div class="camp-card<?php echo !empty($camp['girls_only']) ? ' camp-card--girls-only' : ''; ?>">
                                    <?php
                                    $camp_sig_list = !empty($camp['merged_event_signatures'])
                                        ? $camp['merged_event_signatures']
                                        : array_filter([$camp['event_signature'] ?? '']);
                                    $camp_sigs_csv = esc_attr(implode(',', $camp_sig_list));
                                    ?>
                                    <input type="checkbox" class="roster-checkbox" 
                                           data-event-signature="<?php echo esc_attr($camp['event_signature']); ?>"
                                           data-event-signatures="<?php echo $camp_sigs_csv; ?>"
                                           data-is-closed="<?php echo !empty($camp['event_completed']) ? '1' : '0'; ?>">
                                    <div class="camp-header">
                                        <?php if (!empty($camp['girls_only'])): ?>
                                            <span class="roster-badge roster-badge--girls-only"><?php esc_html_e('Girls Only', 'intersoccer-reports-rosters'); ?></span>
                                        <?php endif; ?>
                                        <h3 class="camp-venue">
                                            📍 <?php echo esc_html(function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($camp['venue'], 'pa_intersoccer-venues') : ($camp['venue'] ?: 'Unknown Venue')); ?>
                                        </h3>
                                    </div>
                                    <div class="camp-details">
                                        <div class="detail-row">
                                            <span class="detail-label">📅 Camp Term</span>
                                            <span class="detail-value"><?php echo esc_html(function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($camp['camp_terms'], 'pa_camp-terms') : ($camp['camp_terms'] ?: 'TBD')); ?></span>
                                        </div>
                                        <div class="detail-row">
                                            <span class="detail-label">⏰ Times</span>
                                            <span class="detail-value"><?php echo esc_html(function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($camp['times'], 'pa_camp-times') : ($camp['times'] ?: 'TBD')); ?></span>
                                        </div>
                                        <div class="detail-row">
                                            <span class="detail-label">👶 Age Group</span>
                                            <span class="detail-value">
                                                <?php echo esc_html(function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($camp['age_group'], 'pa_age-group') : $camp['age_group']); ?>
                                            </span>
                                        </div>
                                        <div class="detail-row">
                                            <span class="detail-label">🌆 City</span>
                                            <span class="detail-value"><?php echo esc_html(function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($camp['city'], 'pa_city') : ($camp['city'] ?: 'N/A')); ?></span>
                                        </div>
                                    </div>
                                    <div class="camp-footer">
                                        <div class="player-count">
                                            <span class="count-number <?php echo intersoccer_get_count_class($camp['total_players']); ?>"><?php echo esc_html($camp['total_players']); ?></span>
                                            <span class="count-label"><?php _e('players', 'intersoccer-reports-rosters'); ?></span>
                                        </div>
                                        <div class="camp-actions">
                                            <?php
                                            $view_url = function_exists('intersoccer_get_roster_listing_group_details_url')
                                                ? intersoccer_get_roster_listing_group_details_url($camp, 'camps')
                                                : (function_exists('intersoccer_get_roster_details_url_for_listing_group')
                                                    ? intersoccer_get_roster_details_url_for_listing_group($camp, 'camps')
                                                    : add_query_arg(
                                                        ['page' => 'intersoccer-roster-details', 'from' => 'camps', 'event_signature' => $camp['event_signature'] ?? ''],
                                                        admin_url('admin.php')
                                                    ));
                                            $is_closed = !empty($camp['event_completed']);
                                            ?>
                                            <a href="<?php echo esc_url($view_url); ?>" class="button-roster-view">
                                                <?php _e('View Roster', 'intersoccer-reports-rosters'); ?>
                                            </a>
                                            <?php if ($is_closed): ?>
                                                <button type="button" class="reopen-roster-btn" 
                                                        data-event-signature="<?php echo esc_attr($camp['event_signature']); ?>"
                                                        data-event-signatures="<?php echo $camp_sigs_csv; ?>"
                                                        title="<?php esc_attr_e('Reopen Roster', 'intersoccer-reports-rosters'); ?>">
                                                    <?php _e('Reopen', 'intersoccer-reports-rosters'); ?>
                                                </button>
                                            <?php else: ?>
                                                <button type="button" class="close-roster-btn" 
                                                        data-event-signature="<?php echo esc_attr($camp['event_signature']); ?>"
                                                        data-event-signatures="<?php echo $camp_sigs_csv; ?>"
                                                        title="<?php esc_attr_e('Close Out Roster', 'intersoccer-reports-rosters'); ?>">
                                                    <?php _e('Close Out', 'intersoccer-reports-rosters'); ?>
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
    <?php intersoccer_roster_listing_page_scripts(); ?>
<?php
}

/**
 * Updated Courses page with improved formatting
 */
function intersoccer_render_courses_page() {
    if (!intersoccer_user_can_view_roster_admin()) {
        wp_die(__('Permission denied.', 'intersoccer-reports-rosters'));
    }

    $unified = intersoccer_rosters_is_unified_page();
    $page_slug = intersoccer_rosters_list_page_slug('intersoccer-courses');
    $activity_type = $unified ? intersoccer_rosters_admin_activity_type_from_request() : 'courses';

    if (function_exists('intersoccer_rosters_bootstrap_saved_list_filters')) {
        $filter_keys = ['season', 'venue', 'course_day', 'age_group', 'city', 'status', 'girls_only_mode', 'program_year'];
        if ($unified) {
            $filter_keys[] = 'activity_type';
            intersoccer_rosters_bootstrap_saved_list_filters('rosters_courses', $filter_keys, true);
        } else {
            intersoccer_rosters_bootstrap_saved_list_filters('courses', $filter_keys, true);
        }
    }

    // Check if user is a coach and filter venues accordingly
    $current_user = wp_get_current_user();
    $is_coach = in_array('coach', $current_user->roles);
    $coach_accessible_venues = [];

    if ($is_coach) {
        // Include the coach assignments class
        if (!class_exists('InterSoccer_Admin_Coach_Assignments')) {
            $crs_coach = WP_PLUGIN_DIR . '/customer-referral-system/includes/class-admin-coach-assignments.php';
            if (file_exists($crs_coach)) {
                require_once $crs_coach;
            }
        }
        if (class_exists('InterSoccer_Admin_Coach_Assignments')) {
            $coach_accessible_venues = InterSoccer_Admin_Coach_Assignments::get_coach_accessible_venues($current_user->ID);
        }
    }

    $status_filter = isset($_GET['status']) ? sanitize_text_field($_GET['status']) : '';
    $girls_only_mode = intersoccer_rosters_admin_girls_only_mode_from_request();

    $selected_season = isset($_GET['season']) ? sanitize_text_field($_GET['season']) : '';
    $selected_program_year = isset($_GET['program_year']) ? sanitize_text_field($_GET['program_year']) : '';
    $program_year_filter_active = intersoccer_rosters_program_year_filter_is_active($selected_program_year);
    $selected_venue = isset($_GET['venue']) ? sanitize_text_field($_GET['venue']) : '';
    $selected_course_day = isset($_GET['course_day']) ? sanitize_text_field($_GET['course_day']) : '';
    $selected_age_group = isset($_GET['age_group']) ? sanitize_text_field($_GET['age_group']) : '';
    $selected_city = isset($_GET['city']) ? sanitize_text_field($_GET['city']) : '';
    $consolidated_view = intersoccer_roster_admin_consolidated_view_from_request();

    $service = intersoccer_oop_get_roster_listing_service();
    $result = $service->getCourseListings(
        [
            'season' => $selected_season,
            'program_year' => $selected_program_year,
            'venue' => $selected_venue,
            'course_day' => $selected_course_day,
            'age_group' => $selected_age_group,
            'city' => $selected_city,
            'status' => $status_filter,
            'girls_only_mode' => $girls_only_mode,
        ],
        [
            'is_coach' => $is_coach,
            'accessible_venues' => $coach_accessible_venues,
        ],
        false,
        $consolidated_view
    );

    $query_time = $result['query_time'];
    $all_groups = $result['all_groups'];
    $display_groups = $result['display_groups'];
    $grouped = $result['grouped'];
    $all_seasons = $result['filters']['seasons'];
    $all_program_years = isset($result['filters']['program_years']) ? (array) $result['filters']['program_years'] : [];
    $all_venues = $result['filters']['venues'];
    $all_course_days = $result['filters']['course_days'];
    $all_age_groups = $result['filters']['age_groups'];
    $all_cities = $result['filters']['cities'];

    if (defined('WP_DEBUG') && WP_DEBUG) {
        error_log(sprintf(
            'InterSoccer OOP: Courses aggregation time %.4f seconds (%d groups shown / %d total)',
            $query_time,
            count($display_groups),
            count($all_groups)
        ));
    }

    $course_group_total = count($all_groups);
    $course_group_shown = count($display_groups);
    $selected_season_ui = function_exists('intersoccer_roster_resolve_course_season_for_filter_ui')
        ? intersoccer_roster_resolve_course_season_for_filter_ui($selected_season, (array) $all_seasons)
        : $selected_season;

    $course_active_filter_labels = [];
    if ($selected_season !== '') {
        $course_active_filter_labels[] = sprintf(
            __('Season: %s', 'intersoccer-reports-rosters'),
            intersoccer_normalize_season_for_display($selected_season)
        );
    }
    $program_year_label = intersoccer_rosters_program_year_active_filter_label($selected_program_year);
    if ($program_year_label !== '') {
        $course_active_filter_labels[] = $program_year_label;
    }
    if ($selected_venue !== '') {
        $cvn = function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($selected_venue, 'pa_intersoccer-venues') : $selected_venue;
        $course_active_filter_labels[] = sprintf(__('Venue: %s', 'intersoccer-reports-rosters'), $cvn);
    }
    if ($selected_course_day !== '') {
        $course_active_filter_labels[] = sprintf(__('Course day: %s', 'intersoccer-reports-rosters'), ucfirst($selected_course_day));
    }
    if ($selected_age_group !== '') {
        $cag = function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($selected_age_group, 'pa_age-group') : $selected_age_group;
        $course_active_filter_labels[] = sprintf(__('Age group: %s', 'intersoccer-reports-rosters'), $cag);
    }
    if ($selected_city !== '') {
        $course_active_filter_labels[] = sprintf(__('City: %s', 'intersoccer-reports-rosters'), $selected_city);
    }
    if ($status_filter !== '') {
        $course_active_filter_labels[] = sprintf(
            __('Status: %s', 'intersoccer-reports-rosters'),
            intersoccer_rosters_admin_status_filter_label($status_filter)
        );
    }
    if ($unified) {
        $course_active_filter_labels[] = sprintf(
            __('Activity Type: %s', 'intersoccer-reports-rosters'),
            intersoccer_rosters_admin_activity_type_filter_label($activity_type)
        );
    }
    if ($girls_only_mode !== 'all') {
        $course_active_filter_labels[] = sprintf(
            /* translators: %s: All, Yes, or No */
            __('Girls Only: %s', 'intersoccer-reports-rosters'),
            intersoccer_rosters_admin_girls_only_mode_filter_label($girls_only_mode)
        );
    }

    $clear_filters_url = function_exists('intersoccer_rosters_clear_filters_url')
        ? intersoccer_rosters_clear_filters_url($page_slug, $unified ? ['activity_type' => $activity_type] : [])
        : admin_url('admin.php?page=' . rawurlencode($page_slug) . '&clear_isrr_filters=1');

    // Render the page
    ?>
    <div class="wrap intersoccer-rosters-page">
        <div class="roster-header">
            <h1>⚽ <?php echo esc_html($unified ? __('Rosters', 'intersoccer-reports-rosters') : __('Courses', 'intersoccer-reports-rosters')); ?></h1>
        </div>
        <?php intersoccer_rosters_admin_narrowing_notice($page_slug, $course_group_shown, $course_group_total, $course_active_filter_labels); ?>

        <div class="export-buttons">
            <form method="post" action="<?php echo esc_url(admin_url('admin-ajax.php')); ?>" target="_blank">
                <input type="hidden" name="action" value="intersoccer_export_all_rosters">
                <input type="hidden" name="export_type" value="courses">
                <input type="hidden" name="nonce" value="<?php echo esc_attr(wp_create_nonce('intersoccer_reports_rosters_nonce')); ?>">
                <?php
                if (function_exists('intersoccer_rosters_print_export_filter_hidden_fields')) {
                    intersoccer_rosters_print_export_filter_hidden_fields([
                        'season' => $selected_season,
                        'program_year' => $selected_program_year,
                        'venue' => $selected_venue,
                        'course_day' => $selected_course_day,
                        'age_group' => $selected_age_group,
                        'city' => $selected_city,
                        'status' => $status_filter,
                        'girls_only_mode' => $girls_only_mode,
                        'consolidated' => $consolidated_view ? '1' : '0',
                    ]);
                }
                ?>
                <input type="submit" name="export_courses" class="button button-primary" 
                    value="<?php _e('↓ Export All Courses', 'intersoccer-reports-rosters'); ?>">
            </form>
        </div>

        <div class="roster-filters">
            <form method="get" class="filter-form" action="<?php echo esc_url(admin_url('admin.php')); ?>">
                <input type="hidden" name="page" value="<?php echo esc_attr($page_slug); ?>">
                <?php
                // Ensure selected values appear in option lists (use display season, not legacy raw DB labels).
                if ($selected_season_ui !== '' && !in_array($selected_season_ui, (array) $all_seasons, true)) {
                    $all_seasons = array_merge([$selected_season_ui], (array) $all_seasons);
                    $all_seasons = array_unique($all_seasons);
                    sort($all_seasons, SORT_NATURAL | SORT_FLAG_CASE);
                }
                if ($selected_venue !== '' && !in_array($selected_venue, (array) $all_venues, true)) {
                    $all_venues = array_merge([$selected_venue], (array) $all_venues);
                    $all_venues = array_unique($all_venues);
                    sort($all_venues, SORT_NATURAL | SORT_FLAG_CASE);
                }
                if ($selected_course_day !== '' && !in_array($selected_course_day, (array) $all_course_days, true)) {
                    $all_course_days = array_merge([$selected_course_day], (array) $all_course_days);
                    $all_course_days = array_unique($all_course_days);
                    sort($all_course_days, SORT_NATURAL | SORT_FLAG_CASE);
                }
                if ($selected_age_group !== '' && !in_array($selected_age_group, (array) $all_age_groups, true)) {
                    $all_age_groups = array_merge([$selected_age_group], (array) $all_age_groups);
                    $all_age_groups = array_unique($all_age_groups);
                    sort($all_age_groups, SORT_NATURAL | SORT_FLAG_CASE);
                }
                if ($selected_city !== '' && !in_array($selected_city, (array) $all_cities, true)) {
                    $all_cities = array_merge([$selected_city], (array) $all_cities);
                    $all_cities = array_unique($all_cities);
                    sort($all_cities, SORT_NATURAL | SORT_FLAG_CASE);
                }
                if ($unified) {
                    intersoccer_rosters_admin_print_activity_type_filter($activity_type);
                }
                ?>
                <div class="filter-group">
                    <label>Season</label>
                    <select name="season" onchange="this.form.submit()">
                        <option value="">All Seasons</option>
                        <?php foreach ($all_seasons as $season): ?>
                            <option value="<?php echo esc_attr($season); ?>" <?php selected($selected_season_ui, $season); ?>>
                                <?php echo esc_html(intersoccer_normalize_season_for_display($season)); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php intersoccer_rosters_admin_print_program_year_filter($selected_program_year, $all_program_years); ?>
                <div class="filter-group">
                    <label>Venue</label>
                    <select name="venue" onchange="this.form.submit()">
                        <option value="">All Venues</option>
                        <?php foreach ($all_venues as $venue): ?>
                            <option value="<?php echo esc_attr($venue); ?>" <?php selected($selected_venue, $venue); ?>>
                                <?php echo esc_html(function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($venue, 'pa_intersoccer-venues') : $venue); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-group">
                    <label>Course Day</label>
                    <select name="course_day" onchange="this.form.submit()">
                        <option value="">All Days</option>
                        <?php foreach ($all_course_days as $course_day): ?>
                            <option value="<?php echo esc_attr($course_day); ?>" <?php selected($selected_course_day, $course_day); ?>>
                                <?php echo esc_html(ucfirst($course_day)); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-group">
                    <label>Age Group</label>
                    <select name="age_group" onchange="this.form.submit()">
                        <option value="">All Age Groups</option>
                        <?php foreach ($all_age_groups as $age_group): ?>
                            <option value="<?php echo esc_attr($age_group); ?>" <?php selected($selected_age_group, $age_group); ?>>
                                <?php echo esc_html(function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($age_group, 'pa_age-group') : $age_group); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-group">
                    <label>City</label>
                    <select name="city" onchange="this.form.submit()">
                        <option value="">All Cities</option>
                        <?php foreach ($all_cities as $city): ?>
                            <option value="<?php echo esc_attr($city); ?>" <?php selected($selected_city, $city); ?>>
                                <?php echo esc_html($city); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-group">
                    <label>Status</label>
                    <select name="status" onchange="this.form.submit()">
                        <option value="">Active Only</option>
                        <option value="closed" <?php selected($status_filter, 'closed'); ?>>Closed Only</option>
                        <option value="all" <?php selected($status_filter, 'all'); ?>>All</option>
                    </select>
                </div>
                <?php intersoccer_rosters_admin_print_girls_only_filter($girls_only_mode); ?>
                <div class="filter-group">
                    <label style="display:flex;align-items:center;gap:6px;">
                        <input type="hidden" name="consolidated" value="0" />
                        <input type="checkbox" name="consolidated" value="1" <?php checked($consolidated_view); ?> onchange="this.form.submit()" />
                        <?php _e('Consolidated (all languages)', 'intersoccer-reports-rosters'); ?>
                    </label>
                </div>
                <?php if ($selected_season || $selected_venue || $selected_course_day || $selected_age_group || $selected_city || $status_filter || $girls_only_mode !== 'all' || $program_year_filter_active): ?>
                <div class="filter-group">
                    <a href="<?php echo esc_url($clear_filters_url); ?>" class="button button-secondary">
                        ↻ <?php _e('Clear Filters', 'intersoccer-reports-rosters'); ?>
                    </a>
                </div>
                <?php endif; ?>
            </form>
        </div>

        <!-- Bulk Actions Bar -->
        <div class="bulk-actions-bar" id="bulk-actions-bar">
            <span class="selected-count" id="selected-count">0 selected</span>
            <button type="button" class="button button-primary" id="bulk-close-btn">
                <?php _e('Close Selected Rosters', 'intersoccer-reports-rosters'); ?>
            </button>
            <button type="button" class="button button-secondary" id="bulk-reopen-btn">
                <?php _e('Reopen Selected Rosters', 'intersoccer-reports-rosters'); ?>
            </button>
            <button type="button" class="button button-secondary" id="clear-selection-btn">
                <?php _e('Clear Selection', 'intersoccer-reports-rosters'); ?>
            </button>
        </div>

        <div class="sports-rosters">
            <?php if (empty($grouped)): ?>
                <?php
                $has_active_filters = $selected_season || $selected_venue || $selected_course_day || $selected_age_group || $selected_city || $status_filter || $girls_only_mode !== 'all' || $program_year_filter_active;
                if ($has_active_filters) {
                    intersoccer_render_empty_state([
                        'title'        => __('No courses match these filters', 'intersoccer-reports-rosters'),
                        'message'      => __('Try adjusting your filters or clear them to see all courses.', 'intersoccer-reports-rosters'),
                        'icon'         => 'dashicons-groups',
                        'variant'      => 'no-results',
                        'action_label' => __('Clear Filters', 'intersoccer-reports-rosters'),
                        'action_url'   => $clear_filters_url,
                    ]);
                } else {
                    intersoccer_render_empty_state([
                        'title'        => __('No courses found', 'intersoccer-reports-rosters'),
                        'message'      => __('No roster rows are listed for this view yet.', 'intersoccer-reports-rosters'),
                        'icon'         => 'dashicons-groups',
                        'variant'      => 'empty',
                    ]);
                }
                ?>
            <?php else: ?>
                <?php foreach ($grouped as $season => $day_groups): ?>
                    <div class="roster-season">
                        <div class="season-header">
                            <h2 class="season-title">
                                <?php echo esc_html(intersoccer_normalize_season_for_display($season)); ?>
                            </h2>
                            <div class="season-stats">
                                <?php 
                                $season_total = 0;
                                $event_count = 0;
                                $active_count = 0;
                                foreach ($day_groups as $day => $courses) {
                                    $season_total += array_sum(array_column($courses, 'total_players'));
                                    $event_count += count($courses);
                                    $active_count += count(array_filter($courses, function($course) { return empty($course['event_completed']); }));
                                }
                                ?>
                                <span class="stat-item">
                                    Players: <?php echo $season_total; ?> <?php _e('players', 'intersoccer-reports-rosters'); ?>
                                </span>
                                <span class="stat-item">
                                    <?php echo esc_html(sprintf(__('Courses: %d', 'intersoccer-reports-rosters'), (int) $event_count)); ?>
                                </span>
                            </div>
                            <div class="season-actions">
                                <?php if ($active_count > 0): ?>
                                    <?php
                                    $close_year = function_exists('intersoccer_resolve_program_year')
                                        ? intersoccer_resolve_program_year([], 0, 0, $season)
                                        : (function_exists('intersoccer_extract_year_from_season')
                                            ? intersoccer_extract_year_from_season($season)
                                            : null);
                                    if ($close_year === null && !empty($day_groups) && function_exists('intersoccer_reports_resolve_program_year')) {
                                        $years = [];
                                        foreach ($day_groups as $courses) {
                                            foreach ((array) $courses as $course_row) {
                                                $y = intersoccer_reports_resolve_program_year(is_array($course_row) ? $course_row : (array) $course_row);
                                                if ($y !== null) {
                                                    $years[$y] = true;
                                                }
                                            }
                                        }
                                        if (count($years) === 1) {
                                            $close_year = (int) array_key_first($years);
                                        }
                                    }
                                    ?>
                                    <button type="button" class="close-season-btn" 
                                            data-season="<?php echo esc_attr($season); ?>"
                                            data-year="<?php echo esc_attr($close_year !== null ? (string) (int) $close_year : ''); ?>"
                                            data-page="courses"
                                            title="<?php esc_attr_e('Close all active rosters in this season', 'intersoccer-reports-rosters'); ?>">
                                        <?php _e('Close All in Season', 'intersoccer-reports-rosters'); ?>
                                    </button>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php foreach ($day_groups as $day => $courses): ?>
                            <?php if (!empty($courses)): ?>
                                <div class="day-group">
                                    <h3><?php echo esc_html(ucfirst($day)); ?></h3>
                                </div>
                                <div class="courses-grid">
                                    <?php foreach ($courses as $course): ?>
                                        <div class="course-card<?php echo !empty($course['girls_only']) ? ' course-card--girls-only' : ''; ?>">
                                            <?php
                                            $course_sig_list = !empty($course['merged_event_signatures'])
                                                ? $course['merged_event_signatures']
                                                : array_filter([$course['event_signature'] ?? '']);
                                            $course_sigs_csv = esc_attr(implode(',', $course_sig_list));
                                            ?>
                                            <input type="checkbox" class="roster-checkbox" 
                                                   data-event-signature="<?php echo esc_attr($course['event_signature']); ?>"
                                                   data-event-signatures="<?php echo $course_sigs_csv; ?>"
                                                   data-is-closed="<?php echo !empty($course['event_completed']) ? '1' : '0'; ?>">
                                            <div class="course-header">
                                                <?php if (!empty($course['girls_only'])): ?>
                                                    <span class="roster-badge roster-badge--girls-only"><?php esc_html_e('Girls Only', 'intersoccer-reports-rosters'); ?></span>
                                                <?php endif; ?>
                                                <h3 class="course-venue">
                                                    📍 <?php echo esc_html(function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($course['venue'], 'pa_intersoccer-venues') : ($course['venue'] ?: 'Unknown Venue')); ?>
                                                </h3>
                                            </div>
                                            <div class="course-details">
                                                <div class="detail-row">
                                                    <span class="detail-label">👶 Age Group</span>
                                                    <span class="detail-value"><?php echo esc_html(function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($course['age_group'], 'pa_age-group') : $course['age_group']); ?></span>
                                                </div>
                                                <div class="detail-row">
                                                    <span class="detail-label">⏰ Times</span>
                                                    <span class="detail-value"><?php echo esc_html($course['times'] ?: 'TBD'); ?></span>
                                                </div>
                                                <div class="detail-row">
                                                    <span class="detail-label">📅 Duration</span>
                                                    <span class="detail-value">
                                                        <?php
                                                        $duration_label = function_exists('intersoccer_roster_format_date_range_or_tbd')
                                                            ? intersoccer_roster_format_date_range_or_tbd(
                                                                $course['corrected_start_date'] ?? null,
                                                                $course['corrected_end_date'] ?? null
                                                            )
                                                            : 'TBD';
                                                        echo esc_html($duration_label);
                                                        ?>
                                                    </span>
                                                </div>
                                                <div class="detail-row">
                                                    <span class="detail-label">🌆 City</span>
                                                    <span class="detail-value"><?php echo esc_html(function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($course['city'], 'pa_city') : ($course['city'] ?: 'N/A')); ?></span>
                                                </div>
                                            </div>
                                            <div class="course-footer">
                                                <div class="player-count">
                                                   <span class="count-number <?php echo intersoccer_get_count_class($course['total_players']); ?>"><?php echo esc_html($course['total_players']); ?></span>
                                                    <span class="count-label"><?php _e('players', 'intersoccer-reports-rosters'); ?></span>
                                                </div>
                                                <div class="course-actions">
                                                    <?php
                                                    $view_url = function_exists('intersoccer_get_roster_listing_group_details_url')
                                                        ? intersoccer_get_roster_listing_group_details_url($course, 'courses')
                                                        : (function_exists('intersoccer_get_roster_details_url_for_listing_group')
                                                            ? intersoccer_get_roster_details_url_for_listing_group($course, 'courses')
                                                            : add_query_arg(
                                                                ['page' => 'intersoccer-roster-details', 'from' => 'courses', 'event_signature' => $course['event_signature'] ?? ''],
                                                                admin_url('admin.php')
                                                            ));
                                                    $is_closed = !empty($course['event_completed']);
                                                    ?>
                                                    <a href="<?php echo esc_url($view_url); ?>" class="button-roster-view">
                                                        <?php _e('View Roster', 'intersoccer-reports-rosters'); ?>
                                                    </a>
                                                    <?php if ($is_closed): ?>
                                                        <button type="button" class="reopen-roster-btn" 
                                                                data-event-signature="<?php echo esc_attr($course['event_signature']); ?>"
                                                                data-event-signatures="<?php echo $course_sigs_csv; ?>"
                                                                title="<?php esc_attr_e('Reopen Roster', 'intersoccer-reports-rosters'); ?>">
                                                            <?php _e('Reopen', 'intersoccer-reports-rosters'); ?>
                                                        </button>
                                                    <?php else: ?>
                                                        <button type="button" class="close-roster-btn" 
                                                                data-event-signature="<?php echo esc_attr($course['event_signature']); ?>"
                                                                data-event-signatures="<?php echo $course_sigs_csv; ?>"
                                                                title="<?php esc_attr_e('Close Out Roster', 'intersoccer-reports-rosters'); ?>">
                                                            <?php _e('Close Out', 'intersoccer-reports-rosters'); ?>
                                                        </button>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
    <?php intersoccer_roster_listing_page_scripts(); ?>
<?php
}

/**
 * Render Girls Only page with improved formatting
 */
function intersoccer_render_girls_only_page() {
    if (!intersoccer_user_can_view_roster_admin()) {
        wp_die(__('Permission denied.', 'intersoccer-reports-rosters'));
    }

    $unified = intersoccer_rosters_is_unified_page();
    $page_slug = intersoccer_rosters_list_page_slug('intersoccer-girls-only');
    $activity_type = $unified ? intersoccer_rosters_admin_activity_type_from_request() : 'girls_only';

    if (function_exists('intersoccer_rosters_bootstrap_saved_list_filters')) {
        $filter_keys = ['season', 'type', 'venue', 'camp_terms', 'course_day', 'age_group', 'city', 'status', 'program_year'];
        if ($unified) {
            $filter_keys[] = 'activity_type';
            intersoccer_rosters_bootstrap_saved_list_filters('rosters_girls_only', $filter_keys, false);
        } else {
            intersoccer_rosters_bootstrap_saved_list_filters('girls_only', $filter_keys, false);
        }
    }

    // Check if user is a coach and filter venues accordingly
    $current_user = wp_get_current_user();
    $is_coach = in_array('coach', $current_user->roles);
    $coach_accessible_venues = [];

    if ($is_coach) {
        // Include the coach assignments class
        if (!class_exists('InterSoccer_Admin_Coach_Assignments')) {
            $crs_coach = WP_PLUGIN_DIR . '/customer-referral-system/includes/class-admin-coach-assignments.php';
            if (file_exists($crs_coach)) {
                require_once $crs_coach;
            }
        }
        if (class_exists('InterSoccer_Admin_Coach_Assignments')) {
            $coach_accessible_venues = InterSoccer_Admin_Coach_Assignments::get_coach_accessible_venues($current_user->ID);
        }
    }

    $status_filter = isset($_GET['status']) ? sanitize_text_field($_GET['status']) : '';

    $girls_action = isset($_GET['girls_roster_action']) ? sanitize_key($_GET['girls_roster_action']) : '';
    $girls_signature = isset($_GET['event_signature']) ? sanitize_text_field($_GET['event_signature']) : '';
    if (in_array($girls_action, ['close', 'reopen'], true) && $girls_signature !== '') {
        if (current_user_can('manage_options') && isset($_GET['_wpnonce']) && wp_verify_nonce(sanitize_text_field((string) $_GET['_wpnonce']), 'intersoccer_girls_roster_action_' . $girls_signature)) {
            global $wpdb;
            $table = $wpdb->prefix . 'intersoccer_rosters';
            $flag = $girls_action === 'close' ? 1 : 0;
            $updated = $wpdb->update(
                $table,
                ['event_completed' => $flag],
                ['event_signature' => $girls_signature],
                ['%d'],
                ['%s']
            );
            if ($updated !== false) {
                delete_transient('intersoccer_rosters_cache');
                $redirect = remove_query_arg(['girls_roster_action', 'event_signature', '_wpnonce'], wp_unslash($_SERVER['REQUEST_URI']));
                $redirect = add_query_arg('girls_action_result', $girls_action === 'close' ? 'closed' : 'reopened', $redirect);
                wp_safe_redirect($redirect);
                exit;
            }
        }
    }

    $selected_season = isset($_GET['season']) ? sanitize_text_field($_GET['season']) : '';
    $selected_program_year = isset($_GET['program_year']) ? sanitize_text_field($_GET['program_year']) : '';
    $program_year_filter_active = intersoccer_rosters_program_year_filter_is_active($selected_program_year);
    $selected_type = isset($_GET['type']) ? sanitize_text_field($_GET['type']) : '';
    $selected_venue = isset($_GET['venue']) ? sanitize_text_field($_GET['venue']) : '';
    $selected_camp_terms = isset($_GET['camp_terms']) ? sanitize_text_field($_GET['camp_terms']) : '';
    $selected_course_day = isset($_GET['course_day']) ? sanitize_text_field($_GET['course_day']) : '';
    $selected_age_group = isset($_GET['age_group']) ? sanitize_text_field($_GET['age_group']) : '';
    $selected_city = isset($_GET['city']) ? sanitize_text_field($_GET['city']) : '';

    $service = intersoccer_oop_get_roster_listing_service();
    $result = $service->getGirlsOnlyListings(
        [
            'season' => $selected_season,
            'program_year' => $selected_program_year,
            'type' => $selected_type,
            'venue' => $selected_venue,
            'camp_terms' => $selected_camp_terms,
            'course_day' => $selected_course_day,
            'age_group' => $selected_age_group,
            'city' => $selected_city,
            'status' => $status_filter,
        ],
        [
            'is_coach' => $is_coach,
            'accessible_venues' => $coach_accessible_venues,
        ]
    );

    $query_time = $result['query_time'];
    $grouped_camps = $result['grouped_camps'];
    $grouped_courses = $result['grouped_courses'];
    $all_seasons = $result['filters']['seasons'];
    $all_program_years = isset($result['filters']['program_years']) ? (array) $result['filters']['program_years'] : [];
    $all_venues = $result['filters']['venues'];
    $all_camp_terms = $result['filters']['camp_terms'];
    $all_course_days = $result['filters']['course_days'];
    $all_age_groups = $result['filters']['age_groups'];
    $all_cities = $result['filters']['cities'];

    if (defined('WP_DEBUG') && WP_DEBUG) {
        error_log(sprintf(
            'InterSoccer OOP: Girls Only aggregation time %.4f seconds (camps seasons %d, course seasons %d)',
            $query_time,
            count($grouped_camps),
            count($grouped_courses)
        ));
    }

    $girls_group_total = count($result['all_groups']);
    $girls_group_shown = count($result['display_groups']);
    $girls_active_filter_labels = [];
    if ($selected_season !== '') {
        $girls_active_filter_labels[] = sprintf(
            __('Season: %s', 'intersoccer-reports-rosters'),
            intersoccer_normalize_season_for_display($selected_season)
        );
    }
    $program_year_label = intersoccer_rosters_program_year_active_filter_label($selected_program_year);
    if ($program_year_label !== '') {
        $girls_active_filter_labels[] = $program_year_label;
    }
    if ($selected_type !== '') {
        $type_label = $selected_type === 'courses'
            ? __('Courses Only', 'intersoccer-reports-rosters')
            : __('Camps Only', 'intersoccer-reports-rosters');
        $girls_active_filter_labels[] = sprintf(__('Type: %s', 'intersoccer-reports-rosters'), $type_label);
    }
    if ($selected_venue !== '') {
        $gvn = function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($selected_venue, 'pa_intersoccer-venues') : $selected_venue;
        $girls_active_filter_labels[] = sprintf(__('Venue: %s', 'intersoccer-reports-rosters'), $gvn);
    }
    if ($selected_camp_terms !== '') {
        $gtn = function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($selected_camp_terms, 'pa_camp-terms') : $selected_camp_terms;
        $girls_active_filter_labels[] = sprintf(__('Camp term: %s', 'intersoccer-reports-rosters'), $gtn);
    }
    if ($selected_course_day !== '') {
        $girls_active_filter_labels[] = sprintf(__('Course day: %s', 'intersoccer-reports-rosters'), ucfirst($selected_course_day));
    }
    if ($selected_age_group !== '') {
        $gag = function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($selected_age_group, 'pa_age-group') : $selected_age_group;
        $girls_active_filter_labels[] = sprintf(__('Age group: %s', 'intersoccer-reports-rosters'), $gag);
    }
    if ($selected_city !== '') {
        $girls_active_filter_labels[] = sprintf(__('City: %s', 'intersoccer-reports-rosters'), $selected_city);
    }
    if ($status_filter !== '') {
        $girls_active_filter_labels[] = sprintf(
            __('Status: %s', 'intersoccer-reports-rosters'),
            intersoccer_rosters_admin_status_filter_label($status_filter)
        );
    }

    // Render the page
    ?>
    <div class="wrap intersoccer-rosters-page">
        <div class="roster-header">
            <h1><?php echo esc_html($unified ? __('Rosters', 'intersoccer-reports-rosters') : __('Girls Only Events', 'intersoccer-reports-rosters')); ?></h1>
        </div>
        <?php intersoccer_rosters_admin_narrowing_notice($page_slug, $girls_group_shown, $girls_group_total, $girls_active_filter_labels); ?>

        <div class="export-buttons">
            <form method="post" action="<?php echo esc_url(admin_url('admin-ajax.php')); ?>" target="_blank">
                <input type="hidden" name="action" value="intersoccer_export_all_rosters">
                <input type="hidden" name="export_type" value="girls_only">
                <input type="hidden" name="nonce" value="<?php echo esc_attr(wp_create_nonce('intersoccer_reports_rosters_nonce')); ?>">
                <?php
                if (function_exists('intersoccer_rosters_print_export_filter_hidden_fields')) {
                    intersoccer_rosters_print_export_filter_hidden_fields([
                        'season' => $selected_season,
                        'program_year' => $selected_program_year,
                        'type' => $selected_type,
                        'venue' => $selected_venue,
                        'camp_terms' => $selected_camp_terms,
                        'course_day' => $selected_course_day,
                        'age_group' => $selected_age_group,
                        'city' => $selected_city,
                        'status' => $status_filter,
                    ]);
                }
                ?>
                <input type="submit" name="export_girls_only" class="button button-primary" 
                    value="<?php _e('Export Girls Only', 'intersoccer-reports-rosters'); ?>">
            </form>
        </div>

        <div class="roster-filters">
            <form method="get" class="filter-form">
                <input type="hidden" name="page" value="<?php echo esc_attr($page_slug); ?>">
                <?php
                if ($unified) {
                    intersoccer_rosters_admin_print_activity_type_filter($activity_type);
                }
                ?>
                <div class="filter-group">
            <label>Season</label>
            <select name="season" onchange="this.form.submit()">
                <option value="">All Seasons</option>
                <?php foreach ($all_seasons as $season): ?>
                    <option value="<?php echo esc_attr($season); ?>" <?php selected($selected_season, $season); ?>>
                        <?php echo esc_html(intersoccer_normalize_season_for_display($season)); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php intersoccer_rosters_admin_print_program_year_filter($selected_program_year, $all_program_years); ?>
        <div class="filter-group">
            <label>Type</label>
            <select name="type" onchange="this.form.submit()">
                <option value="">All Types</option>
                <option value="camps" <?php selected($selected_type, 'camps'); ?>>Camps Only</option>
                <option value="courses" <?php selected($selected_type, 'courses'); ?>>Courses Only</option>
            </select>
        </div>
        <div class="filter-group">
            <label>Venue</label>
            <select name="venue" onchange="this.form.submit()">
                <option value="">All Venues</option>
                <?php foreach ($all_venues as $venue): ?>
                    <option value="<?php echo esc_attr($venue); ?>" <?php selected($selected_venue, $venue); ?>>
                        <?php echo esc_html(function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($venue, 'pa_intersoccer-venues') : $venue); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php if (!empty($all_camp_terms)): ?>
        <div class="filter-group">
            <label>Camp Term</label>
            <select name="camp_terms" onchange="this.form.submit()">
                <option value="">All Camp Terms</option>
                <?php foreach ($all_camp_terms as $camp_term): ?>
                    <option value="<?php echo esc_attr($camp_term); ?>" <?php selected($selected_camp_terms, $camp_term); ?>>
                        <?php echo esc_html(function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($camp_term, 'pa_camp-terms') : $camp_term); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <?php if (!empty($all_course_days)): ?>
        <div class="filter-group">
            <label>Course Day</label>
            <select name="course_day" onchange="this.form.submit()">
                <option value="">All Days</option>
                <?php foreach ($all_course_days as $course_day): ?>
                    <option value="<?php echo esc_attr($course_day); ?>" <?php selected($selected_course_day, $course_day); ?>>
                        <?php echo esc_html(ucfirst($course_day)); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <div class="filter-group">
            <label>Age Group</label>
            <select name="age_group" onchange="this.form.submit()">
                <option value="">All Age Groups</option>
                <?php foreach ($all_age_groups as $age_group): ?>
                    <option value="<?php echo esc_attr($age_group); ?>" <?php selected($selected_age_group, $age_group); ?>>
                        <?php echo esc_html(function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($age_group, 'pa_age-group') : $age_group); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="filter-group">
            <label>City</label>
            <select name="city" onchange="this.form.submit()">
                <option value="">All Cities</option>
                <?php foreach ($all_cities as $city): ?>
                    <option value="<?php echo esc_attr($city); ?>" <?php selected($selected_city, $city); ?>>
                        <?php echo esc_html($city); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="filter-group">
            <label>Status</label>
            <select name="status" onchange="this.form.submit()">
                <option value="">Active Only</option>
                <option value="closed" <?php selected($status_filter, 'closed'); ?>>Closed Only</option>
                <option value="all" <?php selected($status_filter, 'all'); ?>>All</option>
            </select>
        </div>
        <?php if ($selected_season || $selected_type || $selected_venue || $selected_camp_terms || $selected_course_day || $selected_age_group || $selected_city || $status_filter || $program_year_filter_active): ?>
                <div class="filter-group">
                    <a href="<?php echo esc_url(function_exists('intersoccer_rosters_clear_filters_url') ? intersoccer_rosters_clear_filters_url($page_slug, $unified ? ['activity_type' => $activity_type] : []) : admin_url('admin.php?page=' . rawurlencode($page_slug) . '&clear_isrr_filters=1')); ?>" class="button button-secondary">
                        Clear Filters
                    </a>
                </div>
                <?php endif; ?>
            </form>
        </div>

        <!-- Bulk Actions Bar -->
        <div class="bulk-actions-bar" id="bulk-actions-bar">
            <span class="selected-count" id="selected-count">0 selected</span>
            <button type="button" class="button button-primary" id="bulk-close-btn">
                <?php _e('Close Selected Rosters', 'intersoccer-reports-rosters'); ?>
            </button>
            <button type="button" class="button button-secondary" id="bulk-reopen-btn">
                <?php _e('Reopen Selected Rosters', 'intersoccer-reports-rosters'); ?>
            </button>
            <button type="button" class="button button-secondary" id="clear-selection-btn">
                <?php _e('Clear Selection', 'intersoccer-reports-rosters'); ?>
            </button>
        </div>

        <div class="sports-rosters">
            <?php if (empty($grouped_camps) && empty($grouped_courses)): ?>
                <?php
                $has_active_filters = $selected_season || $selected_type || $selected_venue || $selected_camp_terms || $selected_course_day || $selected_age_group || $selected_city || $status_filter || $program_year_filter_active;
                $clear_filters_url_go = function_exists('intersoccer_rosters_clear_filters_url')
                    ? intersoccer_rosters_clear_filters_url($page_slug, $unified ? ['activity_type' => $activity_type] : [])
                    : admin_url('admin.php?page=' . rawurlencode($page_slug) . '&clear_isrr_filters=1');
                if ($has_active_filters) {
                    intersoccer_render_empty_state([
                        'title'        => __('No girls only events match these filters', 'intersoccer-reports-rosters'),
                        'message'      => __('Try adjusting your filters or clear them to see all events.', 'intersoccer-reports-rosters'),
                        'icon'         => 'dashicons-groups',
                        'variant'      => 'no-results',
                        'action_label' => __('Clear Filters', 'intersoccer-reports-rosters'),
                        'action_url'   => $clear_filters_url_go,
                    ]);
                } else {
                    intersoccer_render_empty_state([
                        'title'        => __('No girls only events found', 'intersoccer-reports-rosters'),
                        'message'      => __('No roster rows are listed for this view yet.', 'intersoccer-reports-rosters'),
                        'icon'         => 'dashicons-groups',
                        'variant'      => 'empty',
                    ]);
                }
                ?>
            <?php else: ?>
                
                <!-- Camps Section -->
                <?php if (!empty($grouped_camps)): ?>
                    <?php foreach ($grouped_camps as $season => $camps): ?>
                        <div class="roster-season">
                            <div class="season-header">
                                <h2 class="season-title">
                                    <?php echo esc_html(intersoccer_normalize_season_for_display($season) . ' - Girls Only Camps'); ?>
                                </h2>
                                <div class="season-stats">
                                    <?php 
                                    $camp_total = array_sum(array_column($camps, 'total_players'));
                                    $camp_count = count($camps);
                                    ?>
                                    <span class="stat-item">
                                        <?php echo $camp_total; ?> <?php _e('players', 'intersoccer-reports-rosters'); ?>
                                    </span>
                                    <span class="stat-item">
                                        <?php echo $camp_count; ?> <?php _e('camps', 'intersoccer-reports-rosters'); ?>
                                    </span>
                                </div>
                            </div>
                            <div class="camps-grid">
                                <?php foreach ($camps as $camp): ?>
                                    <div class="camp-card">
                                        <div class="camp-header">
                                            <h3 class="camp-venue">
                                                📍 <?php echo esc_html(function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($camp['venue'], 'pa_intersoccer-venues') : ($camp['venue'] ?: 'Unknown Venue')); ?>
                                            </h3>
                                        </div>
                                        <div class="camp-details">
                                            <div class="detail-row">
                                            <span class="detail-label">📅 Camp Term</span>
                                            <span class="detail-value"><?php echo esc_html(function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($camp['camp_terms'], 'pa_camp-terms') : ($camp['camp_terms'] ?: 'TBD')); ?></span>
                                        </div>
                                            <div class="detail-row">
                                                <span class="detail-label">👶 Age Group</span>
                                                <span class="detail-value"><?php echo esc_html(function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($camp['age_group'], 'pa_age-group') : $camp['age_group']); ?></span>
                                            </div>
                                             <div class="detail-row">
                                                <span class="detail-label">🌆 City</span>
                                                <span class="detail-value"><?php echo esc_html(function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($camp['city'], 'pa_city') : ($camp['city'] ?: 'N/A')); ?></span>
                                            </div>
                                            <?php if ($camp['times']): ?>
                                            <div class="detail-row">
                                                <span class="detail-label">⏰ Times</span>
                                                <span class="detail-value"><?php echo esc_html($camp['times']); ?></span>
                                            </div>
                                            <?php endif; ?>
                                        </div>
                                        <div class="camp-footer">
                                            <div class="player-count">
                                                <span class="count-number <?php echo intersoccer_get_count_class($camp['total_players']); ?>"><?php echo esc_html($camp['total_players']); ?></span>
                                                <span class="count-label"><?php _e('players', 'intersoccer-reports-rosters'); ?></span>
                                            </div>
                                            <div class="camp-actions">
                                                <?php
                                                $view_url = function_exists('intersoccer_get_roster_details_url_for_listing_group')
                                                    ? intersoccer_get_roster_details_url_for_listing_group($camp, 'girls-only')
                                                    : '';
                                                if ($view_url !== '') {
                                                    $view_url = add_query_arg('girls_only', '1', $view_url);
                                                } else {
                                                    $view_params = [
                                                        'page' => 'intersoccer-roster-details',
                                                        'from' => 'girls-only',
                                                        'event_signature' => $camp['event_signature'] ?? '',
                                                        'girls_only' => '1',
                                                    ];
                                                    $view_url = add_query_arg($view_params, admin_url('admin.php'));
                                                }
                                                ?>
                                                <a href="<?php echo esc_url($view_url); ?>" class="button-roster-view">
                                                    View Roster
                                                </a>
                                                <?php if (!empty($camp['event_signature'])): ?>
                                                    <?php $is_closed = !empty($camp['event_completed']); ?>
                                                    <?php
                                                            $girls_action_url = wp_nonce_url(
                                                                add_query_arg(
                                                                    array_filter([
                                                                        'page' => $page_slug,
                                                                        'activity_type' => $unified ? $activity_type : null,
                                                                        'girls_roster_action' => $is_closed ? 'reopen' : 'close',
                                                                        'event_signature' => $camp['event_signature'],
                                                                        'status' => $status_filter,
                                                                    ]),
                                                                    admin_url('admin.php')
                                                                ),
                                                                'intersoccer_girls_roster_action_' . $camp['event_signature']
                                                            );
                                                    ?>
                                                    <?php if ($is_closed): ?>
                                                        <a href="<?php echo esc_url($girls_action_url); ?>" class="reopen-roster-btn girls-only-reopen-btn"
                                                                data-event-signature="<?php echo esc_attr($camp['event_signature']); ?>">
                                                            Reopen
                                                        </a>
                                                    <?php else: ?>
                                                        <a href="<?php echo esc_url($girls_action_url); ?>" class="close-roster-btn girls-only-close-btn"
                                                                data-event-signature="<?php echo esc_attr($camp['event_signature']); ?>">
                                                            Close Out
                                                        </a>
                                                    <?php endif; ?>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>

                <!-- Courses Section -->
                <?php if (!empty($grouped_courses)): ?>
                    <?php foreach ($grouped_courses as $season => $day_groups): ?>
                        <div class="roster-season">
                            <div class="season-header">
                                <h2 class="season-title">
                                    <?php echo esc_html(intersoccer_normalize_season_for_display($season) . ' - Girls Only Courses'); ?>
                                </h2>
                                <div class="season-stats">
                                    <?php 
                                    $course_total = 0;
                                    $course_count = 0;
                                    foreach ($day_groups as $day => $courses) {
                                        $course_total += array_sum(array_column($courses, 'total_players'));
                                        $course_count += count($courses);
                                    }
                                    ?>
                                    <span class="stat-item">
                                        <?php echo $course_total; ?> <?php _e('players', 'intersoccer-reports-rosters'); ?>
                                    </span>
                                    <span class="stat-item">
                                        <?php echo $course_count; ?> <?php _e('courses', 'intersoccer-reports-rosters'); ?>
                                    </span>
                                </div>
                            </div>
                            <?php foreach ($day_groups as $day => $courses): ?>
                                <?php if (!empty($courses)): ?>
                                    <div class="day-group">
                                        <h3><?php echo esc_html(ucfirst($day)); ?></h3>
                                    </div>
                                    <div class="courses-grid">
                                        <?php foreach ($courses as $course): ?>
                                            <div class="course-card">
                                                <div class="course-header">
                                                    <h3 class="course-venue">
                                                        📍 <?php echo esc_html(function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($course['venue'], 'pa_intersoccer-venues') : ($course['venue'] ?: 'Unknown Venue')); ?>
                                                    </h3>
                                                </div>
                                                <div class="course-details">
                                                    <div class="detail-row">
                                                        <span class="detail-label">👶 Age Group</span>
                                                        <span class="detail-value"><?php echo esc_html(function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($course['age_group'], 'pa_age-group') : $course['age_group']); ?></span>
                                                    </div>
                                                    <div class="detail-row">
                                                        <span class="detail-label">⏰ Times</span>
                                                        <span class="detail-value"><?php echo esc_html($course['times'] ?: 'TBD'); ?></span>
                                                    </div>
                                                    <div class="detail-row">
                                                        <span class="detail-label">📅 Duration</span>
                                                        <span class="detail-value">
                                                            <?php 
                                                            if ($course['start_date'] && $course['start_date'] !== '1970-01-01' && 
                                                                $course['end_date'] && $course['end_date'] !== '1970-01-01') {
                                                                echo esc_html(date_i18n('M j', strtotime($course['start_date'])) . ' - ' . date_i18n('M j, Y', strtotime($course['end_date'])));
                                                            } else {
                                                                echo 'TBD';
                                                            }
                                                            ?>
                                                        </span>
                                                    </div>
                                                    <div class="detail-row">
                                                        <span class="detail-label">🌆 City</span>
                                                        <span class="detail-value"><?php echo esc_html(function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($course['city'], 'pa_city') : ($course['city'] ?: 'N/A')); ?></span>
                                                    </div>
                                                </div>
                                                <div class="course-footer">
                                                    <div class="player-count">
                                                        <span class="count-number <?php echo intersoccer_get_count_class($course['total_players']); ?>"><?php echo esc_html($course['total_players']); ?></span>
                                                        <span class="count-label"><?php _e('players', 'intersoccer-reports-rosters'); ?></span>
                                                    </div>
                                                    <div class="course-actions">
                                                        <?php
                                                        $view_url = function_exists('intersoccer_get_roster_details_url_for_listing_group')
                                                            ? intersoccer_get_roster_details_url_for_listing_group($course, 'girls-only')
                                                            : '';
                                                        if ($view_url !== '') {
                                                            $view_url = add_query_arg('girls_only', '1', $view_url);
                                                        } else {
                                                            $view_params = [
                                                                'page' => 'intersoccer-roster-details',
                                                                'from' => 'girls-only',
                                                                'event_signature' => $course['event_signature'] ?? '',
                                                                'girls_only' => '1',
                                                            ];
                                                            $view_url = add_query_arg($view_params, admin_url('admin.php'));
                                                        }
                                                        ?>
                                                        <a href="<?php echo esc_url($view_url); ?>" class="button-roster-view">
                                                            <?php _e('View Roster', 'intersoccer-reports-rosters'); ?>
                                                        </a>
                                                        <?php if (!empty($course['event_signature'])): ?>
                                                            <?php $is_closed = !empty($course['event_completed']); ?>
                                                            <?php
                                                            $girls_action_url = wp_nonce_url(
                                                                add_query_arg(
                                                                    array_filter([
                                                                        'page' => $page_slug,
                                                                        'activity_type' => $unified ? $activity_type : null,
                                                                        'girls_roster_action' => $is_closed ? 'reopen' : 'close',
                                                                        'event_signature' => $course['event_signature'],
                                                                        'status' => $status_filter,
                                                                    ]),
                                                                    admin_url('admin.php')
                                                                ),
                                                                'intersoccer_girls_roster_action_' . $course['event_signature']
                                                            );
                                                            ?>
                                                            <?php if ($is_closed): ?>
                                                                <a href="<?php echo esc_url($girls_action_url); ?>" class="reopen-roster-btn girls-only-reopen-btn"
                                                                        data-event-signature="<?php echo esc_attr($course['event_signature']); ?>">
                                                                    Reopen
                                                                </a>
                                                            <?php else: ?>
                                                                <a href="<?php echo esc_url($girls_action_url); ?>" class="close-roster-btn girls-only-close-btn"
                                                                        data-event-signature="<?php echo esc_attr($course['event_signature']); ?>">
                                                                    Close Out
                                                                </a>
                                                            <?php endif; ?>
                                                        <?php endif; ?>
                                                    </div>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
    <?php
}

/**
 * Render Tournament rosters page
 */
function intersoccer_render_tournaments_page() {
    if (!intersoccer_user_can_view_roster_admin()) {
        wp_die(__('Permission denied.', 'intersoccer-reports-rosters'));
    }

    $unified = intersoccer_rosters_is_unified_page();
    $page_slug = intersoccer_rosters_list_page_slug('intersoccer-tournaments');
    $activity_type = $unified ? intersoccer_rosters_admin_activity_type_from_request() : 'tournaments';

    if (function_exists('intersoccer_rosters_bootstrap_saved_list_filters')) {
        $filter_keys = ['season', 'venue', 'age_group', 'city', 'times', 'program_year'];
        if ($unified) {
            $filter_keys[] = 'activity_type';
            intersoccer_rosters_bootstrap_saved_list_filters('rosters_tournaments', $filter_keys, false);
        } else {
            intersoccer_rosters_bootstrap_saved_list_filters('tournaments', $filter_keys, false);
        }
    }

    $current_user = wp_get_current_user();
    $is_coach = in_array('coach', $current_user->roles);
    $coach_accessible_venues = [];

    if ($is_coach) {
        if (!class_exists('InterSoccer_Admin_Coach_Assignments')) {
            $crs_coach = WP_PLUGIN_DIR . '/customer-referral-system/includes/class-admin-coach-assignments.php';
            if (file_exists($crs_coach)) {
                require_once $crs_coach;
            }
        }
        if (class_exists('InterSoccer_Admin_Coach_Assignments')) {
            $coach_accessible_venues = InterSoccer_Admin_Coach_Assignments::get_coach_accessible_venues($current_user->ID);
        }
    }

    $selected_season = isset($_GET['season']) ? sanitize_text_field($_GET['season']) : '';
    $selected_program_year = isset($_GET['program_year']) ? sanitize_text_field($_GET['program_year']) : '';
    $program_year_filter_active = intersoccer_rosters_program_year_filter_is_active($selected_program_year);
    $selected_venue = isset($_GET['venue']) ? sanitize_text_field($_GET['venue']) : '';
    $selected_age_group = isset($_GET['age_group']) ? sanitize_text_field($_GET['age_group']) : '';
    $selected_city = isset($_GET['city']) ? sanitize_text_field($_GET['city']) : '';
    $selected_time = isset($_GET['times']) ? sanitize_text_field($_GET['times']) : '';

    $result = intersoccer_oop_get_tournament_listings(
        [
            'season' => $selected_season,
            'program_year' => $selected_program_year,
            'venue' => $selected_venue,
            'age_group' => $selected_age_group,
            'city' => $selected_city,
            'times' => $selected_time,
        ],
        [
            'is_coach' => $is_coach,
            'accessible_venues' => $coach_accessible_venues,
        ]
    );

    $query_time = $result['query_time'];
    $grouped = $result['grouped'];
    $all_seasons = $result['filters']['seasons'];
    $all_program_years = isset($result['filters']['program_years']) ? (array) $result['filters']['program_years'] : [];
    $all_venues = $result['filters']['venues'];
    $all_age_groups = $result['filters']['age_groups'];
    $all_cities = $result['filters']['cities'];
    $all_times = $result['filters']['times'];

    if (defined('WP_DEBUG') && WP_DEBUG) {
        error_log(sprintf('InterSoccer OOP: Tournament aggregation time %.4f seconds', $query_time));
    }

    $tournament_group_total = count($result['all_groups']);
    $tournament_group_shown = count($result['display_groups']);
    $tournament_active_filter_labels = [];
    if ($selected_season !== '') {
        $tournament_active_filter_labels[] = sprintf(
            __('Season: %s', 'intersoccer-reports-rosters'),
            intersoccer_normalize_season_for_display($selected_season)
        );
    }
    $program_year_label = intersoccer_rosters_program_year_active_filter_label($selected_program_year);
    if ($program_year_label !== '') {
        $tournament_active_filter_labels[] = $program_year_label;
    }
    if ($selected_venue !== '') {
        $tvn = function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($selected_venue, 'pa_intersoccer-venues') : $selected_venue;
        $tournament_active_filter_labels[] = sprintf(__('Venue: %s', 'intersoccer-reports-rosters'), $tvn);
    }
    if ($selected_age_group !== '') {
        $tag = function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($selected_age_group, 'pa_age-group') : $selected_age_group;
        $tournament_active_filter_labels[] = sprintf(__('Age group: %s', 'intersoccer-reports-rosters'), $tag);
    }
    if ($selected_time !== '') {
        $tournament_active_filter_labels[] = sprintf(__('Time: %s', 'intersoccer-reports-rosters'), $selected_time);
    }
    if ($selected_city !== '') {
        $tournament_active_filter_labels[] = sprintf(__('City: %s', 'intersoccer-reports-rosters'), $selected_city);
    }

    $clear_filters_url = function_exists('intersoccer_rosters_clear_filters_url')
        ? intersoccer_rosters_clear_filters_url($page_slug, $unified ? ['activity_type' => $activity_type] : [])
        : admin_url('admin.php?page=' . rawurlencode($page_slug) . '&clear_isrr_filters=1');

    ?>
    <div class="wrap intersoccer-rosters-page">
        <div class="roster-header">
            <h1>🏆 <?php echo esc_html($unified ? __('Rosters', 'intersoccer-reports-rosters') : __('Tournaments', 'intersoccer-reports-rosters')); ?></h1>
        </div>
        <?php intersoccer_rosters_admin_narrowing_notice($page_slug, $tournament_group_shown, $tournament_group_total, $tournament_active_filter_labels); ?>

        <div class="export-buttons">
            <form method="post" action="<?php echo esc_url(admin_url('admin-ajax.php')); ?>" target="_blank">
                <input type="hidden" name="action" value="intersoccer_export_all_rosters">
                <input type="hidden" name="export_type" value="tournaments">
                <input type="hidden" name="nonce" value="<?php echo esc_attr(wp_create_nonce('intersoccer_reports_rosters_nonce')); ?>">
                <?php
                if (function_exists('intersoccer_rosters_print_export_filter_hidden_fields')) {
                    intersoccer_rosters_print_export_filter_hidden_fields([
                        'season' => $selected_season,
                        'program_year' => $selected_program_year,
                        'venue' => $selected_venue,
                        'age_group' => $selected_age_group,
                        'city' => $selected_city,
                        'times' => $selected_time,
                    ]);
                }
                ?>
                <input type="submit" name="export_tournaments" class="button button-primary" value="<?php echo esc_attr__('↓ Export Tournaments (CSV)', 'intersoccer-reports-rosters'); ?>">
            </form>
        </div>

        <div class="roster-filters">
            <form method="get" class="filter-form">
                <input type="hidden" name="page" value="<?php echo esc_attr($page_slug); ?>">
                <?php
                if ($unified) {
                    intersoccer_rosters_admin_print_activity_type_filter($activity_type);
                }
                ?>
                <div class="filter-group">
                    <label><?php _e('Season', 'intersoccer-reports-rosters'); ?></label>
                    <select name="season" onchange="this.form.submit()">
                        <option value=""><?php _e('All Seasons', 'intersoccer-reports-rosters'); ?></option>
                        <?php foreach ($all_seasons as $season): ?>
                            <option value="<?php echo esc_attr($season); ?>" <?php selected($selected_season, $season); ?>>
                                <?php echo esc_html(intersoccer_normalize_season_for_display($season)); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php intersoccer_rosters_admin_print_program_year_filter($selected_program_year, $all_program_years); ?>
                <div class="filter-group">
                    <label><?php _e('Venue', 'intersoccer-reports-rosters'); ?></label>
                    <select name="venue" onchange="this.form.submit()">
                        <option value=""><?php _e('All Venues', 'intersoccer-reports-rosters'); ?></option>
                        <?php foreach ($all_venues as $venue): ?>
                            <option value="<?php echo esc_attr($venue); ?>" <?php selected($selected_venue, $venue); ?>>
                                <?php echo esc_html(function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($venue, 'pa_intersoccer-venues') : $venue); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-group">
                    <label><?php _e('Age Group', 'intersoccer-reports-rosters'); ?></label>
                    <select name="age_group" onchange="this.form.submit()">
                        <option value=""><?php _e('All Age Groups', 'intersoccer-reports-rosters'); ?></option>
                        <?php foreach ($all_age_groups as $age_group): ?>
                            <option value="<?php echo esc_attr($age_group); ?>" <?php selected($selected_age_group, $age_group); ?>>
                                <?php echo esc_html(function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($age_group, 'pa_age-group') : $age_group); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-group">
                    <label><?php _e('Time', 'intersoccer-reports-rosters'); ?></label>
                    <select name="times" onchange="this.form.submit()">
                        <option value=""><?php _e('All Times', 'intersoccer-reports-rosters'); ?></option>
                        <?php foreach ($all_times as $time): ?>
                            <option value="<?php echo esc_attr($time); ?>" <?php selected($selected_time, $time); ?>>
                                <?php echo esc_html($time); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-group">
                    <label><?php _e('City', 'intersoccer-reports-rosters'); ?></label>
                    <select name="city" onchange="this.form.submit()">
                        <option value=""><?php _e('All Cities', 'intersoccer-reports-rosters'); ?></option>
                        <?php foreach ($all_cities as $city): ?>
                            <option value="<?php echo esc_attr($city); ?>" <?php selected($selected_city, $city); ?>>
                                <?php echo esc_html($city); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php if ($selected_season || $selected_venue || $selected_age_group || $selected_city || $selected_time || $program_year_filter_active): ?>
                    <div class="filter-group">
                        <a href="<?php echo esc_url($clear_filters_url); ?>" class="button button-secondary">
                            ↻ <?php _e('Clear Filters', 'intersoccer-reports-rosters'); ?>
                        </a>
                    </div>
                <?php endif; ?>
            </form>
        </div>

        <div class="sports-rosters">
            <?php if (empty($grouped)): ?>
                <?php
                $has_active_filters = $selected_season || $selected_venue || $selected_age_group || $selected_city || $selected_time || $program_year_filter_active;
                if ($has_active_filters) {
                    intersoccer_render_empty_state([
                        'title'        => __('No tournaments match these filters', 'intersoccer-reports-rosters'),
                        'message'      => __('Try adjusting your filters or clear them to see all tournaments.', 'intersoccer-reports-rosters'),
                        'icon'         => 'dashicons-awards',
                        'variant'      => 'no-results',
                        'action_label' => __('Clear Filters', 'intersoccer-reports-rosters'),
                        'action_url'   => $clear_filters_url,
                    ]);
                } else {
                    intersoccer_render_empty_state([
                        'title'        => __('No tournaments found', 'intersoccer-reports-rosters'),
                        'message'      => __('No roster rows are listed for this view yet.', 'intersoccer-reports-rosters'),
                        'icon'         => 'dashicons-awards',
                        'variant'      => 'empty',
                    ]);
                }
                ?>
            <?php else: ?>
                <?php foreach ($grouped as $season => $events): ?>
                    <div class="roster-season">
                        <div class="season-header">
                            <h2 class="season-title">
                                <?php echo esc_html(intersoccer_normalize_season_for_display($season) . ' - ' . __('Tournaments', 'intersoccer-reports-rosters')); ?>
                            </h2>
                            <div class="season-stats">
                                <?php 
                                $player_total = array_sum(array_column($events, 'total_players'));
                                $event_count = count($events);
                                ?>
                                <span class="stat-item">
                                    <?php echo esc_html($player_total); ?> <?php _e('players', 'intersoccer-reports-rosters'); ?>
                                </span>
                                <span class="stat-item">
                                    <?php echo esc_html($event_count); ?> <?php _e('events', 'intersoccer-reports-rosters'); ?>
                                </span>
                            </div>
                        </div>
                        <div class="camps-grid">
                            <?php foreach ($events as $tournament): ?>
                                <div class="camp-card">
                                    <div class="camp-header">
                                        <h3 class="camp-venue">
                                            🏟️ <?php 
                                            // Ensure product name is in English for display
                                            $display_product_name = function_exists('intersoccer_get_english_product_name') 
                                                ? intersoccer_get_english_product_name($tournament['product_name'] ?? '', $tournament['product_id'] ?? 0)
                                                : ($tournament['product_name'] ?: __('Tournament', 'intersoccer-reports-rosters'));
                                            echo esc_html($display_product_name); 
                                            ?>
                                        </h3>
                                    </div>
                                    <div class="camp-details">
                                        <div class="detail-row">
                                            <span class="detail-label">📍 <?php _e('Venue', 'intersoccer-reports-rosters'); ?></span>
                                            <span class="detail-value"><?php echo esc_html(function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($tournament['venue'], 'pa_intersoccer-venues') : ($tournament['venue'] ?: 'N/A')); ?></span>
                                        </div>
                                        <div class="detail-row">
                                            <span class="detail-label">👶 <?php _e('Age Group', 'intersoccer-reports-rosters'); ?></span>
                                            <span class="detail-value"><?php echo esc_html(function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($tournament['age_group'], 'pa_age-group') : $tournament['age_group']); ?></span>
                                        </div>
                                        <div class="detail-row">
                                            <span class="detail-label">⏰ <?php _e('Time', 'intersoccer-reports-rosters'); ?></span>
                                            <span class="detail-value"><?php echo esc_html($tournament['times'] ?: 'TBD'); ?></span>
                                        </div>
                                        <div class="detail-row">
                                            <span class="detail-label">📅 <?php _e('Date', 'intersoccer-reports-rosters'); ?></span>
                                            <span class="detail-value">
                                                <?php
                                                $tournament_date_label = function_exists('intersoccer_roster_format_date_range_or_tbd')
                                                    ? intersoccer_roster_format_date_range_or_tbd(
                                                        $tournament['corrected_start_date'] ?? null,
                                                        $tournament['corrected_end_date'] ?? null,
                                                        true
                                                    )
                                                    : 'TBD';
                                                if ($tournament_date_label === 'TBD') {
                                                    echo esc_html__('TBD', 'intersoccer-reports-rosters');
                                                } else {
                                                    echo esc_html($tournament_date_label);
                                                }
                                                ?>
                                            </span>
                                        </div>
                                        <div class="detail-row">
                                            <span class="detail-label">🌆 <?php _e('City', 'intersoccer-reports-rosters'); ?></span>
                                            <span class="detail-value"><?php echo esc_html(function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($tournament['city'], 'pa_city') : ($tournament['city'] ?: 'N/A')); ?></span>
                                        </div>
                                    </div>
                                    <div class="camp-footer">
                                        <div class="player-count">
                                            <span class="count-number <?php echo intersoccer_get_count_class($tournament['total_players']); ?>"><?php echo esc_html($tournament['total_players']); ?></span>
                                            <span class="count-label"><?php _e('players', 'intersoccer-reports-rosters'); ?></span>
                                        </div>
                                        <div class="camp-actions">
                                            <?php
                                            $view_url = admin_url('admin.php?page=intersoccer-roster-details&from=tournaments&event_signature=' . urlencode($tournament['event_signature']));
                                            ?>
                                            <a href="<?php echo esc_url($view_url); ?>" class="button-roster-view">
                                                <?php _e('View Roster', 'intersoccer-reports-rosters'); ?>
                                            </a>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
    <?php
}

/**
 * Alternative helper function to get course day from order item metadata
 */
function intersoccer_get_course_day_from_order_item($order_item_id) {
    global $wpdb;
    
    if (empty($order_item_id)) {
        return null;
    }
    
    $order_itemmeta_table = $wpdb->prefix . 'woocommerce_order_itemmeta';
    
    // Try multiple possible metadata key variations
    $possible_keys = [
        'Course Day',
        'course_day',
        'pa_course-day',
        'Course_Day',
        'courseDay',
        '_course_day'
    ];
    
    foreach ($possible_keys as $meta_key) {
        $course_day = $wpdb->get_var($wpdb->prepare(
            "SELECT meta_value FROM $order_itemmeta_table 
             WHERE order_item_id = %d AND meta_key = %s 
             AND meta_value IS NOT NULL AND meta_value != ''
             LIMIT  1",
            $order_item_id,
            $meta_key
        ));
        
        if (!empty($course_day)) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log("InterSoccer: Retrieved course_day '$course_day' using meta_key '$meta_key'");
            }
            return $course_day;
        }
    }
    
    // Log all available metadata if we can't find course_day
    $all_meta = $wpdb->get_results($wpdb->prepare(
       
        "SELECT meta_key, meta_value FROM $order_itemmeta_table 
         WHERE order_item_id = %d AND meta_value IS NOT NULL AND meta_value != ''",
        $order_item_id
    ), ARRAY_A);
    
    if (defined('WP_DEBUG') && WP_DEBUG) {
        $meta_key_names = array_column($all_meta, 'meta_key');
        error_log('InterSoccer: Could not find course_day. Meta keys present: ' . implode(', ', $meta_key_names));
    }
    
    return null;
}

/**
 * Render Other Events page with improved formatting
 */
function intersoccer_render_other_events_page() {
    if (!intersoccer_user_can_view_roster_admin()) {
        wp_die(__('Permission denied.', 'intersoccer-reports-rosters'));
    }

    if (function_exists('intersoccer_rosters_bootstrap_saved_list_filters')) {
        intersoccer_rosters_bootstrap_saved_list_filters('other_events', ['season', 'product_name'], false);
    }

    // Check if user is a coach and filter venues accordingly
    $current_user = wp_get_current_user();
    $is_coach = in_array('coach', $current_user->roles);
    $coach_accessible_venues = [];

    if ($is_coach) {
        // Include the coach assignments class
        if (!class_exists('InterSoccer_Admin_Coach_Assignments')) {
            require_once WP_PLUGIN_DIR . '/customer-referral-system/includes/class-admin-coach-assignments.php';
        }
        $coach_accessible_venues = InterSoccer_Admin_Coach_Assignments::get_coach_accessible_venues($current_user->ID);
    }

    global $wpdb;
    $rosters_table = $wpdb->prefix . 'intersoccer_rosters';

    delete_transient('intersoccer_rosters_cache');

    // Fetch Other Events data
    // Group ONLY by event_signature to ensure French and English versions combine
    // Use MAX() for non-aggregated fields to get a representative value when multiple exist
    $base_query = "SELECT MAX(COALESCE(season, 'N/A')) as season,
                      MAX(COALESCE(venue, 'N/A')) as venue,
                      MAX(COALESCE(product_name, 'N/A')) as product_name,
                      MAX(product_id) as product_id,
                      MAX(age_group) as age_group,
                      MAX(times) as times,
                      event_signature,
                      COUNT(DISTINCT order_item_id) as total_players,
                      GROUP_CONCAT(DISTINCT variation_id) as variation_ids,
                      GROUP_CONCAT(DISTINCT start_date) as start_dates,
                      GROUP_CONCAT(DISTINCT end_date) as end_dates
               FROM $rosters_table
               WHERE activity_type NOT IN ('Camp', 'Course')
               AND activity_type NOT LIKE '%Girls%'
               AND girls_only = 0";  // EXCLUDE Girls Only events (flag + legacy composite text)

    // Add coach venue filtering if user is a coach
    if ($is_coach && !empty($coach_accessible_venues)) {
        $placeholders = implode(',', array_fill(0, count($coach_accessible_venues), '%s'));
        $base_query .= $wpdb->prepare(" AND venue IN ($placeholders)", $coach_accessible_venues);
    } elseif ($is_coach && empty($coach_accessible_venues)) {
        // Coach has no venue assignments, show no results
        $base_query .= " AND 1=0";
    }

    // Group ONLY by event_signature to ensure French and English versions combine
    // event_signature already includes all necessary identifying information
    $base_query .= " GROUP BY event_signature
                     ORDER BY season DESC, product_name, age_group";

    $groups = $wpdb->get_results($base_query, ARRAY_A);

    // Use stored dates directly from the rosters table
    // The end date is already calculated and stored in the database from order item metadata
    $all_events = [];
    $all_seasons = [];
    $all_product_names = [];

    foreach ($groups as $group) {
        // Get variation IDs for reference (not needed for date calculation)
        $variation_ids = isset($group['variation_ids']) && !empty($group['variation_ids']) && is_string($group['variation_ids']) ? array_filter(explode(',', $group['variation_ids'])) : [];
        if (empty($variation_ids)) {
            $variation_ids = [0];
        }
        $group['variation_ids'] = $variation_ids;
        
        // Normalize product name to English for display (combine French and English versions)
        if (!empty($group['product_name']) && $group['product_name'] !== 'N/A') {
            $product_id = isset($group['product_id']) ? (int)$group['product_id'] : 0;
            $group['product_name'] = function_exists('intersoccer_get_english_product_name') 
                ? intersoccer_get_english_product_name($group['product_name'], $product_id)
                : $group['product_name'];
        }
        
        // Get dates directly from the database (already calculated and stored)
        $event_start = '1970-01-01';
        $event_end = '1970-01-01';
        
        if (!empty($group['start_dates']) && is_string($group['start_dates'])) {
            $start_dates_array = explode(',', $group['start_dates']);
            $event_start = !empty($start_dates_array[0]) ? trim($start_dates_array[0]) : '1970-01-01';
        }
        if (!empty($group['end_dates']) && is_string($group['end_dates'])) {
            $end_dates_array = explode(',', $group['end_dates']);
            $event_end = !empty($end_dates_array[0]) ? trim($end_dates_array[0]) : '1970-01-01';
        }

        // Validate and format dates
        $group['corrected_start_date'] = date('Y-m-d', strtotime($event_start)) ?: '1970-01-01';
        $group['corrected_end_date'] = date('Y-m-d', strtotime($event_end)) ?: '1970-01-01';

        // Collect unique seasons and product names for filters (use normalized English names)
        if ($group['season'] && $group['season'] !== 'N/A') {
            $all_seasons[$group['season']] = $group['season'];
        }
        if ($group['product_name'] && $group['product_name'] !== 'N/A') {
            $all_product_names[$group['product_name']] = $group['product_name'];
        }

        $all_events[] = $group;
    }

    // Get filter options
    $selected_season = isset($_GET['season']) ? sanitize_text_field($_GET['season']) : '';
    $selected_product_name = isset($_GET['product_name']) ? sanitize_text_field($_GET['product_name']) : '';

    $display_events = $all_events;

    // Filter by season
    if ($selected_season) {
        $display_events = array_filter($display_events, function($event) use ($selected_season) {
            return $event['season'] === $selected_season;
        });
    }

    // Filter by product name
    if ($selected_product_name) {
        $display_events = array_filter($display_events, function($event) use ($selected_product_name) {
            return $event['product_name'] === $selected_product_name;
        });
    }

    if (defined('WP_DEBUG') && WP_DEBUG) {
        error_log(sprintf(
            'InterSoccer: Filtered Other Events: %d shown / %d total',
            is_array($display_events) ? count($display_events) : 0,
            is_array($all_events ?? null) ? count($all_events) : 0
        ));
    }

    // Group events by season
    $grouped_events = [];
    foreach ($display_events as $event) {
        $season = $event['season'] ?: 'N/A';
        $grouped_events[$season][] = $event;
    }
    ksort($grouped_events);

    // Render the page
    ?>
    <div class="wrap intersoccer-rosters-page">
        <div class="roster-header">
            <h1>⚽ <?php _e('Other Events', 'intersoccer-reports-rosters'); ?></h1>
        </div>

        <div class="export-buttons">
            <form method="post" action="<?php echo esc_url(admin_url('admin-ajax.php')); ?>" target="_blank">
                <input type="hidden" name="action" value="intersoccer_export_all_rosters">
                <input type="hidden" name="export_type" value="other">
                <input type="hidden" name="nonce" value="<?php echo esc_attr(wp_create_nonce('intersoccer_reports_rosters_nonce')); ?>">
                <?php
                if (function_exists('intersoccer_rosters_print_export_filter_hidden_fields')) {
                    intersoccer_rosters_print_export_filter_hidden_fields([
                        'season' => $selected_season,
                        'product_name' => $selected_product_name,
                    ]);
                }
                ?>
                <input type="submit" name="export_other_events" class="button button-primary" 
                    value="<?php _e('↓ Export Other Events', 'intersoccer-reports-rosters'); ?>">
            </form>
        </div>

        <div class="roster-filters">
            <form method="get" class="filter-form">
                <input type="hidden" name="page" value="intersoccer-other-events">
                <div class="filter-group">
                    <label><?php _e('Season', 'intersoccer-reports-rosters'); ?></label>
                    <select name="season" onchange="this.form.submit()">
                        <option value=""><?php _e('All Seasons', 'intersoccer-reports-rosters'); ?></option>
                        <?php foreach ($all_seasons as $season): ?>
                            <option value="<?php echo esc_attr($season); ?>" <?php selected($selected_season, $season); ?>>
                                <?php echo esc_html(intersoccer_normalize_season_for_display($season)); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-group">
                    <label><?php _e('Event', 'intersoccer-reports-rosters'); ?></label>
                    <select name="product_name" onchange="this.form.submit()">
                        <option value=""><?php _e('All Events', 'intersoccer-reports-rosters'); ?></option>
                        <?php foreach ($all_product_names as $product_name): ?>
                            <option value="<?php echo esc_attr($product_name); ?>" <?php selected($selected_product_name, $product_name); ?>>
                                <?php echo esc_html($product_name); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php if ($selected_season || $selected_product_name): ?>
                <div class="filter-group">
                    <a href="<?php echo esc_url(admin_url('admin.php?page=intersoccer-other-events&clear_isrr_filters=1')); ?>" class="button button-secondary">
                        ↻ <?php _e('Clear Filters', 'intersoccer-reports-rosters'); ?>
                    </a>
                </div>
                <?php endif; ?>
            </form>
        </div>

        <div class="sports-rosters">
            <?php if (empty($grouped_events)): ?>
                <?php
                $has_active_filters = $selected_season || $selected_product_name;
                $clear_filters_url_oe = esc_url(admin_url('admin.php?page=intersoccer-other-events&clear_isrr_filters=1'));
                if ($has_active_filters) {
                    intersoccer_render_empty_state([
                        'title'        => __('No events match these filters', 'intersoccer-reports-rosters'),
                        'message'      => __('Try adjusting your filters or clear them to see all events.', 'intersoccer-reports-rosters'),
                        'icon'         => 'dashicons-calendar-alt',
                        'variant'      => 'no-results',
                        'action_label' => __('Clear Filters', 'intersoccer-reports-rosters'),
                        'action_url'   => $clear_filters_url_oe,
                    ]);
                } else {
                    intersoccer_render_empty_state([
                        'title'        => __('No events found', 'intersoccer-reports-rosters'),
                        'message'      => __('No roster rows are listed for this view yet.', 'intersoccer-reports-rosters'),
                        'icon'         => 'dashicons-calendar-alt',
                        'variant'      => 'empty',
                    ]);
                }
                ?>
            <?php else: ?>
                <?php foreach ($grouped_events as $season => $events): ?>
                    <div class="roster-season">
                        <div class="season-header">
                            <h2 class="season-title">
                                <?php echo esc_html(intersoccer_normalize_season_for_display($season)); ?>
                            </h2>
                            <div class="season-stats">
                                <?php 
                                $season_total = is_array($events) ? array_sum(array_column($events, 'total_players')) : 0;
                                $event_count = is_array($events) ? count($events) : 0;
                                ?>
                                <span class="stat-item">
                                    Players: <?php echo $season_total; ?> <?php _e('players', 'intersoccer-reports-rosters'); ?>
                                </span>
                                <span class="stat-item">
                                    Camps: <?php echo $event_count; ?> <?php _e('events', 'intersoccer-reports-rosters'); ?>
                                </span>
                            </div>
                        </div>
                        <div class="courses-grid">
                            <?php if (is_array($events)): ?>
                                <?php foreach ($events as $event): ?>
                                    <div class="course-card">
                                        <div class="course-header">
                                            <h3 class="course-venue">
                                                📍 <?php echo esc_html($event['product_name'] ?: 'Unknown Event'); ?>
                                            </h3>
                                        </div>
                                        <div class="course-details">
                                            <div class="detail-row">
                                                <span class="detail-label">👶 Age Group</span>
                                                <span class="detail-value"><?php 
                                                if (function_exists('intersoccer_get_term_name')) {
                                                    echo esc_html(intersoccer_get_term_name($event['age_group'], 'pa_age-group'));
                                                } else {
                                                    echo esc_html($event['age_group'] ?: 'Unknown Age');
                                                }
                                                ?></span>
                                            </div>
                                            <div class="detail-row">
                                                <span class="detail-label">⏰ Times</span>
                                                <span class="detail-value"><?php echo esc_html($event['times'] ?: 'TBD'); ?></span>
                                            </div>
                                            <div class="detail-row">
                                                <span class="detail-label">📅 Duration</span>
                                                <span class="detail-value"><?php 
                                                if (function_exists('intersoccer_roster_has_real_date')
                                                    && intersoccer_roster_has_real_date($event['start_date'] ?? null)
                                                    && intersoccer_roster_has_real_date($event['end_date'] ?? null)) {
                                                    echo esc_html(date_i18n('M j', strtotime($event['start_date'])) . ' - ' . date_i18n('M j, Y', strtotime($event['end_date'])));
                                                } else {
                                                    echo 'TBD';
                                                }
                                                ?></span>
                                            </div>
                                        </div>
                                        <div class="course-footer">
                                            <div class="player-count">
                                                <span class="count-number <?php echo intersoccer_get_count_class($event['total_players']); ?>"><?php echo esc_html($event['total_players']); ?></span>
                                                <span class="count-label"><?php _e('players', 'intersoccer-reports-rosters'); ?></span>
                                            </div>
                                            <div class="course-actions">
                                                <?php 
                                                // Use event_signature if available, otherwise fall back to variation_ids
                                                if (!empty($event['event_signature'])) {
                                                    $view_url = admin_url('admin.php?page=intersoccer-roster-details&event_signature=' . urlencode($event['event_signature']));
                                                } else {
                                                    $variation_ids_str = is_array($event['variation_ids']) ? implode(',', $event['variation_ids']) : (string) $event['variation_ids'];
                                                    $view_url = admin_url('admin.php?page=intersoccer-roster-details&variation_ids=' . urlencode($variation_ids_str) . '&product_name=' . urlencode($event['product_name']) . '&age_group=' . urlencode($event['age_group']) . '&times=' . urlencode($event['times']) . '&season=' . urlencode($season));
                                                }
                                                ?>
                                                <a href="<?php echo esc_url($view_url); ?>" class="button-roster-view">
                                                    <?php _e('View Roster', 'intersoccer-reports-rosters'); ?>
                                                </a>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <p><?php _e('No events available for this season.', 'intersoccer-reports-rosters'); ?></p>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
    <?php
}

/**
 * Updated All Rosters page with improved formatting
 */
function intersoccer_render_all_rosters_page() {
    if (!intersoccer_user_can_view_roster_admin()) {
        wp_die(__('Permission denied.', 'intersoccer-reports-rosters'));
    }

    // Check if user is a coach and filter venues accordingly
    $current_user = wp_get_current_user();
    $is_coach = in_array('coach', $current_user->roles);
    $coach_accessible_venues = [];

    if ($is_coach) {
        // Include the coach assignments class
        if (!class_exists('InterSoccer_Admin_Coach_Assignments')) {
            require_once WP_PLUGIN_DIR . '/customer-referral-system/includes/class-admin-coach-assignments.php';
        }
        $coach_accessible_venues = InterSoccer_Admin_Coach_Assignments::get_coach_accessible_venues($current_user->ID);
    }
    
    global $wpdb;
    $rosters_table = $wpdb->prefix . 'intersoccer_rosters';

    delete_transient('intersoccer_rosters_cache');

    $product_names_query = "SELECT DISTINCT product_name FROM $rosters_table WHERE product_name IS NOT NULL" . intersoccer_roster_placeholder_where();

    // Add coach venue filtering if user is a coach
    if ($is_coach && !empty($coach_accessible_venues)) {
        $placeholders = implode(',', array_fill(0, count($coach_accessible_venues), '%s'));
        $product_names_query .= " AND venue IN ($placeholders)";
        $product_names = $wpdb->get_col($wpdb->prepare($product_names_query, $coach_accessible_venues));
    } elseif ($is_coach && empty($coach_accessible_venues)) {
        // Coach has no venue assignments, show no products
        $product_names = [];
    } else {
        $product_names = $wpdb->get_col($product_names_query);
    }

    $product_names = array_filter($product_names); // Remove any null values
    sort($product_names);

    ?>
    <div class="wrap intersoccer-rosters-page">
        <div class="roster-header">
            <h1>⚽ <?php _e('All Rosters', 'intersoccer-reports-rosters'); ?></h1>
        </div>
        
        <?php if (empty($product_names)) : ?>
            <?php
            intersoccer_render_empty_state([
                'title'        => __('No rosters available', 'intersoccer-reports-rosters'),
                'message'      => __('No roster rows are listed for this view yet.', 'intersoccer-reports-rosters'),
                'icon'         => 'dashicons-groups',
                'variant'      => 'empty',
            ]);
            ?>
        <?php else : ?>
            <div class="export-buttons">
                <form method="post" action="<?php echo esc_url(admin_url('admin-ajax.php')); ?>" class="export-form">
                    <input type="hidden" name="action" value="intersoccer_export_all_rosters">
                    <input type="hidden" name="export_type" value="all">
                    <input type="hidden" name="nonce" value="<?php echo esc_attr(wp_create_nonce('intersoccer_reports_rosters_nonce')); ?>">
                    <input type="submit" name="export_all" class="button button-primary" value="<?php _e('↓ Export All Rosters', 'intersoccer-reports-rosters'); ?>">
                </form>
            </div>
            
            <div class="sports-rosters">
                <?php
                foreach ($product_names as $product_name) {
                    // Group ONLY by event_signature to ensure French and English versions combine
                    // Use MAX() for non-aggregated fields to get a representative value when multiple exist
                    $query = "SELECT MAX(variation_id) as variation_id, MAX(product_name) as product_name, MAX(product_id) as product_id, MAX(venue) as venue, MAX(age_group) as age_group, event_signature, COUNT(DISTINCT order_item_id) as total_players
                              FROM $rosters_table
                              WHERE product_name = %s" . intersoccer_roster_placeholder_where();

                    // Add coach venue filtering if user is a coach
                    if ($is_coach && !empty($coach_accessible_venues)) {
                        $placeholders = implode(',', array_fill(0, count($coach_accessible_venues), '%s'));
                        $query .= " AND venue IN ($placeholders)";
                        $query_args = array_merge([$product_name], $coach_accessible_venues);
                    } elseif ($is_coach && empty($coach_accessible_venues)) {
                        // Coach has no venue assignments, skip this product
                        continue;
                    } else {
                        $query_args = [$product_name];
                    }

                    // Group ONLY by event_signature to ensure French and English versions combine
                    // event_signature already includes all necessary identifying information
                    $query .= " GROUP BY event_signature
                               ORDER BY product_name, venue, age_group";

                    $groups = $wpdb->get_results(
                        $wpdb->prepare($query, $query_args),
                        ARRAY_A
                    );
                    
                    if (!empty($groups)) {
                        // Normalize product name to English for display
                        $display_product_name = function_exists('intersoccer_get_english_product_name') 
                            ? intersoccer_get_english_product_name($product_name, 0)
                            : $product_name;
                        
                        echo '<div class="roster-season">';
                        echo '<div class="season-header">';
                        echo '<h2 class="season-title">' . esc_html($display_product_name) . '</h2>';
                        echo '<div class="season-stats">';
                        echo '<span class="stat-item">Players: ' . array_sum(array_column($groups, 'total_players')) . ' ' . __('players', 'intersoccer-reports-rosters') . '</span>';
                        echo '<span class="stat-item">Camps: ' . count($groups) . ' ' . __('variations', 'intersoccer-reports-rosters') . '</span>';
                        echo '</div>';
                        echo '</div>';
                        
                        echo '<div class="intersoccer-all-rosters-table-wrap">';
                        echo '<table class="wp-list-table widefat fixed striped intersoccer-all-rosters-table">';
                        echo '<thead><tr>';
                        echo '<th>' . __('Product Name', 'intersoccer-reports-rosters') . '</th>';
                        echo '<th>' . __('Venue', 'intersoccer-reports-rosters') . '</th>';
                        echo '<th>' . __('Age Group', 'intersoccer-reports-rosters') . '</th>';
                        echo '<th>' . __('Total Players', 'intersoccer-reports-rosters') . '</th>';
                        echo '<th>' . __('Actions', 'intersoccer-reports-rosters') . '</th>';
                        echo '</tr></thead><tbody>';
                        
                        foreach ($groups as $group) {
                            // Use event_signature if available, otherwise fall back to variation_id
                            if (!empty($group['event_signature'])) {
                                $view_url = admin_url('admin.php?page=intersoccer-roster-details&event_signature=' . urlencode($group['event_signature']));
                            } else {
                                $view_url = admin_url('admin.php?page=intersoccer-roster-details&variation_id=' . urlencode($group['variation_id']) . '&age_group=' . urlencode($group['age_group']));
                            }
                            
                            // Normalize product name to English for display
                            $group_product_name = isset($group['product_name']) ? $group['product_name'] : $product_name;
                            $display_group_product_name = function_exists('intersoccer_get_english_product_name') 
                                ? intersoccer_get_english_product_name($group_product_name, $group['product_id'] ?? 0)
                                : $group_product_name;
                            
                            echo '<tr>';
                            echo '<td style="padding: 15px;">' . esc_html($display_group_product_name) . '</td>';
                            echo '<td style="padding: 15px;">' . esc_html(function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($group['venue'] ?: 'N/A', 'pa_intersoccer-venues') : ($group['venue'] ?: 'N/A')) . '</td>';
                            echo '<td style="padding: 15px;">' . esc_html(function_exists('intersoccer_get_term_name') ? intersoccer_get_term_name($group['age_group'], 'pa_age-group') : $group['age_group']) . '</td>';
                            echo '<td style="padding: 15px;"><strong>' . esc_html($group['total_players']) . '</strong></td>';
                            echo '<td style="padding: 15px;"><a href="' . esc_url($view_url) . '" class="button-roster-view">' . __('View Roster', 'intersoccer-reports-rosters') . '</a></td>';
                            echo '</tr>';
                        }
                        echo '</tbody></table>';
                        echo '</div>';
                        echo '</div>';
                    }
                }
                ?>
            </div>
        <?php endif; ?>
    </div>
<?php
}

/**
 * Helper function to get CSS class for participant count based on business rules
 */
function intersoccer_get_count_class($count) {
    $count = (int) $count;
    if ($count <= 7) {
        return 'count-critical'; // Red - Event canceled
    } elseif ($count <= 20) {
        return 'count-low'; // Orange - Event can proceed but not ideal
    } elseif ($count <= 29) {
        return 'count-good'; // Green - Good attendance
    } else {
        return 'count-optimal'; // Blue - Optimal attendance (30+)
    }
}