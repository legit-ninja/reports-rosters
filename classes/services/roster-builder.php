<?php
/**
 * Roster Builder Service
 * 
 * Core service for building rosters from WooCommerce orders and player data.
 * Handles complex order processing, player assignment, and roster generation with validation.
 * 
 * @package InterSoccer\ReportsRosters\Services
 * @version 2.0.0
 * @author Jeremy Lee
 */

namespace InterSoccer\ReportsRosters\Services;

use InterSoccer\ReportsRosters\Core\Logger;
use InterSoccer\ReportsRosters\Core\Database;
use InterSoccer\ReportsRosters\Data\Models\Roster;
use InterSoccer\ReportsRosters\Data\Models\Player;
use InterSoccer\ReportsRosters\Data\Collections\RostersCollection;
use InterSoccer\ReportsRosters\Data\Collections\PlayersCollection;
use InterSoccer\ReportsRosters\Data\Repositories\PlayerRepository;
use InterSoccer\ReportsRosters\Data\Repositories\RosterRepository;
use InterSoccer\ReportsRosters\Services\DataValidator;
use InterSoccer\ReportsRosters\Services\EventMatcher;
use InterSoccer\ReportsRosters\Services\EventSignatureGenerator;
use InterSoccer\ReportsRosters\Services\PlayerMatcher;
use InterSoccer\ReportsRosters\Exceptions\ValidationException;
use InterSoccer\ReportsRosters\Exceptions\DatabaseException;
use InterSoccer\ReportsRosters\Exceptions\RosterRebuildAbortedException;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Roster Builder Service
 * 
 * Orchestrates the complex process of building rosters from orders and player data
 */
class RosterBuilder {
    
    /**
     * Logger instance
     * 
     * @var Logger
     */
    private $logger;
    
    /**
     * Database instance
     * 
     * @var Database
     */
    private $database;
    
    /**
     * Player repository
     * 
     * @var PlayerRepository
     */
    private $player_repository;
    
    /**
     * Roster repository
     * 
     * @var RosterRepository
     */
    private $roster_repository;
    
    /**
     * Data validator service
     * 
     * @var DataValidator
     */
    private $validator;
    
    /**
     * Event matcher service
     * 
     * @var EventMatcher
     */
    private $event_matcher;
    
    /**
     * Player matcher service
     * 
     * @var PlayerMatcher
     */
    private $player_matcher;

    /**
     * Event signature generator
     *
     * @var EventSignatureGenerator
     */
    private $signature_generator;

    /**
     * Roster refund / cancellation flagging (lazy default when not injected).
     *
     * @var RosterRefundService|null
     */
    private $roster_refund_service;
    
    /**
     * Build statistics
     * 
     * @var array
     */
    private $build_stats = [];

    /** @var array<int,bool> Lines already listed in created.held_no_dates this run. */
    private $held_undated_item_ids = [];

    /** @var array<string,string> Where the current line's times value came from (drift diagnostics). */
    private $current_times_trace = [];

    /** @var RosterRebuildAbortedException|null Set when a rebuild-scoped delete aborts the run. */
    private $last_rebuild_abort_exception = null;

    /** Rebuild transaction: a failed delete aborts the whole run. */
    private const DELETE_ORDER_ITEM_ABORT_RUN = 'abort_run';

    /** Reconcile (no outer run transaction): record delete failure and continue. */
    private const DELETE_ORDER_ITEM_CONTINUE = 'continue';

    /**
     * Lines on the current order that did not produce a roster row (validation failure or no assigned players).
     *
     * @var int
     */
    private $current_order_unbuilt_line_items = 0;

    /**
     * Order IDs already status-synced during the current reconcile delete_obsolete pass.
     *
     * @var array<int,bool>
     */
    private $obsolete_reconcile_synced_order_ids = [];

    /**
     * During full rebuild: roster lines not yet upserted in this run (order_item_id => order_id).
     *
     * @var array<int,int>|null
     */
    private $full_rebuild_existing_item_map = null;

    /**
     * Rows updated via syncOrderStatusForKeptRows in the current reconcile run.
     *
     * @var int
     */
    private $reconcile_status_synced_total = 0;

    /**
     * Canonical mapping between order item metadata keys and roster fields.
     *
     * @return array<string,string>
     */
    private function getOrderMetaFieldMap() {
        if (function_exists('intersoccer_get_order_meta_field_map')) {
            return intersoccer_get_order_meta_field_map();
        }
        return [
            'Sites InterSoccer' => 'venue',
            'Age Group' => 'age_group',
            'Camp Terms' => 'event_type',
            'Camp Times' => 'camp_times',
            'Course Day' => 'course_day',
            'Course Times' => 'course_times',
            'Booking Type' => 'booking_type',
            'Assigned Attendee' => 'assigned_attendee',
            'Player Index' => 'player_index',
            'Days Selected' => 'selected_days',
            'Season' => 'season',
            'Canton / Region' => 'region',
            'City' => 'city',
            'Activity Type' => 'activity_type',
            'Start Date' => 'start_date',
            'End Date' => 'end_date',
            'Holidays' => 'holidays',
            'Discount' => 'discount_applied',
            'Discount Amount' => 'discount_amount',
            'Base Price' => 'base_price',
            'Remaining Sessions' => 'remaining_sessions',
            'Late Pickup Type' => 'late_pickup_type',
            'Late Pickup Days' => 'late_pickup_days',
            'Late Pickup Cost' => 'late_pickup_cost',
        ];
    }

    /**
     * Cached lookup table of localized metadata key variants.
     *
     * @var array<string,array<int,string>>|null
     */
    private $order_meta_key_variants = null;

    /**
     * Cache for previously normalized metadata keys.
     *
     * @var array<string,string>
     */
    private $order_meta_key_cache = [];
    
    /**
     * Constructor
     * 
     * @param Logger $logger Logger instance
     * @param Database $database Database instance
     * @param PlayerRepository $player_repository Player repository
     * @param RosterRepository $roster_repository Roster repository
     * @param DataValidator $validator Data validator
     * @param EventMatcher $event_matcher Event matcher
     * @param PlayerMatcher $player_matcher Player matcher
     * @param RosterRefundService|null $roster_refund_service Refund flagging service
     */
    public function __construct(
        Logger $logger = null,
        Database $database = null,
        PlayerRepository $player_repository = null,
        RosterRepository $roster_repository = null,
        DataValidator $validator = null,
        EventMatcher $event_matcher = null,
        PlayerMatcher $player_matcher = null,
        RosterRefundService $roster_refund_service = null
    ) {
        $this->logger = $logger ?: new Logger();
        $this->database = $database ?: new Database($this->logger);
        $this->player_repository = $player_repository ?: new PlayerRepository($this->logger, $this->database);
        $this->roster_repository = $roster_repository ?: new RosterRepository($this->logger, $this->database);
        $this->validator = $validator ?: new DataValidator($this->logger);
        $this->event_matcher = $event_matcher ?: new EventMatcher($this->logger);
        $this->player_matcher = $player_matcher ?: new PlayerMatcher($this->logger);
        $this->signature_generator = new EventSignatureGenerator();
        $this->roster_refund_service = $roster_refund_service;

        $this->init_build_stats();
    }

    /**
     * @param RosterRefundService $roster_refund_service
     * @return void
     */
    public function setRosterRefundService(RosterRefundService $roster_refund_service): void {
        $this->roster_refund_service = $roster_refund_service;
    }

    /**
     * @return RosterRefundService
     */
    private function getRosterRefundService(): RosterRefundService {
        if ($this->roster_refund_service === null) {
            $this->roster_refund_service = new RosterRefundService($this->logger);
        }
        return $this->roster_refund_service;
    }
    
    /**
     * Initialize build statistics
     * 
     * @return void
     */
    private function init_build_stats() {
        $this->build_stats = [
            'orders_processed' => 0,
            'rosters_created' => 0,
            'rosters_updated' => 0,
            'players_processed' => 0,
            'validation_errors' => 0,
            'skipped_orders' => 0,
            'start_time' => microtime(true),
            'end_time' => null,
            'errors' => [],
            'warnings' => [],
            'age_mismatches' => [],
            'not_checked' => [
                'count' => 0,
                'order_item_ids' => [],
            ],
            'rosters_deleted' => 0,
            // Rows a rebuild would previously have deleted; kept and listed for review (#160 review).
            'rows_for_review' => [
                'count' => 0,
                'by_reason' => [],
                'rows' => [],
            ],
            // Existing rows whose stored values differ from their order line; not overwritten.
            'row_drift' => [
                'count' => 0,
                'moved' => 0,
                'not_moved' => 0,
                'by_field' => [],
                'rows' => [],
            ],
            // Existing rows whose empty fields were filled from their order line (only empty fields).
            'row_fill' => [
                'count' => 0,
                'by_field' => [],
                'held_times' => 0,
                'failed' => 0,
                'failed_by_reason' => [],
                'failed_rows' => [],
                'rows' => [],
            ],
            // Lines that had no roster row and were added (diagnostics for past gaps).
            'created' => [
                'count' => 0,
                'by_order_month' => [],
                'by_order_status' => [],
                'by_activity_type' => [],
                'by_age_group' => [],
                'by_start_month' => [],
                'product_missing' => 0,
                'variation_missing' => 0,
                // Added rows whose start year is not a year named in their season (check the date).
                'start_year_not_in_season' => 0,
                'rows' => [],
                // Missing lines not added because no event date could be found.
                'held_no_dates' => [
                    'count' => 0,
                    'by_age_group' => [],
                    'by_activity_type' => [],
                    'by_date_source_found' => [],
                    // Held lines that would also fail creation (so they were never in earlier "to add" counts).
                    'would_fail_validation' => 0,
                    'rows' => [],
                ],
                // Missing lines not added because their start year is not a year named in their season.
                'held_suspect_dates' => [
                    'count' => 0,
                    'rows' => [],
                ],
            ],
            // Tournament lines whose date could not be read from the variation, product or line label.
            'unparsed_event_dates' => [
                'count' => 0,
                'rows' => [],
            ],
            // Values shortened to fit their column (the full value stays on the order line).
            'truncated' => [
                'count' => 0,
                'by_field' => [],
                'rows' => [],
            ],
            // Lines that could not be written, with the reason in a form someone can act on.
            'line_errors' => [
                'count' => 0,
                'by_reason' => [],
                'rows' => [],
            ],
            'dry_run' => false,
        ];
        $this->last_rebuild_abort_exception = null;
        $this->held_undated_item_ids = [];
    }

    /** Max per-row entries kept in rows_for_review / row_drift lists (counts are always complete). */
    private const REVIEW_LIST_LIMIT = 500;

    /** Fields compared between an existing roster row and its order line. */
    private const DRIFT_FIELDS = [
        'variation_id',
        'product_id',
        'activity_type',
        'venue',
        'age_group',
        'camp_terms',
        'course_day',
        'times',
        'season',
        'start_date',
        'end_date',
        'girls_only',
        'days_selected',
        'first_name',
        'last_name',
    ];

    /**
     * Fields a rebuild may fill on an existing row, and only when the row's copy is empty.
     * times is deliberately absent: order-line times are not trusted yet (#160 review).
     */
    private const FILLABLE_FIELDS = [
        'activity_type',
        'venue',
        'age_group',
        'camp_terms',
        'course_day',
        'season',
        'start_date',
        'end_date',
        'days_selected',
        'first_name',
        'last_name',
    ];

    /** Fields compared without regard to letter case. */
    private const CASE_INSENSITIVE_DRIFT_FIELDS = ['season'];

    /**
     * Refuse a rebuild while DB logging is on: the logger may run CREATE TABLE (implicit commit)
     * inside the rebuild transaction (#168 item 3).
     */
    private function rebuildRefusalReason(): ?string {
        $loggers = [$this->logger];
        try {
            if (is_object($this->database) && method_exists($this->database, 'get_logger')) {
                $loggers[] = $this->database->get_logger();
            }
        } catch (\Throwable $e) {
            // Logger not reachable (e.g. test doubles): DB logging is off by default.
        }
        foreach ($loggers as $logger) {
            try {
                if (is_object($logger) && method_exists($logger, 'is_db_logging_enabled') && $logger->is_db_logging_enabled()) {
                    return 'Rebuild refused: database logging is on. Turn off log_to_db before rebuilding rosters.';
                }
            } catch (\Throwable $e) {
                continue;
            }
        }

        return null;
    }

    /**
     * Run $work in a transaction that is always rolled back (dry run). Nothing is written.
     *
     * @param callable $work
     * @return mixed Result of $work, or false when it threw
     */
    private function runDryRunTransaction(callable $work) {
        if (!$this->database->begin_transaction()) {
            return false;
        }
        try {
            return $work();
        } catch (\Throwable $e) {
            if ($e instanceof RosterRebuildAbortedException) {
                $this->last_rebuild_abort_exception = $e;
            }
            $this->build_stats['errors'][] = $e->getMessage();
            return false;
        } finally {
            $this->database->rollback_transaction();
            try {
                // Cached rows from the rolled-back writes must not outlive the dry run.
                $this->roster_repository->clearAllCaches();
            } catch (\Throwable $e) {
                $this->logger->warning('Dry run: could not clear roster caches', ['error' => $e->getMessage()]);
            }
        }
    }

    /**
     * @param string $generic_fallback Message used when no abort exception was recorded
     */
    private function resolveRebuildAbortErrorMessage(string $generic_fallback): string {
        $abort = $this->last_rebuild_abort_exception;
        if (!$abort instanceof RosterRebuildAbortedException) {
            return $generic_fallback;
        }

        $message = $abort->getMessage();
        $previous = $abort->getPrevious();
        if ($previous instanceof \Throwable) {
            $prev_msg = $previous->getMessage();
            if ($prev_msg !== '' && strpos($message, $prev_msg) === false) {
                $message .= ': ' . $prev_msg;
            }
        }

        return $message !== '' ? $message : $generic_fallback;
    }

    private function rethrowIfRebuildAborted(\Throwable $e): void {
        if ($e instanceof RosterRebuildAbortedException) {
            $this->last_rebuild_abort_exception = $e;
            throw $e;
        }
    }
    
    /**
     * Build rosters from WooCommerce orders
     * 
     * @param array $options Build options
     * @return array Build results with statistics
     */
    public function buildRosters(array $options = []) {
        try {
            $this->logger->info('Starting roster build process', $options);

            $this->init_build_stats();

            $default_statuses = function_exists('intersoccer_roster_rebuild_statuses')
                ? intersoccer_roster_rebuild_statuses()
                : ['completed', 'processing', 'on-hold'];

            // Set default options
            $options = array_merge([
                'clear_existing' => false,
                'order_statuses' => ['completed'],
                'date_range' => null,
                'batch_size' => 100,
                'validate_data' => true,
                'skip_duplicates' => true,
                'update_existing' => false,
                'update_past_events' => false,
                'skip_age_group_validation' => false,
                'overwrite_existing' => false,
                'dry_run' => false,
            ], $options);

            $is_full_rebuild = !empty($options['clear_existing']);
            $is_dry_run = $is_full_rebuild && !empty($options['dry_run']);
            if ($is_full_rebuild) {
                $refusal = $this->rebuildRefusalReason();
                if ($refusal !== null) {
                    $this->build_stats['rebuild_failed'] = true;
                    $this->build_stats['errors'][] = $refusal;
                    $this->build_stats['error'] = $refusal;
                    $this->build_stats['end_time'] = microtime(true);
                    return $this->build_stats;
                }
                // Full rebuild: insert missing lines; existing rows are kept as they are and
                // differences are reported (row_drift) unless overwrite_existing is set.
                // Nothing is deleted: rows that no longer match an order are listed in rows_for_review.
                $overwrite = !empty($options['overwrite_existing']);
                $options['update_existing'] = $overwrite;
                $options['skip_duplicates'] = !$overwrite;
                $options['report_drift'] = !$overwrite;
                $options['update_past_events'] = true;
                $options['skip_age_group_validation'] = true;
                $options['order_statuses'] = $default_statuses;
            }

            if ($is_dry_run) {
                $this->build_stats['dry_run'] = true;
                $stats = $this->runDryRunTransaction(function () use ($options) {
                    return $this->runFullRebuildInTransaction($options);
                });
                if ($stats !== false) {
                    $stats['dry_run'] = true;
                }
            } else {
                $stats = $this->database->transaction(function () use ($options, $is_full_rebuild) {
                    if ($is_full_rebuild) {
                        return $this->runFullRebuildInTransaction($options);
                    }

                    return $this->processOrdersInBatches($options);
                });
            }

            if ($is_full_rebuild) {
                if ($stats === false) {
                    $generic = 'Rebuild failed; no roster rows were changed.';
                    $this->build_stats['rebuild_failed'] = true;
                    if ($this->build_stats['end_time'] === null) {
                        $this->build_stats['end_time'] = microtime(true);
                    }
                    $this->build_stats['errors'][] = $generic;
                    $this->build_stats['error'] = $this->resolveRebuildAbortErrorMessage($generic);
                    return $this->build_stats;
                }
                if (!$is_dry_run && !empty($stats['age_mismatches'])) {
                    $this->logRebuildAgeMismatchAdminEntry($stats['age_mismatches']);
                }
                return $stats;
            }

            return $stats;

        } catch (\Throwable $e) {
            $this->logger->error('Roster build process failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'stats' => $this->build_stats
            ]);

            $this->build_stats['end_time'] = microtime(true);
            $this->build_stats['errors'][] = $e->getMessage();

            return $this->build_stats;
        }
    }

    /**
     * Full roster rebuild (clear_existing): upsert then obsolete-row cleanup inside the transaction.
     *
     * @param array $options
     * @return array
     */
    private function runFullRebuildInTransaction(array $options) {
        $wpdb = $this->database->get_wpdb();
        $table = $wpdb->prefix . 'intersoccer_rosters';

        $existing_rows = $wpdb->get_results(
            "SELECT order_item_id, order_id FROM {$table}",
            ARRAY_A
        );
        $existing_item_map = [];
        if (is_array($existing_rows)) {
            foreach ($existing_rows as $row) {
                $item_id = isset($row['order_item_id']) ? (int) $row['order_item_id'] : 0;
                if ($item_id <= 0) {
                    continue;
                }
                $existing_item_map[$item_id] = isset($row['order_id']) ? (int) $row['order_id'] : 0;
            }
        }

        $this->full_rebuild_existing_item_map = $existing_item_map;
        try {
            $this->processOrdersInBatches($options);
            $remaining_map = is_array($this->full_rebuild_existing_item_map)
                ? $this->full_rebuild_existing_item_map
                : [];
            // Never delete during a rebuild: list rows that no longer match an order for review.
            $this->flagObsoleteRowsForReview($remaining_map);
        } finally {
            $this->full_rebuild_existing_item_map = null;
        }

        return $this->build_stats;
    }

    /**
     * Alias for legacy OOP adapter entry points (same as buildRosters with clear_existing).
     *
     * @param array $options
     * @return array
     */
    public function rebuildAll(array $options = []) {
        if (!isset($options['clear_existing'])) {
            $options['clear_existing'] = true;
        }

        return $this->buildRosters($options);
    }
    
    /**
     * Reconcile rosters with current WooCommerce orders
     *
     * Syncs existing roster entries with current orders, adds missing entries,
     * and removes obsolete entries when requested.
     *
     * @param array $options Reconcile options
     * @return array Results containing synced, deleted, and error metrics
     */
    /**
     * Orders between runtime cache flushes during reconcile order sync.
     */
    const RECONCILE_CACHE_FLUSH_EVERY = 50;

    /**
     * Drop per-request caches between reconcile batches. Prefers the runtime-only
     * flush so a persistent object cache shared with the live site is not wiped.
     */
    private function flushReconcileRuntimeCaches() {
        if (function_exists('wp_cache_flush_runtime')) {
            wp_cache_flush_runtime();
        } elseif (function_exists('wp_cache_flush')) {
            wp_cache_flush();
        }
    }

    public function reconcile(array $options = []) {
        $start_time = microtime(true);

        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $defaults = [
            'status' => ['wc-completed', 'wc-processing', 'wc-pending', 'wc-on-hold'],
            'delete_obsolete' => true,
            'validate_data' => false,
            'skip_duplicates' => true,
            'update_existing' => true,
            'skip_age_group_validation' => true,
            'date_from' => '',
            'date_to' => '',
            'order_ids' => [],
            'product_ids' => [],
            'include_product_siblings' => false,
            'dry_run' => false,
            'skip_order_sync' => false,
        ];
        $options = array_merge($defaults, $options);
        // Preview never deletes. A date range or scoped id list never deletes.
        if (!empty($options['dry_run'])
            || !empty($options['date_from']) || !empty($options['date_to'])
            || !empty($options['order_ids']) || !empty($options['product_ids'])
        ) {
            $options['delete_obsolete'] = false;
        }

        $results = [
            'synced' => 0,
            'deleted' => 0,
            'errors' => 0,
            'error_messages' => [],
            'start_time' => current_time('mysql'),
            'end_time' => null,
            'duration' => 0,
            'newly_created_item_ids' => [],
            'status_synced' => 0,
            'season_signature' => [],
        ];

        $this->logger->info('Starting roster reconciliation', $options);

        $this->init_build_stats();

        try {
            $wpdb = $this->database->get_wpdb();
            $table = $wpdb->prefix . 'intersoccer_rosters';

            $date_from = isset($options['date_from']) ? trim((string) $options['date_from']) : '';
            $date_to = isset($options['date_to']) ? trim((string) $options['date_to']) : '';
            $scoped_order_ids = $this->normalizeReconcileIdList($options['order_ids'] ?? []);
            $scoped_product_ids = $this->normalizeReconcileIdList($options['product_ids'] ?? []);
            if ($scoped_product_ids !== [] && $scoped_order_ids === []) {
                $scoped_order_ids = $this->orderIdsForProductIds($wpdb, $table, $scoped_product_ids);
            }
            $order_query_options = [
                'status' => $options['status'],
                'date_from' => $date_from,
                'date_to' => $date_to,
                'order_ids' => $scoped_order_ids,
            ];

            $batch_size = max(1, (int) ($options['batch_size'] ?? 200));
            $existing_item_map = [];
            if (!empty($options['delete_obsolete'])) {
                $existing_item_map = $this->loadReconcileExistingItemMap($wpdb, $table, $batch_size);
            }
            $offset = 0;
            $orders_fetched = 0;
            $synced_order_ids = [];

            if (empty($options['dry_run']) && empty($options['skip_order_sync'])) {
                do {
                    $order_ids = $this->getReconcileOrdersBatch($offset, $batch_size, $order_query_options);
                    $batch_count = is_array($order_ids) ? count($order_ids) : 0;
                    $orders_fetched += $batch_count;

                    foreach ($order_ids as $order_id) {
                        $order_id = (int) $order_id;
                        $synced_order_ids[$order_id] = $order_id;
                        $order = wc_get_order($order_id);
                        if (
                            !$order
                            || !is_object($order)
                            || !method_exists($order, 'get_customer_id')
                            || (method_exists($order, 'get_type') && $order->get_type() !== 'shop_order')
                        ) {
                            $this->logger->debug('Skipping non-shop-order in reconciliation', ['order_id' => $order_id]);
                            continue;
                        }

                        if (RosterRefundService::isInactiveRebuildOrderStatus((string) $order->get_status())) {
                            $this->logger->debug('Skipping inactive order status during reconciliation', [
                                'order_id' => $order_id,
                                'status' => $order->get_status(),
                            ]);
                            continue;
                        }

                        try {
                            $customer_id = $order->get_customer_id();
                            if (!$customer_id) {
                                throw new \Exception("Order {$order_id} has no customer ID");
                            }

                            $customer_players = $this->player_repository->getPlayersByCustomerId($customer_id);
                            $customer_data = $this->extractCustomerData($order);

                            foreach ($order->get_items() as $item_id => $item) {
                                try {
                                    $rows_before = (int) $wpdb->get_var($wpdb->prepare(
                                        "SELECT COUNT(*) FROM {$table} WHERE order_item_id = %d",
                                        (int) $item_id
                                    ));

                                    $item_rosters = $this->processOrderItem(
                                        $order,
                                        $item_id,
                                        $item,
                                        $customer_players,
                                        $customer_data,
                                        [
                                            'validate_data' => $options['validate_data'],
                                            'skip_duplicates' => $options['skip_duplicates'],
                                            'update_existing' => $options['update_existing'],
                                            'update_past_events' => true,
                                            'skip_age_group_validation' => !empty($options['skip_age_group_validation']),
                                        ]
                                    );

                                    if ($item_rosters->count() > 0) {
                                        $rows_after = (int) $wpdb->get_var($wpdb->prepare(
                                            "SELECT COUNT(*) FROM {$table} WHERE order_item_id = %d",
                                            (int) $item_id
                                        ));
                                        if ($rows_before === 0 && $rows_after > 0) {
                                            $results['newly_created_item_ids'][] = (int) $item_id;
                                        }
                                        $results['synced'] += $item_rosters->count();
                                        unset($existing_item_map[$item_id]);
                                    }

                                } catch (\Exception $e) {
                                    $results['errors']++;
                                    $error_msg = "Order {$order_id}, Item {$item_id}: {$e->getMessage()}";
                                    $results['error_messages'][] = $error_msg;
                                    $this->logger->error('Failed to reconcile order item', [
                                        'order_id' => $order_id,
                                        'item_id' => $item_id,
                                        'error' => $e->getMessage()
                                    ]);
                                }
                            }

                        } catch (\Exception $e) {
                            $results['errors']++;
                            $results['error_messages'][] = "Order {$order_id}: " . $e->getMessage();
                            $this->logger->error('Failed to reconcile order', [
                                'order_id' => $order_id,
                                'error' => $e->getMessage()
                            ]);
                        }

                        unset($order);
                        // Keep admin (512M) requests bounded: drop per-request object caches
                        // (WC_Order / item meta) every RECONCILE_CACHE_FLUSH_EVERY orders.
                        if (count($synced_order_ids) % self::RECONCILE_CACHE_FLUSH_EVERY === 0) {
                            $this->flushReconcileRuntimeCaches();
                        }
                    }

                    $offset += $batch_size;
                    unset($order_ids);

                    $this->flushReconcileRuntimeCaches();
                } while ($batch_count === $batch_size);
                $results['peak_memory_mb'] = round(memory_get_peak_usage(true) / 1048576, 1);
            } elseif ($scoped_order_ids !== []) {
                $synced_order_ids = $scoped_order_ids;
                $orders_fetched = count($scoped_order_ids);
            }

            $this->logger->info('Orders fetched for reconciliation', [
                'count' => $orders_fetched,
                'date_from' => $date_from !== '' ? $date_from : null,
                'date_to' => $date_to !== '' ? $date_to : null,
            ]);

            if ($options['delete_obsolete'] && !empty($existing_item_map)) {
                $errors_before_delete = count($this->build_stats['errors']);
                $results['deleted'] = $this->deleteObsoleteReconcileRows($existing_item_map);
                $results['status_synced'] = $this->reconcile_status_synced_total;
                // Delete failures are recorded in build_stats; keep Reconcile's own error counters as before.
                $delete_errors = array_slice($this->build_stats['errors'], $errors_before_delete);
                if ($delete_errors !== []) {
                    $results['errors'] += count($delete_errors);
                    $results['error_messages'] = array_merge($results['error_messages'], $delete_errors);
                }
            }

            $season_options = [
                'order_ids' => array_values($synced_order_ids),
                'product_ids' => $scoped_product_ids,
                'include_product_siblings' => !empty($options['include_product_siblings']),
                'dry_run' => !empty($options['dry_run']),
                'scope_all' => false,
            ];
            if ($scoped_order_ids === [] && $scoped_product_ids === []) {
                // Full admin reconcile: examine all rows, but season/signature pass
                // only rewrites evergreen rename-merge candidates (never a global re-sign).
                $season_options['scope_all'] = true;
                $season_options['order_ids'] = [];
                $season_options['product_ids'] = [];
            }
            if (function_exists('intersoccer_reconcile_roster_season_signatures')) {
                $results['season_signature'] = intersoccer_reconcile_roster_season_signatures($season_options);
            }

            $results['age_mismatches'] = $this->build_stats['age_mismatches'];
            $results['not_checked'] = $this->build_stats['not_checked'];

            $results['end_time'] = current_time('mysql');
            $results['duration'] = round(microtime(true) - $start_time, 2);

            $this->logger->info('Roster reconciliation completed', $results);

            return $results;

        } catch (\Exception $e) {
            $results['end_time'] = current_time('mysql');
            $results['duration'] = round(microtime(true) - $start_time, 2);
            $results['errors']++;
            $results['error_messages'][] = 'Reconciliation failed: ' . $e->getMessage();

            $this->logger->error('Roster reconciliation failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return $results;
        }
    }

    /**
     * Build roster from a single WooCommerce order
     * 
     * @param int $order_id WooCommerce order ID
     * @param array $options Build options
     * @return RostersCollection Collection of created/updated rosters
     */
    public function buildRosterFromOrder($order_id, array $options = []) {
        try {
            $this->logger->debug('Building roster from single order', [
                'order_id' => $order_id,
                'options' => $options
            ]);
            
            $options = array_merge([
                'validate_data' => true,
                'skip_duplicates' => true,
                'update_existing' => true
            ], $options);
            
            // Get order data
            $order = wc_get_order($order_id);
            if (!$order) {
                throw new \Exception("Order not found: {$order_id}");
            }
            
            // Validate order status
            if (!in_array($order->get_status(), ['completed', 'processing'], true)) {
                $this->logger->warning('Skipping order with invalid status', [
                    'order_id' => $order_id,
                    'status' => $order->get_status()
                ]);
                return new RostersCollection();
            }
            
            $rosters = $this->processOrderItems($order, $options);
            return $rosters;
            
        } catch (\Exception $e) {
            $this->logger->error('Failed to build roster from order', [
                'order_id' => $order_id,
                'error' => $e->getMessage()
            ]);
            
            return new RostersCollection();
        }
    }
    
    /**
     * Process orders in batches
     * 
     * @param array $options Processing options
     * @return array Build results
     */
    private function processOrdersInBatches(array $options) {
        $batch_size = $options['batch_size'];
        $offset = 0;
        $total_processed = 0;
        
        do {
            // Get batch of orders
            $orders = $this->getOrdersBatch($offset, $batch_size, $options);
            $batch_count = count($orders);
            
            if ($batch_count === 0) {
                break;
            }
            
            $this->logger->debug('Processing order batch', [
                'offset' => $offset,
                'batch_size' => $batch_count,
                'total_processed' => $total_processed
            ]);
            
            // Process each order in the batch
            foreach ($orders as $order_id) {
                $order = null;
                try {
                    $order = wc_get_order($order_id);
                    
                    if (!$order || !($order instanceof \WC_Order) || $order->get_type() !== 'shop_order') {
                        $this->build_stats['skipped_orders']++;
                        $this->logger->debug('Skipping non-shop-order', [
                            'order_id' => $order_id,
                            'type' => $order ? $order->get_type() : 'false/null'
                        ]);
                        unset($order);
                        continue;
                    }
                    
                    $this->processOrderItems($order, $options);
                    $this->build_stats['orders_processed']++;
                    $total_processed++;
                } catch (\Throwable $e) {
                    unset($order);
                    $this->rethrowIfRebuildAborted($e);
                    $this->build_stats['skipped_orders']++;
                    $this->build_stats['errors'][] = "Order {$order_id}: " . $e->getMessage();
                    $this->logger->error('Failed to process order in batch', [
                        'order_id' => $order_id,
                        'error' => $e->getMessage()
                    ]);
                }

                unset($order);
            }
            
            $offset += $batch_size;
            unset($orders);

            if ($batch_count >= $batch_size && function_exists('wp_cache_flush')) {
                wp_cache_flush();
            }

            // Memory cleanup
            if ($total_processed % 500 === 0) {
                $this->logger->info('Batch processing checkpoint', [
                    'processed' => $total_processed,
                    'memory_usage' => memory_get_usage(true)
                ]);
            }
            
        } while ($batch_count === $batch_size);
        
        $this->build_stats['end_time'] = microtime(true);
        
        $this->logger->info('Roster build process completed', $this->build_stats);
        
        return $this->build_stats;
    }
    
    /**
     * Get batch of order IDs
     * 
     * @param int $offset Offset for pagination
     * @param int $limit Batch size
     * @param array $options Query options
     * @return array Order IDs
     */
    private function getOrdersBatch($offset, $limit, array $options) {
        $args = [
            'limit' => $limit,
            'offset' => $offset,
            'status' => $options['order_statuses'],
            'type' => 'shop_order',
            'return' => 'ids',
            'orderby' => 'date',
            'order' => 'ASC',
            'suppress_filters' => true,
        ];
        
        // Add date range filter if specified
        if (!empty($options['date_range'])) {
            $args['date_created'] = $options['date_range'];
        }
        
        return wc_get_orders($args);
    }

    /**
     * @param mixed $ids
     * @return int[]
     */
    private function normalizeReconcileIdList($ids): array {
        if (!is_array($ids)) {
            if (is_string($ids) && $ids !== '') {
                $ids = preg_split('/[\s,]+/', $ids) ?: [];
            } elseif (is_numeric($ids)) {
                $ids = [(int) $ids];
            } else {
                return [];
            }
        }
        $out = [];
        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $out[$id] = $id;
            }
        }
        return array_values($out);
    }

    /**
     * @param object $wpdb
     * @param string $table
     * @param int[]  $product_ids
     * @return int[]
     */
    private function orderIdsForProductIds($wpdb, string $table, array $product_ids): array {
        $product_ids = array_values(array_filter(array_map('intval', $product_ids)));
        if ($product_ids === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($product_ids), '%d'));
        $sql = $wpdb->prepare(
            "SELECT DISTINCT order_id FROM {$table} WHERE product_id IN ({$placeholders}) AND order_id > 0",
            ...$product_ids
        );
        $rows = $wpdb->get_col($sql);
        return $this->normalizeReconcileIdList(is_array($rows) ? $rows : []);
    }

    /**
     * Paged shop_order IDs for reconcile (language-independent).
     *
     * @param int $offset
     * @param int $limit
     * @param array $options status, date_from, date_to, order_ids
     * @return int[]
     */
    private function getReconcileOrdersBatch($offset, $limit, array $options) {
        $scoped = $this->normalizeReconcileIdList($options['order_ids'] ?? []);
        if ($scoped !== []) {
            sort($scoped, SORT_NUMERIC);
            return array_slice($scoped, max(0, (int) $offset), max(1, (int) $limit));
        }

        $args = [
            'limit' => $limit,
            'offset' => $offset,
            'status' => $options['status'] ?? [],
            'type' => 'shop_order',
            'return' => 'ids',
            'orderby' => 'date',
            'order' => 'ASC',
            'suppress_filters' => true,
        ];

        $date_from = isset($options['date_from']) ? trim((string) $options['date_from']) : '';
        $date_to = isset($options['date_to']) ? trim((string) $options['date_to']) : '';
        if ($date_from !== '' || $date_to !== '') {
            $from = $date_from !== '' ? date('Y-m-d', strtotime($date_from)) : '';
            $to = $date_to !== '' ? date('Y-m-d', strtotime($date_to)) : '';
            if ($from !== '' && $to !== '') {
                $args['date_created'] = $from . '...' . $to;
            } elseif ($from !== '') {
                $args['date_created'] = '>=' . $from;
            } else {
                $args['date_created'] = '<=' . $to;
            }
        }

        $order_ids = wc_get_orders($args);
        return is_array($order_ids) ? $order_ids : [];
    }

    /**
     * Sync kept rows on a refunded/cancelled order to the order's status, at most once per order per reconcile run.
     *
     * @param int    $order_id
     * @param string $woo_status
     * @return void
     */
    private function syncKeptObsoleteOrderStatus(int $order_id, string $woo_status): void {
        if ($order_id <= 0 || isset($this->obsolete_reconcile_synced_order_ids[$order_id])) {
            return;
        }

        $normalized = RosterRefundService::normalizeWooOrderStatus($woo_status);
        if ($normalized === 'refunded') {
            $roster_status = Roster::STATUS_REFUNDED;
        } elseif ($normalized === 'cancelled') {
            $roster_status = Roster::STATUS_CANCELLED;
        } else {
            return;
        }

        $this->obsolete_reconcile_synced_order_ids[$order_id] = true;
        $updated = $this->roster_repository->syncOrderStatusForKeptRows($order_id, $roster_status);
        $this->reconcile_status_synced_total += $updated;
    }

    /**
     * True only when the stored line is confirmed gone from an order that loaded.
     *
     * Uses the row's denormalized order_id (never wc_get_order_id_by_order_item_id). A lookup
     * that returns nothing, or an order whose status is failed, is not proof the booking is
     * obsolete, so the row is kept and logged.
     */
    private function shouldDeleteObsoleteReconcileRow(int $order_item_id, int $stored_order_id): bool {
        $reason = $this->obsoleteRowReason($order_item_id, $stored_order_id);
        if ($reason === null) {
            return false;
        }
        if ($reason === 'order_not_found' || $reason === 'order_failed') {
            $message = $reason === 'order_not_found'
                ? 'Keeping roster row; order lookup failed'
                : 'Keeping roster row; order status is failed';
            $this->logger->warning($message, [
                'order_id' => $stored_order_id,
                'order_item_id' => $order_item_id,
            ]);
            return false;
        }

        return true;
    }

    /**
     * Page roster ids so reconcile does not hold one unbounded result set.
     *
     * Stops if a later page adds no new ids, so a driver that ignores LIMIT cannot loop.
     *
     * @param object $wpdb
     * @return array<int,int> order_item_id => stored order_id
     */
    private function loadReconcileExistingItemMap($wpdb, string $table, int $page_size): array {
        $map = [];
        $page_size = max(1, $page_size);
        $offset = 0;

        do {
            $sql = "SELECT order_item_id, order_id FROM {$table} ORDER BY order_item_id ASC LIMIT {$page_size} OFFSET {$offset}";
            $rows = $wpdb->get_results($sql, ARRAY_A);
            if (!is_array($rows) || $rows === []) {
                break;
            }

            $added = 0;
            foreach ($rows as $row) {
                $item_id = isset($row['order_item_id']) ? (int) $row['order_item_id'] : 0;
                if ($item_id <= 0 || isset($map[$item_id])) {
                    continue;
                }
                $map[$item_id] = isset($row['order_id']) ? (int) $row['order_id'] : 0;
                $added++;
            }

            $count = count($rows);
            unset($rows);
            if ($count >= $page_size && function_exists('wp_cache_flush')) {
                wp_cache_flush();
            }
            $offset += $page_size;
        } while ($count >= $page_size && $added > 0);

        return $map;
    }

    /**
     * Why a stored roster row no longer matches an active order line, or null when it still does
     * (or when that can't be decided). Used by Reconcile to delete, and by rebuilds to flag only.
     *
     * @return string|null order_not_found | order_failed | line_removed | null
     */
    private function obsoleteRowReason(int $order_item_id, int $stored_order_id): ?string {
        try {
            if ($order_item_id <= 0 || $stored_order_id <= 0) {
                return null;
            }

            if (!function_exists('wc_get_order')) {
                return null;
            }

            $order = wc_get_order($stored_order_id);
            if (!$order || !is_object($order) || !method_exists($order, 'get_status')) {
                return 'order_not_found';
            }

            $status = (string) $order->get_status();
            if (RosterRefundService::isFlaggedRowStatus($status)) {
                $this->syncKeptObsoleteOrderStatus($stored_order_id, $status);
                unset($order);
                return null;
            }

            $normalized = RosterRefundService::normalizeWooOrderStatus($status);
            if (in_array($normalized, ['refunded', 'cancelled'], true)) {
                $this->syncKeptObsoleteOrderStatus($stored_order_id, $status);
                unset($order);
                return null;
            }

            if (RosterRefundService::isInactiveRebuildOrderStatus($status)) {
                unset($order);
                return 'order_' . RosterRefundService::normalizeWooOrderStatus($status);
            }

            if (!method_exists($order, 'get_items')) {
                unset($order);
                $this->logger->warning('Keeping obsolete reconcile row; order line items unreadable', [
                    'order_id' => $stored_order_id,
                ]);
                return null;
            }

            $items = $order->get_items();
            unset($order);

            if (!is_array($items) || $items === []) {
                $this->logger->warning('Keeping obsolete reconcile row; order line items unreadable', [
                    'order_id' => $stored_order_id,
                ]);
                return null;
            }

            $line_still_on_order = array_key_exists($order_item_id, $items);

            return $line_still_on_order ? null : 'line_removed';
        } catch (\Throwable $e) {
            $this->logger->warning('Keeping obsolete reconcile row; order line items unreadable', [
                'order_id' => $stored_order_id,
            ]);
            return null;
        }
    }

    /**
     * Delete roster rows for an order line, with explicit failure handling for rebuild vs reconcile.
     *
     * @param int    $order_item_id
     * @param string $failure_mode One of DELETE_ORDER_ITEM_ABORT_RUN or DELETE_ORDER_ITEM_CONTINUE
     * @return int Rows deleted (0 when continue mode catches a failure)
     */
    private function deleteRosterRowByOrderItemId(int $order_item_id, string $failure_mode): int {
        try {
            $deleted_count = $this->roster_repository->deleteByOrderItemId($order_item_id);
            $this->logger->debug('Deleted obsolete roster entries', [
                'order_item_id' => $order_item_id,
                'deleted' => $deleted_count,
            ]);

            return $deleted_count;
        } catch (\Throwable $e) {
            if ($failure_mode === self::DELETE_ORDER_ITEM_ABORT_RUN) {
                $this->rethrowIfRebuildAborted($e);
                $message = "Failed to delete obsolete roster {$order_item_id}: {$e->getMessage()}";
                $this->build_stats['errors'][] = $message;
                $abort = new RosterRebuildAbortedException($message, 0, $e);
                $this->last_rebuild_abort_exception = $abort;
                throw $abort;
            }

            $message = "Failed to delete obsolete roster {$order_item_id}: {$e->getMessage()}";
            $this->build_stats['errors'][] = $message;
            $this->logger->error('Failed to delete obsolete roster entry', [
                'order_item_id' => $order_item_id,
                'error' => $e->getMessage(),
            ]);

            return 0;
        }
    }

    /**
     * Delete roster rows whose lines were not synced in this run, using reconcile obsolete rules.
     *
     * @param array<int,int> $existing_item_map order_item_id => stored order_id
     * @param int            $delete_batch_size
     * @param string         $failure_mode      DELETE_ORDER_ITEM_ABORT_RUN or DELETE_ORDER_ITEM_CONTINUE
     * @return int Rows deleted
     */
    private function deleteObsoleteReconcileRows(
        array &$existing_item_map,
        int $delete_batch_size = 200,
        string $failure_mode = self::DELETE_ORDER_ITEM_CONTINUE
    ): int {
        if ($existing_item_map === []) {
            return 0;
        }

        $this->obsolete_reconcile_synced_order_ids = [];
        $this->reconcile_status_synced_total = 0;
        $deleted_total = 0;
        $obsolete_ids = array_keys($existing_item_map);
        $delete_chunk_size = max(1, $delete_batch_size);

        for ($i = 0, $total = count($obsolete_ids); $i < $total; $i += $delete_chunk_size) {
            $chunk = array_slice($obsolete_ids, $i, $delete_chunk_size);
            foreach ($chunk as $obsolete_item_id) {
                $stored_order_id = isset($existing_item_map[$obsolete_item_id])
                    ? (int) $existing_item_map[$obsolete_item_id]
                    : 0;
                if (!$this->shouldDeleteObsoleteReconcileRow((int) $obsolete_item_id, $stored_order_id)) {
                    continue;
                }
                $deleted_total += $this->deleteRosterRowByOrderItemId((int) $obsolete_item_id, $failure_mode);
            }
            if ($i + $delete_chunk_size < $total && function_exists('wp_cache_flush')) {
                wp_cache_flush();
            }
        }

        return $deleted_total;
    }

    /**
     * @param array<string,mixed> $roster_data
     */
    private function recordAgeGroupBuildOutcome(array $roster_data): void {
        $dob = trim((string) ($roster_data['player_dob'] ?? $roster_data['dob'] ?? ''));
        $age_group = trim((string) ($roster_data['age_group'] ?? ''));
        $start_date = trim((string) ($roster_data['start_date'] ?? ''));
        $order_item_id = (int) ($roster_data['order_item_id'] ?? 0);
        $order_id = (int) ($roster_data['order_id'] ?? 0);

        $player = new Player([
            'customer_id' => (int) ($roster_data['customer_id'] ?? 0),
            'player_index' => (int) ($roster_data['player_index'] ?? 0),
            'first_name' => (string) ($roster_data['player_first_name'] ?? $roster_data['first_name'] ?? ''),
            'last_name' => (string) ($roster_data['player_last_name'] ?? $roster_data['last_name'] ?? ''),
            'dob' => $dob,
            'gender' => (string) ($roster_data['player_gender'] ?? $roster_data['gender'] ?? 'male'),
        ]);

        $status = $player->ageGroupStatusAt($age_group, $start_date !== '' ? $start_date : null);
        if ($status === 'not_checked') {
            $this->build_stats['not_checked']['count']++;
            if ($order_item_id > 0) {
                $this->build_stats['not_checked']['order_item_ids'][] = $order_item_id;
            }
            return;
        }

        if ($status === 'outside') {
            $this->build_stats['age_mismatches'][] = [
                'order_id' => $order_id,
                'order_item_id' => $order_item_id,
                'age_group' => $age_group,
                'age_at_start' => $player->getAgeAt($start_date),
            ];
        }
    }

    /**
     * @param array<int,array<string,mixed>> $age_mismatches
     */
    private function logRebuildAgeMismatchAdminEntry(array $age_mismatches): void {
        if ($age_mismatches === [] || !function_exists('intersoccer_roster_admin_log_insert')) {
            return;
        }

        $order_item_ids = [];
        foreach ($age_mismatches as $row) {
            $id = (int) ($row['order_item_id'] ?? 0);
            if ($id > 0) {
                $order_item_ids[] = $id;
            }
        }

        intersoccer_roster_admin_log_insert('rebuild_age_mismatch', '', [
            'mismatch_count' => count($age_mismatches),
            'order_item_ids' => $order_item_ids,
        ]);
    }

    /**
     * Rebuild-only: list rows that no longer match an active order line. Nothing is deleted.
     *
     * @param array<int,int> $item_map order_item_id => stored order_id
     */
    private function flagObsoleteRowsForReview(array $item_map): void {
        foreach ($item_map as $order_item_id => $stored_order_id) {
            $reason = $this->obsoleteRowReason((int) $order_item_id, (int) $stored_order_id);
            if ($reason !== null) {
                $this->recordRowForReview((int) $stored_order_id, (int) $order_item_id, $reason);
            }
        }
    }

    private function recordRowForReview(int $order_id, int $order_item_id, string $reason): void {
        $bucket = &$this->build_stats['rows_for_review'];
        $bucket['count']++;
        $bucket['by_reason'][$reason] = (int) ($bucket['by_reason'][$reason] ?? 0) + 1;
        if (count($bucket['rows']) < self::REVIEW_LIST_LIMIT) {
            $bucket['rows'][] = [
                'order_id' => $order_id,
                'order_item_id' => $order_item_id,
                'reason' => $reason,
            ];
        }
        unset($bucket);
        $this->logger->warning('Rebuild kept a roster row for review instead of deleting it', [
            'order_id' => $order_id,
            'order_item_id' => $order_item_id,
            'reason' => $reason,
        ]);
    }

    /**
     * Per-order rebuild: list this order's rows that no longer match a line (no delete).
     */
    private function flagObsoleteRowsForOrder(int $order_id): void {
        if ($order_id <= 0) {
            return;
        }

        $item_map = [];
        foreach ($this->roster_repository->where(['order_id' => $order_id]) as $roster_row) {
            $item_id = (int) ($roster_row->order_item_id ?? 0);
            if ($item_id > 0) {
                $item_map[$item_id] = $order_id;
            }
        }
        $this->flagObsoleteRowsForReview($item_map);
    }

    private function normalizeDriftValue(string $field, $value): string {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        if (is_object($value) && method_exists($value, 'format')) {
            return (string) $value->format('Y-m-d');
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        $value = trim((string) $value);
        if (in_array($field, ['start_date', 'end_date'], true) && $value !== '') {
            $ts = strtotime($value);
            return $ts ? gmdate('Y-m-d', $ts) : $value;
        }
        if (in_array($field, ['variation_id', 'product_id', 'girls_only'], true)) {
            return (string) (int) $value;
        }

        return $value;
    }

    /**
     * Diagnostics for a line that had no roster row (why past gaps happened).
     *
     * @param array $roster_data
     */
    private function recordCreatedRow(array $roster_data): void {
        $order_id = (int) ($roster_data['order_id'] ?? 0);
        $month = 'unknown';
        $status = 'unknown';
        $created_via = '';
        if ($order_id > 0 && function_exists('wc_get_order')) {
            try {
                $order = wc_get_order($order_id);
                if ($order && is_object($order)) {
                    if (method_exists($order, 'get_date_created') && $order->get_date_created()) {
                        $month = $order->get_date_created()->format('Y-m');
                    }
                    if (method_exists($order, 'get_status')) {
                        $status = (string) $order->get_status();
                    }
                    if (method_exists($order, 'get_created_via')) {
                        $created_via = (string) $order->get_created_via();
                    }
                }
            } catch (\Throwable $e) {
                // diagnostics only
            }
        }

        $product_id = (int) ($roster_data['product_id'] ?? 0);
        $variation_id = (int) ($roster_data['variation_id'] ?? 0);
        $product_missing = false;
        $variation_missing = false;
        if (function_exists('wc_get_product')) {
            try {
                $product_missing = $product_id <= 0 || !wc_get_product($product_id);
                $variation_missing = $variation_id > 0 && !wc_get_product($variation_id);
            } catch (\Throwable $e) {
                // diagnostics only
            }
        }

        $activity = (string) ($roster_data['activity_type'] ?? '');
        $age_group = (string) ($roster_data['age_group'] ?? '');
        $start_norm = $this->normalizeDriftValue('start_date', $roster_data['start_date'] ?? '');
        $start_month = $this->isEmptyRosterValue('start_date', $start_norm) ? 'none' : substr($start_norm, 0, 7);
        $season = (string) ($roster_data['season'] ?? '');
        $year_mismatch = $this->startYearNotInSeason($roster_data);
        $bucket = &$this->build_stats['created'];
        if ($year_mismatch) {
            $bucket['start_year_not_in_season']++;
        }
        $bucket['by_age_group'][$age_group] = (int) ($bucket['by_age_group'][$age_group] ?? 0) + 1;
        $bucket['by_start_month'][$start_month] = (int) ($bucket['by_start_month'][$start_month] ?? 0) + 1;
        $bucket['count']++;
        $bucket['by_order_month'][$month] = (int) ($bucket['by_order_month'][$month] ?? 0) + 1;
        $bucket['by_order_status'][$status] = (int) ($bucket['by_order_status'][$status] ?? 0) + 1;
        $bucket['by_activity_type'][$activity] = (int) ($bucket['by_activity_type'][$activity] ?? 0) + 1;
        if ($product_missing) {
            $bucket['product_missing']++;
        }
        if ($variation_missing) {
            $bucket['variation_missing']++;
        }
        if (count($bucket['rows']) < self::REVIEW_LIST_LIMIT) {
            $bucket['rows'][] = [
                'order_id' => $order_id,
                'order_item_id' => (int) ($roster_data['order_item_id'] ?? 0),
                'order_month' => $month,
                'order_status' => $status,
                'created_via' => $created_via,
                'activity_type' => $activity,
                'age_group' => (string) ($roster_data['age_group'] ?? ''),
                'start_date' => $this->normalizeDriftValue('start_date', $roster_data['start_date'] ?? ''),
                'season' => $season,
                'start_year_not_in_season' => $year_mismatch,
                'product_id' => $product_id,
                'variation_id' => $variation_id,
                'product_name' => (string) ($roster_data['product_name'] ?? ''),
                'product_missing' => $product_missing,
                'variation_missing' => $variation_missing,
            ];
        }
        unset($bucket);
    }

    private function startYearNotInSeason(array $roster_data): bool {
        $start = $this->normalizeDriftValue('start_date', $roster_data['start_date'] ?? '');
        if ($this->isEmptyRosterValue('start_date', $start)) {
            return false;
        }
        $program_year = function_exists('intersoccer_resolve_program_year')
            ? intersoccer_resolve_program_year(
                $roster_data,
                (int) ($roster_data['variation_id'] ?? 0),
                (int) ($roster_data['product_id'] ?? 0),
                ''
            )
            : null;
        if ($program_year !== null) {
            return substr($start, 0, 4) !== (string) (int) $program_year;
        }
        $season = (string) ($roster_data['season'] ?? '');
        if (!preg_match_all('/(?:19|20)\d{2}/', $season, $years) || empty($years[0])) {
            return false;
        }

        return !in_array(substr($start, 0, 4), $years[0], true);
    }

    /**
     * Whether the row would pass the model checks a real insert runs (age group skipped, as in rebuilds).
     *
     * @return string|null null when it would pass, otherwise the reason
     */
    private function wouldFailCreateValidation(array $roster_data): ?string {
        try {
            $data = $roster_data;
            unset($data['_skip_age_group_validation']);
            $roster = new Roster($data);
            $roster->setSkipAgeGroupValidation(true);
            $roster->validate();
            return null;
        } catch (ValidationException $e) {
            $fields = $e->hasValidationErrors() ? ': ' . implode(', ', array_keys($e->getValidationErrors())) : '';
            return $e->getMessage() . $fields;
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
    }

    private function recordHeldSuspectDateRow(array $roster_data): void {
        $order_item_id = (int) ($roster_data['order_item_id'] ?? 0);
        if (isset($this->held_undated_item_ids[$order_item_id])) {
            return;
        }
        $this->held_undated_item_ids[$order_item_id] = true;

        $bucket = &$this->build_stats['created']['held_suspect_dates'];
        $bucket['count']++;
        if (count($bucket['rows']) < self::REVIEW_LIST_LIMIT) {
            $bucket['rows'][] = [
                'order_id' => (int) ($roster_data['order_id'] ?? 0),
                'order_item_id' => $order_item_id,
                'product_id' => (int) ($roster_data['product_id'] ?? 0),
                'variation_id' => (int) ($roster_data['variation_id'] ?? 0),
                'product_name' => (string) ($roster_data['product_name'] ?? ''),
                'season' => (string) ($roster_data['season'] ?? ''),
                'start_date' => $this->normalizeDriftValue('start_date', $roster_data['start_date'] ?? ''),
                'end_date' => $this->normalizeDriftValue('end_date', $roster_data['end_date'] ?? ''),
            ];
        }
        unset($bucket);
    }

    /**
     * A missing line that a rebuild did not add because it has no start date, with where the
     * date was looked for: order-line date meta, camp schedule meta on the variation, camp terms.
     */
    private function recordHeldUndatedRow(array $roster_data): void {
        $order_item_id = (int) ($roster_data['order_item_id'] ?? 0);
        if (isset($this->held_undated_item_ids[$order_item_id])) {
            return;
        }
        $this->held_undated_item_ids[$order_item_id] = true;

        $line = [];
        if ($order_item_id > 0 && function_exists('wc_get_order_item_meta')) {
            foreach (['Start Date', 'End Date', 'Camp Start Date', 'Camp End Date', '_camp_start_date', 'Date de début', 'Startdatum', 'Camp Terms', 'Season'] as $key) {
                $value = wc_get_order_item_meta($order_item_id, $key, true);
                if (is_scalar($value) && trim((string) $value) !== '') {
                    $line[$key] = (string) $value;
                }
            }
        }
        $variation_id = (int) ($roster_data['variation_id'] ?? 0);
        $product_id = (int) ($roster_data['product_id'] ?? 0);
        $product_schedule = null;
        if ($product_id > 0 && function_exists('intersoccer_get_camp_schedule_meta')) {
            try {
                $product_schedule = intersoccer_get_camp_schedule_meta($product_id);
            } catch (\Throwable $e) {
                $product_schedule = null;
            }
        }
        $validation_failure = $this->wouldFailCreateValidation($roster_data);
        $variation_schedule = null;
        if ($variation_id > 0 && function_exists('intersoccer_get_camp_schedule_meta')) {
            try {
                $variation_schedule = intersoccer_get_camp_schedule_meta($variation_id);
            } catch (\Throwable $e) {
                $variation_schedule = null;
            }
        }
        $camp_terms = (string) ($roster_data['camp_terms'] ?? '');
        $season = (string) ($roster_data['season'] ?? '');
        $terms_parse = null;
        if ($camp_terms !== '' && function_exists('intersoccer_parse_camp_dates_fixed')) {
            try {
                $normalized_terms = function_exists('intersoccer_reports_normalize_camp_terms_for_dates')
                    ? intersoccer_reports_normalize_camp_terms_for_dates($camp_terms)
                    : $camp_terms;
                $parse_year = null;
                $prefer_program_year = false;
                if (function_exists('intersoccer_resolve_program_year')) {
                    $parse_year = intersoccer_resolve_program_year(
                        $roster_data,
                        $variation_id,
                        $product_id,
                        ''
                    );
                    $prefer_program_year = $parse_year !== null;
                }
                $terms_parse = array_slice((array) intersoccer_parse_camp_dates_fixed(
                    $normalized_terms,
                    $season,
                    $parse_year,
                    $prefer_program_year
                ), 0, 2);
            } catch (\Throwable $e) {
                $terms_parse = null;
            }
        }

        $found = [];
        if ($line !== []) {
            $found[] = 'line_meta';
        }
        if (!empty($variation_schedule['start'])) {
            $found[] = 'variation_schedule';
        }
        if (!empty($product_schedule['start'])) {
            $found[] = 'product_schedule';
        }
        if ($camp_terms !== '') {
            $found[] = 'camp_terms';
        }
        $found_key = $found === [] ? 'none' : implode('+', $found);

        $age_group = (string) ($roster_data['age_group'] ?? '');
        $activity = (string) ($roster_data['activity_type'] ?? '');
        $bucket = &$this->build_stats['created']['held_no_dates'];
        $bucket['count']++;
        $bucket['by_age_group'][$age_group] = (int) ($bucket['by_age_group'][$age_group] ?? 0) + 1;
        $bucket['by_activity_type'][$activity] = (int) ($bucket['by_activity_type'][$activity] ?? 0) + 1;
        if ($validation_failure !== null) {
            $bucket['would_fail_validation']++;
        }
        $bucket['by_date_source_found'][$found_key] = (int) ($bucket['by_date_source_found'][$found_key] ?? 0) + 1;
        if (count($bucket['rows']) < self::REVIEW_LIST_LIMIT) {
            $bucket['rows'][] = [
                'order_id' => (int) ($roster_data['order_id'] ?? 0),
                'order_item_id' => $order_item_id,
                'product_id' => $product_id,
                'variation_id' => $variation_id,
                'product_name' => (string) ($roster_data['product_name'] ?? ''),
                'activity_type' => $activity,
                'age_group' => $age_group,
                'would_fail_validation' => $validation_failure,
                'product_schedule' => $product_schedule,
                'camp_terms' => $camp_terms,
                'season' => $season,
                'line_date_meta' => $line,
                'variation_schedule' => $variation_schedule,
                'camp_terms_parse' => $terms_parse,
            ];
        }
        unset($bucket);
    }

    private function isEmptyRosterValue(string $field, string $normalized): bool {
        if ($normalized === '' || strcasecmp($normalized, 'N/A') === 0) {
            return true;
        }
        if (in_array($field, ['variation_id', 'product_id'], true) && $normalized === '0') {
            return true;
        }
        if (in_array($field, ['start_date', 'end_date'], true)
            && in_array($normalized, ['1970-01-01', '0000-00-00', '-0001-11-30'], true)) {
            return true;
        }

        return false;
    }

    /**
     * Compare an existing roster row with its order line.
     *
     * - fill: fields empty on the row and set on the line (safe to fill; times excluded);
     * - held_fill: empty-on-row fields not filled on purpose (times);
     * - conflicts: fields set on both sides with different values (reported, never applied).
     *
     * @param Roster $existing_roster
     * @param array  $roster_data Order-line-derived data
     * @return array{fill:array<string,mixed>,held_fill:string[],conflicts:string[]}
     */
    private function compareRowWithOrderLine($existing_roster, array $roster_data): array {
        $fill = [];
        $held_fill = [];
        $conflicts = [];
        foreach (self::DRIFT_FIELDS as $field) {
            if (!array_key_exists($field, $roster_data)) {
                continue;
            }
            $incoming = $this->normalizeDriftValue($field, $roster_data[$field]);
            if ($this->isEmptyRosterValue($field, $incoming)) {
                continue;
            }
            $stored = $this->normalizeDriftValue($field, $existing_roster->$field ?? '');
            if ($this->isEmptyRosterValue($field, $stored)) {
                if (in_array($field, self::FILLABLE_FIELDS, true)) {
                    $fill[$field] = $roster_data[$field];
                } else {
                    $held_fill[] = $field;
                }
                continue;
            }
            $same = in_array($field, self::CASE_INSENSITIVE_DRIFT_FIELDS, true)
                ? strcasecmp($stored, $incoming) === 0
                : $stored === $incoming;
            if (!$same) {
                $conflicts[] = $field;
            }
        }

        // Never fill one half of a date pair whose other half conflicts with the order line
        // (e.g. an office-edited start date): report it with the conflict instead.
        foreach ([['start_date', 'end_date'], ['end_date', 'start_date']] as [$half, $other]) {
            if (array_key_exists($half, $fill) && in_array($other, $conflicts, true)) {
                unset($fill[$half]);
                $conflicts[] = $half;
            }
        }

        return ['fill' => $fill, 'held_fill' => $held_fill, 'conflicts' => $conflicts];
    }

    /**
     * Report conflicts (never applied) and fill empty fields on an existing row.
     * Fills are written in a real run and rolled back with everything else in a dry run.
     *
     * @param Roster $existing_roster
     * @param array  $roster_data Order-line-derived data
     * @param array  $options
     * @return Roster The existing row, refreshed when a fill was written
     */
    private function reconcileExistingRowWithOrderLine($existing_roster, array $roster_data, array $options) {
        $diff = $this->compareRowWithOrderLine($existing_roster, $roster_data);
        $order_item_id = (int) ($roster_data['order_item_id'] ?? $existing_roster->order_item_id ?? 0);
        $order_id = (int) ($roster_data['order_id'] ?? $existing_roster->order_id ?? 0);

        if (in_array('times', $diff['held_fill'], true)) {
            $this->build_stats['row_fill']['held_times']++;
        }

        if ($diff['conflicts'] !== []) {
            $this->recordRowDrift($existing_roster, $roster_data, $diff['conflicts']);
        }

        if ($diff['fill'] === []) {
            return $existing_roster;
        }

        $fill_data = $diff['fill'];
        if (!empty($options['skip_age_group_validation'])) {
            $fill_data['_skip_age_group_validation'] = true;
        }
        try {
            // Validate only the filled fields: a legacy row missing e.g. customer_id or dob must not
            // block filling an unrelated empty field (#167 dry run: 33 failures on "customer_id, dob").
            $updated = $this->roster_repository->fillFields($existing_roster->id, $fill_data);
        } catch (\Throwable $e) {
            $reason = $e->getMessage() !== '' ? $e->getMessage() : get_class($e);
            $errors = [];
            if ($e instanceof ValidationException && $e->hasValidationErrors()) {
                $errors = $e->getValidationErrors();
                $reason .= ': ' . implode(', ', array_map('strval', array_keys($errors)));
            }
            $fill_bucket = &$this->build_stats['row_fill'];
            $fill_bucket['failed']++;
            $fill_bucket['failed_by_reason'][$reason] = (int) ($fill_bucket['failed_by_reason'][$reason] ?? 0) + 1;
            if (count($fill_bucket['failed_rows']) < self::REVIEW_LIST_LIMIT) {
                $values = [];
                foreach (['start_date', 'end_date'] as $date_field) {
                    $values[$date_field] = [
                        'roster' => $this->normalizeDriftValue($date_field, $existing_roster->$date_field ?? ''),
                        'order_line' => $this->normalizeDriftValue($date_field, $roster_data[$date_field] ?? ''),
                    ];
                }
                $fill_bucket['failed_rows'][] = [
                    'order_id' => $order_id,
                    'order_item_id' => $order_item_id,
                    'fields' => array_keys($diff['fill']),
                    'reason' => $e->getMessage(),
                    'validation_errors' => $errors,
                    'dates' => $values,
                ];
            }
            unset($fill_bucket);
            $this->logger->warning('Rebuild could not fill empty roster fields; row kept as it was', [
                'order_id' => $order_id,
                'order_item_id' => $order_item_id,
                'fields' => array_keys($diff['fill']),
                'error' => $e->getMessage(),
            ]);
            return $existing_roster;
        }

        $bucket = &$this->build_stats['row_fill'];
        $bucket['count']++;
        foreach (array_keys($diff['fill']) as $field) {
            $bucket['by_field'][$field] = (int) ($bucket['by_field'][$field] ?? 0) + 1;
        }
        if (count($bucket['rows']) < self::REVIEW_LIST_LIMIT) {
            $bucket['rows'][] = [
                'order_id' => $order_id,
                'order_item_id' => $order_item_id,
                'fields' => array_keys($diff['fill']),
            ];
        }
        unset($bucket);

        return $updated ?: $existing_roster;
    }

    /**
     * Record (do not apply) conflicting values between an existing roster row and its order line.
     * A row is counted as moved when the line carries the roster-move audit meta, or when the
     * row and line point at different variations.
     *
     * @param Roster   $existing_roster
     * @param array    $roster_data Order-line-derived data
     * @param string[] $changed Conflicting fields
     */
    private function recordRowDrift($existing_roster, array $roster_data, array $changed): void {
        if ($changed === []) {
            return;
        }

        $order_item_id = (int) ($roster_data['order_item_id'] ?? $existing_roster->order_item_id ?? 0);
        $moved = in_array('variation_id', $changed, true);
        if (!$moved && $order_item_id > 0 && function_exists('wc_get_order_item_meta')) {
            $moved = (int) wc_get_order_item_meta($order_item_id, '_intersoccer_roster_move_to_variation_id', true) > 0;
        }

        $bucket = &$this->build_stats['row_drift'];
        $bucket['count']++;
        $bucket[$moved ? 'moved' : 'not_moved']++;
        foreach ($changed as $field) {
            $bucket['by_field'][$field] = (int) ($bucket['by_field'][$field] ?? 0) + 1;
        }
        if (count($bucket['rows']) < self::REVIEW_LIST_LIMIT) {
            $entry = [
                'order_id' => (int) ($roster_data['order_id'] ?? $existing_roster->order_id ?? 0),
                'order_item_id' => $order_item_id,
                'moved' => $moved,
                'fields' => $changed,
            ];
            foreach ($changed as $field) {
                if (in_array($field, ['times', 'start_date', 'end_date', 'variation_id'], true)) {
                    $entry['values'][$field] = [
                        'roster' => $this->normalizeDriftValue($field, $existing_roster->$field ?? ''),
                        'order_line' => $this->normalizeDriftValue($field, $roster_data[$field] ?? ''),
                    ];
                }
            }
            if (in_array('times', $changed, true)) {
                $entry['times_trace'] = $this->currentTimesTrace($order_item_id);
            }
            $bucket['rows'][] = $entry;
        }
        unset($bucket);
    }

    /**
     * Where the order-line times value came from, plus the raw time-like line meta (diagnostics).
     *
     * @return array<string,mixed>
     */
    private function currentTimesTrace(int $order_item_id): array {
        $trace = $this->current_times_trace;
        $trace['line_meta'] = [];
        if ($order_item_id > 0 && function_exists('wc_get_order_item_meta')) {
            $all = wc_get_order_item_meta($order_item_id, '', false);
            if (is_array($all)) {
                foreach ($all as $key => $value) {
                    if (!is_string($key) || !preg_match('/time|heure|horaire|zeit/i', $key)) {
                        continue;
                    }
                    if (is_array($value)) {
                        $value = implode(' | ', array_map('strval', array_filter($value, 'is_scalar')));
                    }
                    $trace['line_meta'][$key] = (string) $value;
                }
            }
        }

        return $trace;
    }

    
    /**
     * Process items from a WooCommerce order
     * 
     * @param \WC_Order $order WooCommerce order instance
     * @param array $options Processing options
     * @return RostersCollection Collection of processed rosters
     */
    private function processOrderItems(\WC_Order $order, array $options) {
        $rosters = new RostersCollection();
        $order_id = $order->get_id();
        $customer_id = $order->get_customer_id();
        $this->current_order_unbuilt_line_items = 0;

        $item_count = count($order->get_items());
        $this->logger->debug('Processing order items', [
            'order_id' => $order_id,
            'customer_id' => $customer_id,
            'item_count' => $item_count
        ]);
        
        if (!$customer_id) {
            throw new \Exception("Order {$order_id} has no customer ID");
        }
        
        // Get customer players
        $customer_players = $this->player_repository->getPlayersByCustomerId($customer_id);
        
        // Get customer contact information
        $customer_data = $this->extractCustomerData($order);
        
        foreach ($order->get_items() as $item_id => $item) {
            try {
                $item_rosters = $this->processOrderItem(
                    $order, 
                    $item_id, 
                    $item, 
                    $customer_players, 
                    $customer_data, 
                    $options
                );

                $rosters = $rosters->merge($item_rosters);
                
            } catch (\Throwable $e) {
                $this->current_order_unbuilt_line_items++;
                $this->build_stats['validation_errors']++;
                $this->build_stats['errors'][] = "Order {$order_id}, Item {$item_id}: " . $e->getMessage();
                $this->recordLineError((int) $order_id, (int) $item_id, $e, '', null);
                
                $this->logger->error('Failed to process order item', [
                    'order_id' => $order_id,
                    'item_id' => $item_id,
                    'error' => $e->getMessage()
                ]);
            }
        }
        
        return $rosters;
    }
    
    /**
     * Process a single order item
     * 
     * @param \WC_Order $order WooCommerce order
     * @param int $item_id Order item ID
     * @param \WC_Order_Item_Product $item Order item
     * @param PlayersCollection $customer_players Customer's players
     * @param array $customer_data Customer contact data
     * @param array $options Processing options
     * @return RostersCollection Collection of rosters for this item
     */
    private function processOrderItem(
        \WC_Order $order, 
        $item_id, 
        \WC_Order_Item_Product $item, 
        PlayersCollection $customer_players, 
        array $customer_data, 
        array $options
    ) {
        $rosters = new RostersCollection();
        
        // Extract order item data
        $order_data = $this->extractOrderItemData($order, $item_id, $item);

        // Validate order item has required activity type
        if (empty($order_data['activity_type'])) {
            throw new ValidationException("Order item missing activity type");
        }
        
        // Get assigned players for this item (skip age/gender validation so explicit customer assignment is honoured on roster)
        $assigned_players = $this->player_matcher->getAssignedPlayers($item, $customer_players, ['skip_age_gender_validation' => true]);
        $assigned_count = $assigned_players->count();
        if ($assigned_players->isEmpty()) {
            $this->current_order_unbuilt_line_items++;
            $this->build_stats['warnings'][] = "Order {$order->get_id()}, Item {$item_id}: No assigned players found";
            $this->logger->warning('Order item has no assigned players', [
                'order_id' => $order->get_id(),
                'item_id' => $item_id
            ]);
            return $rosters;
        }
        
        // Create roster entry for each assigned player
        foreach ($assigned_players as $player) {
            $roster_data = null;
            try {
                $roster_data = $this->buildRosterData($order_data, $player, $customer_data);

                // Validate roster data
                if ($options['validate_data']) {
                    $this->validator->validateRosterData($roster_data);
                }
                
                // Create or update roster entry
                $roster = $this->createOrUpdateRoster($roster_data, $options);
                if ($roster) {
                    $rosters->add($roster);
                    $this->build_stats['players_processed']++;
                    if (is_array($this->full_rebuild_existing_item_map)) {
                        unset($this->full_rebuild_existing_item_map[(int) $item_id]);
                    }
                    if (!empty($options['skip_age_group_validation'])) {
                        $this->recordAgeGroupBuildOutcome($roster_data);
                    }
                    // One roster row per order line item (uniq_order_item_id).
                    break;
                }
                
            } catch (\Exception $e) {
                global $wpdb;
                $db_error = '';
                if ($e instanceof DatabaseException
                    && isset($wpdb)
                    && is_object($wpdb)
                    && isset($wpdb->last_error)
                    && $wpdb->last_error !== ''
                ) {
                    $db_error = (string) $wpdb->last_error;
                }
                $this->build_stats['validation_errors']++;
                $reason = $this->formatRosterFailureReason($e, $db_error);
                $this->build_stats['errors'][] = "Order {$order->get_id()}, item {$item_id}: {$reason}";
                $this->recordLineError((int) $order->get_id(), (int) $item_id, $e, $db_error, is_array($roster_data) ? $roster_data : null);

                $this->logger->error('Failed to create roster for player', [
                    'order_id' => $order->get_id(),
                    'order_item_id' => $item_id,
                    'reason' => $reason,
                ]);
            }
        }

        return $rosters;
    }
    
    /**
     * Extract order item data including metadata
     * 
     * @param \WC_Order $order WooCommerce order
     * @param int $item_id Order item ID
     * @param \WC_Order_Item_Product $item Order item
     * @return array Order item data
     */
    private function extractOrderItemData(\WC_Order $order, $item_id, \WC_Order_Item_Product $item) {
        $product = $item->get_product();
        $variation_id = $item->get_variation_id();
        
        // Base order data
        $order_data = [
            'order_id' => $order->get_id(),
            'order_item_id' => $item_id,
            'product_id' => $item->get_product_id(),
            'variation_id' => $variation_id ?: 0,
            'customer_id' => $order->get_customer_id(),
            'order_status' => $order->get_status(),
            'product_name' => ($product && is_object($product) && method_exists($product, 'get_name'))
                ? (string) $product->get_name()
                : (
                    !$product && (int) $item->get_product_id() <= 0 && is_callable([$item, 'get_name'])
                        ? (string) $item->get_name()
                        : ''
                ),
        ];
        $order_data['line_subtotal'] = 0.0;
        $order_data['line_total'] = 0.0;
        if (function_exists('wc_get_order_item_meta')) {
            $meta_sub = wc_get_order_item_meta($item_id, '_line_subtotal', true);
            $meta_tot = wc_get_order_item_meta($item_id, '_line_total', true);
            if ($meta_sub !== '' && $meta_sub !== null) {
                $order_data['line_subtotal'] = (float) $meta_sub;
            }
            if ($meta_tot !== '' && $meta_tot !== null) {
                $order_data['line_total'] = (float) $meta_tot;
            }
        }
        if ($order_data['line_subtotal'] === 0.0 && method_exists($item, 'get_subtotal')) {
            try {
                $order_data['line_subtotal'] = (float) $item->get_subtotal();
            } catch (\Throwable $e) {
                // Woo line mocks in unit tests may omit subtotal expectations.
            }
        }
        if ($order_data['line_total'] === 0.0 && method_exists($item, 'get_total')) {
            try {
                $order_data['line_total'] = (float) $item->get_total();
            } catch (\Throwable $e) {
                // Woo line mocks in unit tests may omit total expectations.
            }
        }
        $order_data['_catalog_product_resolved'] = (bool) ($product && is_object($product));
        // Recover missing product/variation ids from line-item meta for legacy/deleted product cases.
        if ((int) ($order_data['product_id'] ?? 0) <= 0) {
            $meta_product_id = function_exists('wc_get_order_item_meta')
                ? (int) wc_get_order_item_meta($item_id, '_product_id', true)
                : (int) $item->get_meta('_product_id', true);
            if ($meta_product_id > 0) {
                $order_data['product_id'] = $meta_product_id;
            }
        }
        if ((int) ($order_data['variation_id'] ?? 0) <= 0) {
            $meta_variation_id = function_exists('wc_get_order_item_meta')
                ? (int) wc_get_order_item_meta($item_id, '_variation_id', true)
                : (int) $item->get_meta('_variation_id', true);
            if ($meta_variation_id > 0) {
                $order_data['variation_id'] = $meta_variation_id;
            }
            if ((int) ($order_data['variation_id'] ?? 0) <= 0) {
                $meta_variation_id_alt = (int) $item->get_meta('Variation ID', true);
                if ($meta_variation_id_alt > 0) {
                    $order_data['variation_id'] = $meta_variation_id_alt;
                }
            }
            if ((int) ($order_data['variation_id'] ?? 0) <= 0) {
                $meta_variation_id_slug = (int) $item->get_meta('variation_id', true);
                if ($meta_variation_id_slug > 0) {
                    $order_data['variation_id'] = $meta_variation_id_slug;
                }
            }
        }
        if ((int) ($order_data['product_id'] ?? 0) <= 0 && (int) ($order_data['variation_id'] ?? 0) > 0) {
            $variation_product = wc_get_product((int) $order_data['variation_id']);
            if ($variation_product && method_exists($variation_product, 'get_parent_id')) {
                $parent_product_id = (int) $variation_product->get_parent_id();
                if ($parent_product_id > 0) {
                    $order_data['product_id'] = $parent_product_id;
                }
            }
            if ((int) ($order_data['product_id'] ?? 0) <= 0) {
                $wpdb = $this->database->get_wpdb();
                if ($wpdb) {
                    $variation_post_row = $wpdb->get_row($wpdb->prepare(
                        "SELECT ID, post_parent, post_type, post_status FROM {$wpdb->posts} WHERE ID = %d LIMIT 1",
                        (int) $order_data['variation_id']
                    ));
                    $parent_from_posts = (int) ($variation_post_row->post_parent ?? 0);
                    if ($parent_from_posts > 0) {
                        $order_data['product_id'] = $parent_from_posts;
                    }
                }
            }
        }
        // Extract metadata from order item
        $meta_data = $item->get_meta_data();
        $raw_activity_type = '';
        foreach ($meta_data as $meta) {
            $data = $meta->get_data();
            $raw_key = isset($data['key']) ? (string) $data['key'] : '';
            $value = $data['value'] ?? '';

            if ($raw_key === '') {
                continue;
            }

            $canonical_key = $this->normalizeOrderMetaKey($raw_key);
            $field_map = $this->getOrderMetaFieldMap();
            if (isset($field_map[$canonical_key])) {
                $field = $field_map[$canonical_key];

                if ($field === 'activity_type') {
                    $raw_activity_type = is_string($value) ? $value : (string) $value;
                    $order_data[$field] = $this->normalizeActivityTypeValue($value);
                } elseif ($field === 'booking_type') {
                    $order_data[$field] = $this->normalizeBookingTypeValue($value);
                } else {
                    $order_data[$field] = $value;
                }
                continue;
            }

            // Legacy support for keys stored using raw attribute slugs.
            if ($canonical_key === 'assigned_player' || $raw_key === 'assigned_player') {
                $order_data['player_index'] = $value;
            }
            if ($canonical_key === 'assigned_player_id' || $raw_key === 'assigned_player_id') {
                $order_data['player_id'] = $value;
            }
            // Language-neutral canonical keys (not in the display-label field map).
            if (function_exists('intersoccer_order_item_meta_key_is_canonical')
                && intersoccer_order_item_meta_key_is_canonical($raw_key)) {
                $order_data[$raw_key] = $value;
            }
        }

        if (function_exists('intersoccer_apply_order_item_attribute_meta_to_data')) {
            $order_data = intersoccer_apply_order_item_attribute_meta_to_data($order_data, $item);
        }
        if (function_exists('intersoccer_apply_canonical_order_item_meta_to_data')) {
            $order_data = intersoccer_apply_canonical_order_item_meta_to_data($order_data, $order_data);
        }

        // Single-day camps: never guess the booked days from the line's "Days of Week" meta (that
        // lists the camp's offered days, not the customer's choice). When Days Selected is empty the
        // row is stored with no selected days and flagged as days unknown (see buildEventDetails).

        // Extract additional data from product attributes
        if ($product && $variation_id) {
            $variation = wc_get_product($variation_id);
            if ($variation) {
                $attributes = $variation->get_attributes();
                foreach ($attributes as $attr_name => $attr_value) {
                    $clean_name = str_replace('pa_', '', $attr_name);
                    if (!isset($order_data[$clean_name])) {
                        $order_data[$clean_name] = $attr_value;
                    }
                }
            }
        }
        
        // Venue fallback: if venue was not set from meta (e.g. different locale key), use variation attribute
        if (empty($order_data['venue']) && !empty($order_data['intersoccer-venues'])) {
            $order_data['venue'] = $order_data['intersoccer-venues'];
        }
        // Course/camp fallbacks: variation attributes use hyphenated keys (e.g. course-day); ensure canonical keys are set so mixed-language orders get the same signature
        if (empty($order_data['course_day']) && !empty($order_data['course-day'])) {
            $order_data['course_day'] = $order_data['course-day'];
        }
        if (empty($order_data['course_times']) && !empty($order_data['course-times'])) {
            $order_data['course_times'] = $order_data['course-times'];
        }
        if (empty($order_data['camp_times']) && !empty($order_data['camp-times'])) {
            $order_data['camp_times'] = $order_data['camp-times'];
        }
        if (empty($order_data['event_type']) && !empty($order_data['camp-terms'])) {
            $order_data['event_type'] = $order_data['camp-terms'];
        }

        // Fallback: some orders miss explicit Activity Type meta; derive from product type so event
        // items (camp/course/tournament/birthday) are not dropped before roster creation.
        $derived_type = '';
        if (empty($order_data['activity_type']) && function_exists('intersoccer_get_product_type_safe')) {
            $derived_type = (string) intersoccer_get_product_type_safe(
                (int) ($order_data['product_id'] ?? 0),
                (int) ($order_data['variation_id'] ?? 0)
            );
            if (is_string($derived_type) && $derived_type !== '' && $derived_type !== 'unknown') {
                $derived_map = [
                    'camp' => 'Camp',
                    'course' => 'Course',
                    'tournament' => 'Tournament',
                    'birthday' => 'Birthday Party',
                ];
                if (isset($derived_map[$derived_type])) {
                    $order_data['activity_type'] = $derived_map[$derived_type];
                }
            }
        }
        if (empty($order_data['activity_type'])) {
            $has_course_shape = !empty($order_data['course_day'])
                || !empty($order_data['course_times'])
                || !empty($order_data['course-day'])
                || !empty($order_data['course-times'])
                || !empty($order_data['pa_course-day'])
                || !empty($order_data['pa_course-times']);
            $has_camp_shape = !empty($order_data['camp_times'])
                || !empty($order_data['camp-times'])
                || !empty($order_data['pa_camp-times'])
                || !empty($order_data['event_type'])
                || !empty($order_data['camp-terms'])
                || !empty($order_data['pa_camp-terms']);
            if ($has_course_shape && !$has_camp_shape) {
                $order_data['activity_type'] = 'Course';
            } elseif ($has_camp_shape && !$has_course_shape) {
                $order_data['activity_type'] = 'Camp';
            }
        }
        if (empty($order_data['activity_type'])) {
            $name = strtolower(trim((string) ($order_data['product_name'] ?? '')));
            if ($name !== '') {
                if (strpos($name, 'camp') !== false) {
                    $order_data['activity_type'] = 'Camp';
                } elseif (strpos($name, 'course') !== false) {
                    $order_data['activity_type'] = 'Course';
                } elseif (strpos($name, 'tournament') !== false) {
                    $order_data['activity_type'] = 'Tournament';
                }
            }
        }

        // Parse and validate dates
        $order_data = $this->parseDates($order_data);
        
        // Strip HTML from price meta and ensure numeric values for roster table
        foreach (['base_price', 'discount_amount'] as $price_key) {
            if (isset($order_data[$price_key]) && $order_data[$price_key] !== '' && $order_data[$price_key] !== null) {
                $val = $order_data[$price_key];
                if (!is_numeric($val)) {
                    $val = preg_replace('/[^0-9.]/', '', wp_strip_all_tags((string) $val));
                }
                $order_data[$price_key] = $val !== '' ? (float) $val : 0.0;
            }
        }
        if (!isset($order_data['final_price']) || $order_data['final_price'] === '') {
            $base = (float) ($order_data['base_price'] ?? 0);
            $disc = (float) ($order_data['discount_amount'] ?? 0);
            $order_data['final_price'] = max(0, $base - $disc);
        } else {
            $val = $order_data['final_price'];
            if (!is_numeric($val)) {
                $val = preg_replace('/[^0-9.]/', '', wp_strip_all_tags((string) $val));
            }
            $order_data['final_price'] = $val !== '' ? (float) $val : 0.0;
        }

        if (function_exists('intersoccer_resolve_roster_girls_only_flag')) {
            $order_data['girls_only'] = intersoccer_resolve_roster_girls_only_flag(array_merge($order_data, [
                'raw_activity_type' => $raw_activity_type !== ''
                    ? $raw_activity_type
                    : ($order_data['activity_type'] ?? ''),
            ]));
        } else {
            $order_data['girls_only'] = (int) ($order_data['girls_only'] ?? 0);
        }

        return $order_data;
    }

    /**
     * Normalize localized order metadata keys to their canonical English equivalents.
     *
     * @param string $raw_key Metadata key as stored on the order item.
     * @return string Canonical English key if detected, otherwise the original key.
     */
    private function normalizeOrderMetaKey(string $raw_key): string {
        if ($raw_key === '') {
            return $raw_key;
        }

        if (isset($this->order_meta_key_cache[$raw_key])) {
            return $this->order_meta_key_cache[$raw_key];
        }

        $comparison_value = $this->normalizeComparisonString($raw_key);

        foreach ($this->getOrderMetaKeyVariants() as $canonical => $variants) {
            if (in_array($comparison_value, $variants, true)) {
                $this->order_meta_key_cache[$raw_key] = $canonical;
                return $canonical;
            }
        }

        $this->order_meta_key_cache[$raw_key] = $raw_key;
        return $raw_key;
    }

    /**
     * Build and cache the list of known metadata key variants across languages.
     *
     * @return array<string,array<int,string>>
     */
    private function getOrderMetaKeyVariants(): array {
        if ($this->order_meta_key_variants !== null) {
            return $this->order_meta_key_variants;
        }
        if (!function_exists('intersoccer_order_meta_build_variants_array')) {
            $omk = dirname(__DIR__, 2) . '/includes/order-meta-keys.php';
            if (is_readable($omk)) {
                require_once $omk;
            }
        }
        if (function_exists('intersoccer_order_meta_build_variants_array')) {
            return $this->order_meta_key_variants = intersoccer_order_meta_build_variants_array();
        }

        $variants = [];
        foreach (array_keys($this->getOrderMetaFieldMap()) as $canonical) {
            $variants[$canonical] = [$this->normalizeComparisonString($canonical)];
        }
        if (function_exists('intersoccer_get_order_meta_manual_aliases')) {
            foreach (intersoccer_get_order_meta_manual_aliases() as $canonical => $aliases) {
                foreach ($aliases as $alias) {
                    $variants[$canonical][] = $this->normalizeComparisonString($alias);
                }
            }
        }
        foreach ($variants as &$variant_list) {
            $variant_list = array_values(array_unique(array_filter($variant_list)));
        }
        return $this->order_meta_key_variants = $variants;
    }

    /**
     * Normalize a string for reliable comparisons (lowercase, accent-free).
     *
     * @param string $value Input string.
     * @return string
     */
    private function normalizeComparisonString(string $value): string {
        if (function_exists('intersoccer_normalize_comparison_string')) {
            return intersoccer_normalize_comparison_string($value);
        }

        // Fallback to local implementation if legacy utils aren't loaded for some reason.
        $normalized = strtolower(trim($value));
        if (function_exists('remove_accents')) {
            $normalized = remove_accents($normalized);
        }
        $normalized = str_replace(['_', '-'], ' ', $normalized);
        $normalized = preg_replace('/[^a-z0-9\/ ]+/u', '', $normalized);
        $normalized = preg_replace('/\s+/', ' ', $normalized);
        return trim($normalized);
    }

    /**
     * Normalize activity type values across languages.
     *
     * @param mixed $value Raw value from order meta.
     * @return string Canonical activity type.
     */
    private function normalizeActivityTypeValue($value): string {
        if (!is_string($value) || $value === '') {
            return (string) $value;
        }

        $normalized = $this->normalizeComparisonString($value);

        $map = [
            'camp' => 'Camp',
            'cours' => 'Course',
            'course' => 'Course',
            'stage' => 'Course',
            'training' => 'Course',
            'anniversaire' => 'Birthday Party',
            'birthday' => 'Birthday Party',
            'birthday party' => 'Birthday Party',
        ];

        foreach ($map as $needle => $canonical) {
            if (strpos($normalized, $needle) !== false) {
                return $canonical;
            }
        }

        if (function_exists('intersoccer_canonical_activity_type_for_roster')) {
            return intersoccer_canonical_activity_type_for_roster($value);
        }

        return ucwords(trim($value));
    }
    
    /**
     * Normalize booking type to English for roster storage.
     *
     * @param mixed $value Raw value from order meta (e.g. "Journée complète", "Buchungstyp").
     * @return string Canonical English: "Full Week", "Single Day(s)", or "Full Term".
     */
    private function normalizeBookingTypeValue($value): string {
        if (!is_string($value) || $value === '') {
            return (string) $value;
        }
        if (function_exists('intersoccer_normalize_booking_type_for_storage')) {
            $label = intersoccer_normalize_booking_type_for_storage($value);
            if ($label !== 'Unknown' || in_array(trim($value), ['Full Week', 'Single Day(s)', 'Full Term'], true)) {
                return $label;
            }
        }
        return trim($value);
    }
    
    /**
     * Extract customer contact data.
     *
     * parent_first_name and parent_last_name are NOT NULL with no default.
     * Empty billing names fall back to the customer user name, then a placeholder,
     * so roster insert does not write NULL into those columns.
     *
     * @param \WC_Order $order WooCommerce order
     * @return array Customer data
     */
    private function extractCustomerData(\WC_Order $order) {
        $customer_id = (int) $order->get_customer_id();
        $order_id = (int) $order->get_id();

        $billing_first = $order->get_billing_first_name();
        $first_name = trim((string) $billing_first);
        if ($first_name === '') {
            $from_user = '';
            if ($customer_id > 0) {
                $from_user = trim((string) get_user_meta($customer_id, 'first_name', true));
            }
            $first_name = $from_user !== '' ? $from_user : 'Unknown';
            $this->logger->warning('Roster parent name fallback applied', [
                'order_id' => $order_id,
                'column' => 'parent_first_name',
                'source' => $from_user !== '' ? 'user_first_name' : 'unknown',
            ]);
        } else {
            $first_name = (string) $billing_first;
        }

        $billing_last = $order->get_billing_last_name();
        $last_name = trim((string) $billing_last);
        if ($last_name === '') {
            $from_user = '';
            if ($customer_id > 0) {
                $from_user = trim((string) get_user_meta($customer_id, 'last_name', true));
            }
            $last_name = $from_user !== '' ? $from_user : 'Unknown';
            $this->logger->warning('Roster parent name fallback applied', [
                'order_id' => $order_id,
                'column' => 'parent_last_name',
                'source' => $from_user !== '' ? 'user_last_name' : 'unknown',
            ]);
        } else {
            $last_name = (string) $billing_last;
        }

        return [
            'email' => $order->get_billing_email(),
            'phone' => $order->get_billing_phone(),
            'first_name' => $first_name,
            'last_name' => $last_name,
            'emergency_contact' => $order->get_billing_first_name() . ' ' . $order->get_billing_last_name(),
            'emergency_phone' => $order->get_billing_phone()
        ];
    }
    
    /**
     * Build complete roster data from order and player data
     * 
     * @param array $order_data Order item data
     * @param Player $player Player instance
     * @param array $customer_data Customer contact data
     * @return array Complete roster data
     */
    private function buildRosterData(array $order_data, Player $player, array $customer_data) {
        $player_first = trim((string) $player->first_name);
        $player_last = trim((string) $player->last_name);
        if ($player_first === '' && $player_last === '' && !empty($order_data['assigned_attendee'])) {
            if (function_exists('intersoccer_roster_parse_attendee_display_name')) {
                $parsed = intersoccer_roster_parse_attendee_display_name((string) $order_data['assigned_attendee']);
                $player_first = $parsed['first_name'];
                $player_last = $parsed['last_name'];
            }
        }

        // Merge all data sources — prefer keep columns (data-model); mirror to drop via apply_canonical_write_fields.
        $selected_days_raw = isset($order_data['selected_days']) ? (is_array($order_data['selected_days']) ? implode(', ', $order_data['selected_days']) : $order_data['selected_days']) : '';
        $roster_data = array_merge($order_data, [
            // Player data (keep + transitional drop keys)
            'player_index' => $player->player_index,
            'player_first_name' => $player_first,
            'player_last_name' => $player_last,
            'player_dob' => $player->dob,
            'player_gender' => $player->gender,
            'player_medical' => $player->medical_conditions,
            'first_name' => $player_first,
            'last_name' => $player_last,
            'dob' => $player->dob,
            'gender' => $player->gender,
            'medical_conditions' => $player->medical_conditions,
            'dietary_needs' => $player->dietary_needs,
            'avs_number' => substr((string) (($player->avs_number && trim((string) $player->avs_number) !== '') ? $player->avs_number : 'N/A'), 0, 50),

            // Customer contact data (parent = billing contact)
            'parent_email' => $customer_data['email'],
            'parent_phone' => $customer_data['phone'],
            'parent_first_name' => $customer_data['first_name'] ?? '',
            'parent_last_name' => $customer_data['last_name'] ?? '',
            'emergency_contact' => $player->emergency_contact ?: $customer_data['emergency_contact'],
            'emergency_phone' => $player->emergency_phone ?: $customer_data['emergency_phone'],
            
            // Times/term/days for DB columns (keep: times, camp_terms, selected_days)
            'times' => $order_data['camp_times'] ?? $order_data['course_times'] ?? '',
            'camp_terms' => $order_data['camp_terms'] ?? '',
            'selected_days' => $selected_days_raw,
            'days_selected' => $selected_days_raw,
        ]);

        // Set age from DOB when available (so roster table and details page show correct age)
        if (!empty($roster_data['dob']) && $roster_data['dob'] !== '1970-01-01') {
            $refDate = !empty($roster_data['start_date']) && $roster_data['start_date'] !== '1970-01-01'
                ? $roster_data['start_date']
                : date('Y-m-d');
            $roster_data['age'] = $this->computeAgeFromDob($roster_data['dob'], $refDate);
        }

        $this->current_times_trace = [
            'camp_times' => (string) ($order_data['camp_times'] ?? ''),
            'course_times' => (string) ($order_data['course_times'] ?? ''),
            'from_line' => (string) ($roster_data['times'] ?? ''),
        ];

        if (function_exists('intersoccer_roster_sync_product_ids_from_order_line')) {
            $roster_data = intersoccer_roster_sync_product_ids_from_order_line($roster_data);
        }
        if (function_exists('intersoccer_roster_canonicalize_row_product_ids')) {
            $roster_data = intersoccer_roster_canonicalize_row_product_ids($roster_data);
        }
        if (function_exists('intersoccer_roster_backfill_facets_from_variation')) {
            $roster_data = intersoccer_roster_backfill_facets_from_variation($roster_data);
        }
        if (function_exists('intersoccer_roster_backfill_facets_from_order_item_meta')) {
            $roster_data = intersoccer_roster_backfill_facets_from_order_item_meta($roster_data);
        }

        if (function_exists('intersoccer_migration_roster_row_needs_blank_fill_from_variation')
            && intersoccer_migration_roster_row_needs_blank_fill_from_variation($roster_data)
            && function_exists('wc_get_product')
            && function_exists('intersoccer_migration_apply_blank_roster_fill_from_variation')) {
            $fill_variation_id = (int) ($roster_data['variation_id'] ?? 0);
            if ($fill_variation_id > 0) {
                $variation_for_fill = wc_get_product($fill_variation_id);
                if ($variation_for_fill instanceof \WC_Product_Variation) {
                    $roster_data = intersoccer_migration_apply_blank_roster_fill_from_variation(
                        $roster_data,
                        $variation_for_fill
                    );
                }
            }
        }

        $this->current_times_trace['after_backfill'] = (string) ($roster_data['times'] ?? '');

        // Normalize event data to English for consistent storage
        // This ensures all roster entries are stored in English regardless of order language
        if (!empty($roster_data['activity_type'])) {
            $event_data_to_normalize = [
                'activity_type' => $roster_data['activity_type'] ?? '',
                'venue' => $roster_data['venue'] ?? '',
                'age_group' => $roster_data['age_group'] ?? '',
                'camp_terms' => $roster_data['camp_terms'] ?? $roster_data['event_type'] ?? '',
                'course_day' => $roster_data['course_day'] ?? '',
                'times' => $roster_data['times'] ?? '',
                'season' => $roster_data['season'] ?? '',
                'girls_only' => $roster_data['girls_only'] ?? 0,
                'city' => $roster_data['city'] ?? '',
                'canton_region' => $roster_data['canton_region'] ?? '',
                'product_id' => $roster_data['product_id'] ?? 0,
                'variation_id' => $roster_data['variation_id'] ?? 0,
                'start_date' => $roster_data['start_date'] ?? '', // Include date for tournament signature generation
                'program_year' => $roster_data['program_year'] ?? ($order_data['program_year'] ?? ''),
                'Year' => $order_data['Year'] ?? ($roster_data['Year'] ?? ''),
                'pa_program-year' => $order_data['pa_program-year'] ?? ($roster_data['pa_program-year'] ?? ''),
                'attribute_pa_program-year' => $order_data['attribute_pa_program-year'] ?? ($roster_data['attribute_pa_program-year'] ?? ''),
                'Program Year' => $order_data['Program Year'] ?? '',
            ];
            
            // Use legacy normalization function to get English term names (not slugs)
            // This matches the behavior of the legacy code path
            if (function_exists('intersoccer_normalize_event_data_for_signature')) {
                $normalized_event_data = intersoccer_normalize_event_data_for_signature($event_data_to_normalize);
            } else {
                // Fallback to OOP normalization if legacy function not available
                $normalized_event_data = $this->signature_generator->normalize($event_data_to_normalize);
            }
            
            // Add start_date back to normalized data for signature generation (normalization doesn't modify dates)
            $normalized_event_data['start_date'] = $roster_data['start_date'] ?? '';
            
            // Use normalized values for storage (may be slugs from OOP normalizer)
            // Resolve to English (default-language) term names for consistent roster display
            $roster_data['venue'] = $this->termNameForStorage($normalized_event_data['venue'] ?? $roster_data['venue'] ?? '', 'pa_intersoccer-venues');
            $roster_data['age_group'] = $this->termNameForStorage($normalized_event_data['age_group'] ?? $roster_data['age_group'] ?? '', 'pa_age-group');
            $roster_data['camp_terms'] = $this->termNameForStorage($normalized_event_data['camp_terms'] ?? $roster_data['camp_terms'] ?? '', 'pa_camp-terms');
            $roster_data['course_day'] = $this->termNameForStorage($normalized_event_data['course_day'] ?? $roster_data['course_day'] ?? '', 'pa_course-day');
            $roster_data['times'] = $this->termNameForStorage($normalized_event_data['times'] ?? $roster_data['times'] ?? '', 'pa_camp-times', 'pa_course-times');
            $season_fallback = $normalized_event_data['season'] ?? $roster_data['season'] ?? '';
            $roster_data['season'] = function_exists('intersoccer_roster_season_name_for_storage')
                ? intersoccer_roster_season_name_for_storage($event_data_to_normalize, $season_fallback)
                : $season_fallback;
            $roster_data['city'] = $this->termNameForStorage($normalized_event_data['city'] ?? $roster_data['city'] ?? '', 'pa_city');
            $roster_data['canton_region'] = $this->termNameForStorage($normalized_event_data['canton_region'] ?? $roster_data['canton_region'] ?? '', 'pa_canton-region');
            $raw_activity = $normalized_event_data['activity_type'] ?? $roster_data['activity_type'] ?? '';
            $roster_data['activity_type'] = function_exists('intersoccer_canonical_activity_type_for_roster')
                ? intersoccer_canonical_activity_type_for_roster($raw_activity)
                : $raw_activity;

            $activity_for_term = strtolower(trim((string) ($roster_data['activity_type'] ?? '')));
            $camp_term_value = trim((string) ($roster_data['camp_terms'] ?? ''));
            $course_day_value = trim((string) ($roster_data['course_day'] ?? ''));
            if ($activity_for_term === 'camp') {
                $roster_data['term'] = $camp_term_value;
            } elseif ($activity_for_term === 'course') {
                $roster_data['term'] = $course_day_value;
            } else {
                $roster_data['term'] = $camp_term_value !== '' ? $camp_term_value : $course_day_value;
            }

            // Generate event signature from original facet payload (wrapper normalizes internally).
            $roster_data['event_signature'] = function_exists('intersoccer_event_signature_from_event_data')
                ? intersoccer_event_signature_from_event_data($event_data_to_normalize)
                : $this->signature_generator->generate($event_data_to_normalize);
        } else {
            $camp_raw = trim((string) ($order_data['camp_terms'] ?? $order_data['event_type'] ?? ''));
            $course_raw = trim((string) ($order_data['course_day'] ?? ''));
            if ($camp_raw !== '') {
                $roster_data['term'] = $this->termNameForStorage($camp_raw, 'pa_camp-terms');
            } elseif ($course_raw !== '') {
                $roster_data['term'] = $this->termNameForStorage($course_raw, 'pa_course-day');
            } else {
                $roster_data['term'] = '';
            }
        }

        // Camps: English weekday list + day_presence JSON (canonical storage for roster UI and reports).
        $activity_lower = strtolower(trim((string) ($roster_data['activity_type'] ?? '')));
        if ($activity_lower === 'camp') {
            $sel_raw = trim((string) ($roster_data['selected_days'] ?? ''));
            if ($sel_raw === '' && !empty($roster_data['days_selected'])) {
                $ds = $roster_data['days_selected'];
                $roster_data['selected_days'] = is_array($ds) ? implode(', ', $ds) : trim((string) $ds);
            }
            if (trim((string) ($roster_data['selected_days'] ?? '')) === '' && !empty($roster_data['event_details'])) {
                $ed = $roster_data['event_details'];
                if (is_string($ed)) {
                    $ed = json_decode($ed, true);
                }
                if (is_array($ed) && !empty($ed['selected_days'])) {
                    $v = $ed['selected_days'];
                    $roster_data['selected_days'] = is_array($v) ? implode(', ', $v) : trim((string) $v);
                }
            }
            $roster_data['selected_days'] = $this->normalizeSelectedDaysToEnglish($roster_data['selected_days'] ?? '');
            $roster_data['days_selected'] = $roster_data['selected_days'];
            if (function_exists('intersoccer_compute_day_presence')) {
                $computed_day_presence = intersoccer_compute_day_presence(
                    $roster_data['booking_type'] ?? '',
                    $roster_data['selected_days'] ?? ''
                );
                $roster_data['day_presence'] = wp_json_encode($computed_day_presence);
            }
        }
        
        if (empty($roster_data['_catalog_product_resolved']) && function_exists('wc_get_product')) {
            $pid = (int) ($roster_data['product_id'] ?? 0);
            $vid = (int) ($roster_data['variation_id'] ?? 0);
            $roster_data['_catalog_product_resolved'] = (bool) (($vid > 0 && wc_get_product($vid))
                || ($pid > 0 && wc_get_product($pid)));
        }
        $catalog_resolved = !empty($roster_data['_catalog_product_resolved']);
        $roster_data['product_deleted'] = $catalog_resolved
            ? false
            : $this->orderLineProductDeletedFromCatalog($roster_data);
        if (!empty($roster_data['product_deleted'])) {
            $this->logger->error('Roster row built for deleted catalogue product', [
                'product_id' => (int) ($roster_data['product_id'] ?? 0),
                'variation_id' => (int) ($roster_data['variation_id'] ?? 0),
            ]);
            $english = $this->resolveEnglishProductNameForDeletedLine($roster_data);
            if (!empty($english['product_name'])) {
                $roster_data['product_name'] = $english['product_name'];
            }
            if (!empty($english['name_not_english'])) {
                $roster_data['_name_not_english'] = true;
            }
        }

        // Parse event details from various sources
        $roster_data['event_details'] = $this->buildEventDetails($roster_data);
        $roster_data['event_details'] = $this->applyUnderAgeAtStartToEventDetails($roster_data);
        $roster_data['event_details'] = $this->applyBuyClubToEventDetails($roster_data['event_details'], $roster_data);
        if (empty($roster_data['product_deleted'])) {
            $ed = $roster_data['event_details'];
            if (is_string($ed)) {
                $ed = json_decode($ed, true) ?: [];
            }
            if (is_array($ed)) {
                unset($ed['product_deleted']);
                $roster_data['event_details'] = $ed;
            }
        }

        if (function_exists('intersoccer_roster_backfill_player_name_fields')) {
            $roster_data = intersoccer_roster_backfill_player_name_fields($roster_data);
        }

        if (function_exists('intersoccer_apply_late_pickup_to_roster_data')) {
            $roster_data = intersoccer_apply_late_pickup_to_roster_data($roster_data);
        }

        $roster_data['girls_only'] = (int) ($roster_data['girls_only'] ?? 0);

            if (function_exists('intersoccer_roster_apply_canonical_write_fields')) {
                $roster_data = intersoccer_roster_apply_canonical_write_fields($roster_data);
            }

        $this->current_times_trace['stored_as'] = (string) ($roster_data['times'] ?? '');

        $roster_data = $this->truncateEventTypeForStorage($roster_data);

        $storage_source = $roster_data;
        unset($storage_source['program_year'], $storage_source['start_date'], $storage_source['end_date']);
        $roster_data['program_year'] = function_exists('intersoccer_roster_program_year_for_storage')
            ? intersoccer_roster_program_year_for_storage(
                $storage_source,
                (int) ($roster_data['variation_id'] ?? 0),
                (int) ($roster_data['product_id'] ?? 0),
                (string) ($roster_data['season'] ?? '')
            )
            : null;

        return $roster_data;
    }

    /** event_type is varchar(191) (schema 2.4.0). */
    private const EVENT_TYPE_MAX_LENGTH = 191;

    /**
     * event_type receives the order line's "Camp Terms" label, which can exceed the column (e.g. 352
     * characters for multi-week labels), and the insert then fails. Truncate it to the column width,
     * multibyte-safe, after the event signature was computed so grouping is unchanged. The full label
     * stays on the order line; the truncation is reported (truncated) for the dry run.
     */
    private function truncateEventTypeForStorage(array $roster_data): array {
        if (!isset($roster_data['event_type']) || !is_string($roster_data['event_type'])) {
            return $roster_data;
        }
        $value = $roster_data['event_type'];
        $length = function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
        if ($length <= self::EVENT_TYPE_MAX_LENGTH) {
            return $roster_data;
        }

        $roster_data['event_type'] = function_exists('mb_substr')
            ? mb_substr($value, 0, self::EVENT_TYPE_MAX_LENGTH, 'UTF-8')
            : substr($value, 0, self::EVENT_TYPE_MAX_LENGTH);

        $camp_terms = trim((string) ($roster_data['camp_terms'] ?? ''));
        $bucket = &$this->build_stats['truncated'];
        $bucket['count']++;
        $bucket['by_field']['event_type'] = (int) ($bucket['by_field']['event_type'] ?? 0) + 1;
        if (count($bucket['rows']) < self::REVIEW_LIST_LIMIT) {
            $bucket['rows'][] = [
                'order_id' => (int) ($roster_data['order_id'] ?? 0),
                'order_item_id' => (int) ($roster_data['order_item_id'] ?? 0),
                'field' => 'event_type',
                'original_length' => $length,
                'stored_length' => self::EVENT_TYPE_MAX_LENGTH,
                'camp_terms_holds_full_value' => $camp_terms !== '' && $camp_terms === trim($value),
            ];
        }
        unset($bucket);

        return $roster_data;
    }
    
    /**
     * Get English (default-language) term name for roster storage.
     * Ensures all roster fields are stored in English regardless of order language.
     *
     * @param string $value Term slug or name (any language)
     * @param string $taxonomy Primary taxonomy (e.g. pa_intersoccer-venues)
     * @param string|null $alt_taxonomy Optional second taxonomy to try (e.g. pa_course-times for times)
     * @return string English term name or original value if not resolved
     */
    /** Taxonomies whose stored term name is mapped to the WPML default-language term. */
    private const DEFAULT_LANGUAGE_TERM_TAXONOMIES = ['pa_course-day'];

    /**
     * Resolve a term from a slug or label in any language, then return the name of its WPML
     * default-language translation. Null when no term matches.
     *
     * The lookup runs with WPML switched to "all" languages, because a French or German term is not
     * found while the default language is active; wpml_object_id then maps the term to the default
     * language. Without WPML, wpml_object_id returns the same ID and the term's own name is used.
     */
    private function defaultLanguageTermName(string $value, string $taxonomy): ?string {
        $value = trim($value);
        if ($value === '' || strcasecmp($value, 'N/A') === 0 || !function_exists('get_term_by')) {
            return null;
        }

        $previous_language = function_exists('apply_filters') ? apply_filters('wpml_current_language', null) : null;
        $switched = false;
        if (function_exists('do_action') && is_string($previous_language) && $previous_language !== '') {
            do_action('wpml_switch_language', 'all');
            $switched = true;
        }
        try {
            $lower = function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
            $slug = function_exists('sanitize_title') ? sanitize_title($value) : preg_replace('/\s+/', '-', $lower);
            $term = get_term_by('slug', $slug, $taxonomy);
            if (!$term || is_wp_error($term)) {
                $term = get_term_by('name', $value, $taxonomy);
            }
            if ((!$term || is_wp_error($term)) && $lower !== $value) {
                $term = get_term_by('name', $lower, $taxonomy);
            }
        } finally {
            if ($switched) {
                do_action('wpml_switch_language', $previous_language);
            }
        }
        if (!$term || is_wp_error($term) || empty($term->term_id)) {
            return null;
        }

        $default_language = function_exists('apply_filters') ? apply_filters('wpml_default_language', null) : null;
        if (!is_string($default_language) || $default_language === '') {
            $default_language = 'en';
        }
        $default_id = (int) apply_filters('wpml_object_id', (int) $term->term_id, $taxonomy, true, $default_language);
        if ($default_id > 0 && $default_id !== (int) $term->term_id && function_exists('get_term')) {
            $default_term = get_term($default_id, $taxonomy);
            if ($default_term && !is_wp_error($default_term) && !empty($default_term->name)) {
                return (string) $default_term->name;
            }
        }

        return !empty($term->name) ? (string) $term->name : null;
    }

    /**
     * Normalize selected camp days to English weekday names (comma-separated) for storage.
     *
     * @param array|string|null $value Raw meta (array or string).
     * @return string
     */
    private function normalizeSelectedDaysToEnglish($value) {
        if ($value === null || $value === '') {
            return '';
        }
        if (is_array($value)) {
            $parts = $value;
        } else {
            $parts = preg_split('/[,;\/|\s]+/u', (string) $value) ?: [];
        }
        $out = [];
        foreach ($parts as $p) {
            $p = trim((string) $p);
            if ($p === '') {
                continue;
            }
            $c = function_exists('intersoccer_normalize_weekday_token') ? intersoccer_normalize_weekday_token($p) : null;
            if ($c) {
                $out[] = $c;
            }
        }
        $out = array_unique($out);
        $normalized_days = implode(', ', $out);
        return $normalized_days;
    }

    private function termNameForStorage($value, $taxonomy, $alt_taxonomy = null) {
        if ($value === '' || $value === null) {
            return '';
        }
        // Course days: store the default-language (English) term so FR/DE orders match the
        // course_day filter (e.g. "dimanche" / "Sonntag" -> "Sunday").
        if (in_array($taxonomy, self::DEFAULT_LANGUAGE_TERM_TAXONOMIES, true)) {
            $english = $this->defaultLanguageTermName((string) $value, (string) $taxonomy);
            if ($english !== null) {
                return $english;
            }
            // Missing FR/DE course-day term translations: still store English weekday.
            if ($taxonomy === 'pa_course-day' && function_exists('intersoccer_normalize_weekday_token')) {
                $weekday = intersoccer_normalize_weekday_token((string) $value);
                if ($weekday) {
                    return $weekday;
                }
            }
        }
        if (function_exists('intersoccer_get_term_name')) {
            $name = intersoccer_get_term_name($value, $taxonomy);
            if ($name !== 'N/A') {
                return $name;
            }
            if ($alt_taxonomy !== null) {
                $name = intersoccer_get_term_name($value, $alt_taxonomy);
                if ($name !== 'N/A') {
                    return $name;
                }
            }
        }
        if ($taxonomy === 'pa_course-day' && function_exists('intersoccer_normalize_weekday_token')) {
            $weekday = intersoccer_normalize_weekday_token((string) $value);
            if ($weekday) {
                return $weekday;
            }
        }
        return (string) $value;
    }

    /**
     * Compute age in years from date of birth and a reference date.
     *
     * @param string $dob Date of birth (Y-m-d)
     * @param string $refDate Reference date (Y-m-d), e.g. event start or today
     * @return int Age in years
     */
    private function computeAgeFromDob($dob, $refDate) {
        if (empty($dob) || empty($refDate)) {
            return 0;
        }
        try {
            $birth = new \DateTime($dob);
            $ref = new \DateTime($refDate);
            $interval = $birth->diff($ref);
            return max(0, (int) $interval->y);
        } catch (\Exception $e) {
            return 0;
        }
    }

    /**
     * Build event details JSON from roster data
     * 
     * @param array $roster_data Roster data
     * @return array Event details
     */
    private function buildEventDetails(array $roster_data) {
        $details = [];
        
        // Add relevant details based on activity type (normalized activity is lowercase).
        if (!empty($roster_data['activity_type'])) {
            $at = strtolower(trim((string) $roster_data['activity_type']));
            switch ($at) {
                case 'camp':
                    $details = [
                        'camp_terms' => $roster_data['event_type'] ?? null,
                        'camp_times' => $roster_data['camp_times'] ?? null,
                        'booking_type' => $roster_data['booking_type'] ?? null,
                        'selected_days' => $roster_data['selected_days'] ?? null
                    ];
                    if (function_exists('intersoccer_roster_days_unknown')
                        && intersoccer_roster_days_unknown($roster_data['booking_type'] ?? '', $roster_data['selected_days'] ?? '')) {
                        $details['days_unknown'] = true;
                    }
                    break;
                    
                case 'course':
                    $details = [
                        'course_day' => $roster_data['course_day'] ?? null,
                        'course_times' => $roster_data['course_times'] ?? null,
                        'booking_type' => $roster_data['booking_type'] ?? null
                    ];
                    break;
                    
                case 'birthday':
                case 'birthday party':
                    $details = [
                        'party_date' => $roster_data['start_date'] ?? null,
                        'party_time' => $roster_data['camp_times'] ?? $roster_data['course_times'] ?? null
                    ];
                    break;
            }
        }
        
        // Add common details
        $details['season'] = $roster_data['season'] ?? null;
        $details['region'] = $roster_data['region'] ?? null;
        $details['city'] = $roster_data['city'] ?? null;
        $details['discount_applied'] = $roster_data['discount_applied'] ?? null;

        if (!empty($roster_data['product_deleted'])) {
            $details['product_deleted'] = true;
        }
        if (!empty($roster_data['_name_not_english'])) {
            $details['name_not_english'] = true;
        }

        return array_filter($details); // Remove null values
    }

    /**
     * Flag BuyClub lines on event_details using the shared reports helper.
     *
     * @param array|string|null $details
     * @return array|string|null
     */
    private function applyBuyClubToEventDetails($details, array $roster_data) {
        if (is_string($details)) {
            $decoded = json_decode($details, true);
            $details = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($details)) {
            $details = [];
        }
        $line_subtotal = (float) ($roster_data['line_subtotal'] ?? 0);
        $line_total = (float) ($roster_data['line_total'] ?? 0);
        $order_id = (int) ($roster_data['order_id'] ?? 0);
        if (function_exists('intersoccer_reports_line_is_buyclub')
            && intersoccer_reports_line_is_buyclub($line_subtotal, $line_total, $order_id)) {
            $details['is_buyclub'] = true;
        }

        return $details;
    }

    /** @var array<string,int>|null roster column => varchar width, read once per run for line errors */
    private $roster_column_widths = null;

    private function rosterColumnWidth(string $column): ?int {
        if ($this->roster_column_widths === null) {
            $this->roster_column_widths = [];
            try {
                $wpdb = $this->database->get_wpdb();
                $rows = $wpdb->get_results('DESCRIBE ' . $wpdb->prefix . 'intersoccer_rosters', ARRAY_A);
                foreach ((array) $rows as $row) {
                    if (isset($row['Field'], $row['Type']) && preg_match('/^(?:var)?char\((\d+)\)/i', (string) $row['Type'], $m)) {
                        $this->roster_column_widths[(string) $row['Field']] = (int) $m[1];
                    }
                }
            } catch (\Throwable $e) {
                // diagnostics only
            }
        }

        return $this->roster_column_widths[$column] ?? null;
    }

    /**
     * Structured record of a line that could not be written (line_errors), for the dry-run report.
     * Values are never copied; for a "too long" error only the value's length and the column width.
     */
    private function recordLineError(int $order_id, int $order_item_id, ?\Throwable $e, string $db_error, ?array $roster_data): void {
        $entry = [
            'order_id' => $order_id,
            'order_item_id' => $order_item_id,
            'error' => $e ? (new \ReflectionClass($e))->getShortName() : 'insert_failed',
            'message' => $e ? $e->getMessage() : '',
        ];
        $reason = $entry['error'];

        if ($e instanceof ValidationException) {
            $errors = $e->hasValidationErrors() ? $e->getValidationErrors() : [];
            if ($errors !== []) {
                $entry['validation_errors'] = $errors;
                $reason .= ': ' . implode(', ', array_map('strval', array_keys($errors)));
            } elseif ($e->getMessage() !== '' && $e->getMessage() !== 'Model validation failed') {
                $reason .= ': ' . $e->getMessage();
            }
            if (isset($errors['activity_type']) && is_array($roster_data)) {
                $entry['activity_type'] = (string) ($roster_data['activity_type'] ?? '');
            }
        }

        if ($db_error !== '' && preg_match("/Data too long for column '([A-Za-z0-9_]+)'/", $db_error, $m)) {
            $column = $m[1];
            $value = is_array($roster_data) && array_key_exists($column, $roster_data) ? (string) $roster_data[$column] : null;
            $width = $this->rosterColumnWidth($column);
            $length = $value !== null ? (function_exists('mb_strlen') ? mb_strlen($value) : strlen($value)) : null;
            $entry['too_long'] = [
                'column' => $column,
                'value_length' => $length,
                'column_width' => $width,
                // Below the 191 that schema 2.4.0 sets: the column was never widened on this site.
                'column_narrower_than_schema' => $width !== null && $width < 191,
            ];
            $reason = 'Data too long for column ' . $column;
        } elseif ($db_error !== '') {
            $reason .= ': ' . $this->sanitizeMysqlErrorForLog($db_error);
        }

        $bucket = &$this->build_stats['line_errors'];
        $bucket['count']++;
        $bucket['by_reason'][$reason] = (int) ($bucket['by_reason'][$reason] ?? 0) + 1;
        if (count($bucket['rows']) < self::REVIEW_LIST_LIMIT) {
            $bucket['rows'][] = $entry;
        }
        unset($bucket);
    }

    private function recordRosterInsertFailure(int $order_id, int $order_item_id, string $reason): void {
        $this->build_stats['validation_errors']++;
        $this->build_stats['errors'][] = "Order {$order_id}, item {$order_item_id}: {$reason}";
        $this->logger->error('Roster insert failed', [
            'order_id' => $order_id,
            'order_item_id' => $order_item_id,
            'reason' => $reason,
        ]);
    }

    /**
     * Prefer English / default-language product title for deleted catalogue lines.
     *
     * @return array{product_name:string,name_not_english:bool}
     */
    private function resolveEnglishProductNameForDeletedLine(array $roster_data): array {
        $stored = trim((string) ($roster_data['product_name'] ?? ''));
        $variation_id = (int) ($roster_data['variation_id'] ?? 0);
        $product_id = (int) ($roster_data['product_id'] ?? 0);
        $lookup_id = $variation_id > 0 ? $variation_id : $product_id;
        if ($stored === '' && $lookup_id <= 0 && $product_id <= 0) {
            return ['product_name' => '', 'name_not_english' => true];
        }
        if ($stored === '') {
            if (function_exists('intersoccer_get_english_product_name')) {
                $english = trim((string) intersoccer_get_english_product_name('', $lookup_id));
                if ($english !== '' && $english !== 'N/A') {
                    return ['product_name' => $english, 'name_not_english' => false];
                }
            }
            if ($product_id > 0) {
                return [
                    'product_name' => 'Deleted product #' . $product_id,
                    'name_not_english' => true,
                ];
            }
            return ['product_name' => '', 'name_not_english' => true];
        }
        if (function_exists('intersoccer_get_english_product_name')) {
            $english = trim((string) intersoccer_get_english_product_name($stored, $lookup_id));
            if ($english !== '' && $english !== 'N/A' && $english !== $stored) {
                return ['product_name' => $english, 'name_not_english' => false];
            }
        }
        $default_lang = function_exists('apply_filters') ? apply_filters('wpml_default_language', null) : null;
        $wpml_resolved = false;
        if ($lookup_id > 0 && !empty($default_lang) && function_exists('apply_filters')) {
            $canon = (int) apply_filters('wpml_object_id', $lookup_id, 'product', true, $default_lang);
            if ($canon > 0 && function_exists('wc_get_product')) {
                $product = wc_get_product($canon);
                if ($product && method_exists($product, 'get_name')) {
                    $title = trim((string) $product->get_name());
                    if ($title !== '') {
                        $wpml_resolved = true;
                        if ($title !== $stored) {
                            return ['product_name' => $title, 'name_not_english' => false];
                        }
                    }
                }
            }
        }
        $english_confirmed = $wpml_resolved && $stored !== '';
        return [
            'product_name' => $stored,
            'name_not_english' => $stored !== '' && !$english_confirmed,
        ];
    }

    /**
     * Safe roster failure reason for logs/stats (no row values or exception message text).
     */
    private function formatRosterFailureReason(\Throwable $e, string $db_error = ''): string {
        $class = (new \ReflectionClass($e))->getShortName();
        if ($db_error !== '') {
            return $class . ': ' . $this->sanitizeMysqlErrorForLog($db_error);
        }
        if ($e instanceof DatabaseException) {
            return $class;
        }
        return $class;
    }

    private function sanitizeMysqlErrorForLog(string $db_error): string {
        $sanitized = preg_replace("/'[^']*'/", "'?'", $db_error);
        if ($sanitized === null) {
            return 'database_error';
        }
        $sanitized = preg_replace('/"[^"]*"/', '"?"', $sanitized);
        return $sanitized !== null && $sanitized !== '' ? $sanitized : 'database_error';
    }

    /**
     * Whether the catalogue no longer has the product/variation stored on the order line.
     */
    private function orderLineProductDeletedFromCatalog(array $roster_data): bool {
        if (!empty($roster_data['_catalog_product_resolved'])) {
            return false;
        }
        $product_id = (int) ($roster_data['product_id'] ?? 0);
        $variation_id = (int) ($roster_data['variation_id'] ?? 0);
        if ($product_id <= 0 && $variation_id <= 0) {
            return false;
        }
        if (!function_exists('wc_get_product')) {
            return false;
        }
        if ($variation_id > 0) {
            $variation = wc_get_product($variation_id);
            if ($variation) {
                return false;
            }
        }
        if ($product_id > 0) {
            $product = wc_get_product($product_id);
            if ($product) {
                return $variation_id > 0 && !wc_get_product($variation_id);
            }
        }
        return true;
    }

    /**
     * @param array $roster_data
     * @return array|string|null
     */
    private function applyUnderAgeAtStartToEventDetails(array $roster_data) {
        $details = $roster_data['event_details'] ?? [];
        if (is_string($details)) {
            $decoded = json_decode($details, true);
            $details = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($details)) {
            $details = [];
        }
        if (!$this->rosterRowIsUnderMinAgeAtStart($roster_data)) {
            return $details;
        }
        $details['under_age_at_start'] = true;

        return $details;
    }

    private function rosterRowIsUnderMinAgeAtStart(array $roster_data): bool {
        $dob = trim((string) ($roster_data['player_dob'] ?? $roster_data['dob'] ?? ''));
        $age_group = trim((string) ($roster_data['age_group'] ?? ''));
        $start_date = trim((string) ($roster_data['start_date'] ?? ''));
        if ($dob === '' || $age_group === '' || $start_date === '') {
            return false;
        }

        $player = new Player([
            'customer_id' => (int) ($roster_data['customer_id'] ?? 0),
            'player_index' => (int) ($roster_data['player_index'] ?? 0),
            'first_name' => (string) ($roster_data['player_first_name'] ?? $roster_data['first_name'] ?? ''),
            'last_name' => (string) ($roster_data['player_last_name'] ?? $roster_data['last_name'] ?? ''),
            'dob' => $dob,
            'gender' => (string) ($roster_data['player_gender'] ?? $roster_data['gender'] ?? ''),
        ]);

        return $player->isBelowMinAgeForAgeGroupAt($age_group, $start_date);
    }
    
    /**
     * Raw tournament date values in priority order: variation (slug, then term name), parent product,
     * then the order line's labels.
     *
     * @return array<string,string> source => raw value
     */
    private function tournamentDateCandidates(array $data): array {
        $candidates = [];
        $variation_id = (int) ($data['variation_id'] ?? 0);
        $product_id = (int) ($data['product_id'] ?? 0);
        try {
            if ($variation_id > 0) {
                if (function_exists('get_post_meta')) {
                    $slug = get_post_meta($variation_id, 'attribute_pa_date', true);
                    if (is_string($slug) && trim($slug) !== '') {
                        $candidates['variation:attribute_pa_date'] = trim($slug);
                    }
                }
                $variation = function_exists('wc_get_product') ? wc_get_product($variation_id) : null;
                if ($variation && method_exists($variation, 'get_attribute')) {
                    foreach (['pa_date', 'Date'] as $attr) {
                        $value = $variation->get_attribute($attr);
                        if (is_string($value) && trim($value) !== '') {
                            $candidates['variation:' . $attr] = trim($value);
                        }
                    }
                }
            }
            if ($product_id > 0 && function_exists('wc_get_product')) {
                $product = wc_get_product($product_id);
                if ($product && method_exists($product, 'get_attribute')) {
                    foreach (['pa_date', 'Date'] as $attr) {
                        $value = $product->get_attribute($attr);
                        if (is_string($value) && trim($value) !== '') {
                            $candidates['product:' . $attr] = trim($value);
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            // fall through to the order line
        }
        foreach (['pa_date', 'date', 'Date'] as $key) {
            if (isset($data[$key]) && is_scalar($data[$key]) && trim((string) $data[$key]) !== '') {
                $candidates['line:' . $key] = trim((string) $data[$key]);
            }
        }
        // No field map carries the line's date, so read it from the order item meta directly.
        $order_item_id = (int) ($data['order_item_id'] ?? 0);
        if ($order_item_id > 0 && function_exists('wc_get_order_item_meta')) {
            foreach (['pa_date', 'Date', 'Datum'] as $key) {
                if (isset($candidates['line:' . $key])) {
                    continue;
                }
                $value = wc_get_order_item_meta($order_item_id, $key, true);
                if (is_scalar($value) && trim((string) $value) !== '') {
                    $candidates['line:' . $key] = trim((string) $value);
                }
            }
        }

        return $candidates;
    }

    /**
     * @param array<string,string> $candidates source => raw value
     * @return array{0:?string,1:?string} [Y-m-d or null, source]
     */
    private function firstParsableEventDate(array $candidates): array {
        foreach ($candidates as $source => $raw) {
            $ymd = $this->parseEventDateStrict($raw);
            if ($ymd !== null) {
                return [$ymd, $source];
            }
        }

        return [null, null];
    }

    /**
     * Parse a single event date written in English, French or German, as a label ("Samedi 14 mars
     * 2026", "Samstag, 14. März 2026") or a slug ("saturday-14-march-2026"). A four-digit year is
     * required: a value without one is not guessed.
     */
    private function parseEventDateStrict(string $raw): ?string {
        $value = trim($raw);
        if ($value === '') {
            return null;
        }
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $value, $m)) {
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]) : null;
        }
        if (preg_match('/^(\d{1,2})[\/.](\d{1,2})[\/.](\d{4})$/', $value, $m)) {
            // Swiss/European day-first order.
            return checkdate((int) $m[2], (int) $m[1], (int) $m[3]) ? sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]) : null;
        }

        $text = function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
        if (strpos($text, ' ') === false && strpos($text, '-') !== false) {
            $text = str_replace('-', ' ', $text); // slug form
        }
        $text = str_replace([',', '.'], ' ', $text);
        $weekdays = 'monday|tuesday|wednesday|thursday|friday|saturday|sunday|lundi|mardi|mercredi|jeudi|vendredi|samedi|dimanche|montag|dienstag|mittwoch|donnerstag|freitag|samstag|sonnabend|sonntag';
        $text = preg_replace('/\b(' . $weekdays . ')\b/u', ' ', $text);
        $months = [
            'january' => 1, 'janvier' => 1, 'januar' => 1, 'jänner' => 1,
            'february' => 2, 'février' => 2, 'fevrier' => 2, 'februar' => 2,
            'march' => 3, 'mars' => 3, 'märz' => 3, 'maerz' => 3, 'marz' => 3,
            'april' => 4, 'avril' => 4,
            'may' => 5, 'mai' => 5,
            'june' => 6, 'juin' => 6, 'juni' => 6,
            'july' => 7, 'juillet' => 7, 'juli' => 7,
            'august' => 8, 'août' => 8, 'aout' => 8,
            'september' => 9, 'septembre' => 9,
            'october' => 10, 'octobre' => 10, 'oktober' => 10,
            'november' => 11, 'novembre' => 11,
            'december' => 12, 'décembre' => 12, 'decembre' => 12, 'dezember' => 12,
        ];
        $tokens = preg_split('/\s+/u', trim((string) $text)) ?: [];
        $day = $month = $year = null;
        foreach ($tokens as $token) {
            if ($token === '' || $token === 'er' || $token === '1er') {
                if ($token === '1er' && $day === null) {
                    $day = 1;
                }
                continue;
            }
            if (isset($months[$token])) {
                $month = $month ?? $months[$token];
            } elseif (preg_match('/^\d{4}$/', $token)) {
                $year = $year ?? (int) $token;
            } elseif (preg_match('/^(\d{1,2})(st|nd|rd|th)?$/', $token, $m)) {
                $day = $day ?? (int) $m[1];
            }
        }
        if ($day === null || $month === null || $year === null || !checkdate($month, $day, $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    /**
     * Parse and validate dates in roster data
     * 
     * @param array $data Data with potential date fields
     * @return array Data with parsed dates
     */
    private function parseDates(array $data) {
        // Tournaments: one date, from the variation's pa_date first (the product's date field), then the
        // parent product, then the order line's "Date" label (order language). The first value that
        // parses wins; a label that does not parse no longer hides the variation's date (#167).
        if (!empty($data['activity_type']) && strtolower((string) $data['activity_type']) === 'tournament') {
            $candidates = $this->tournamentDateCandidates($data);
            [$parsed_date, $source] = $this->firstParsableEventDate($candidates);
            if ($parsed_date !== null) {
                $data['start_date'] = $parsed_date;
                $data['end_date'] = $parsed_date;
                $this->logger->debug('Extracted tournament date', ['source' => $source, 'parsed_date' => $parsed_date]);
            } elseif ($candidates !== []) {
                $bucket = &$this->build_stats['unparsed_event_dates'];
                $bucket['count']++;
                if (count($bucket['rows']) < self::REVIEW_LIST_LIMIT) {
                    $bucket['rows'][] = [
                        'order_item_id' => (int) ($data['order_item_id'] ?? 0),
                        'variation_id' => (int) ($data['variation_id'] ?? 0),
                        'values' => $candidates,
                    ];
                }
                unset($bucket);
            }
        }

        $date_fields = ['start_date', 'end_date'];
        
        foreach ($date_fields as $field) {
            if (!empty($data[$field])) {
                // Try to parse various date formats
                $parsed_date = $this->parseDate($data[$field]);
                if ($parsed_date) {
                    $data[$field] = $parsed_date;
                } else {
                    $raw_value = (string) $data[$field];
                    unset($data[$field]); // Remove unparseable dates
                    $this->build_stats['warnings'][] = "Could not parse date: {$raw_value}";
                }
            }
        }

        $needs_camp_dates = empty($data['start_date']) || $data['start_date'] === '1970-01-01';
        if ($needs_camp_dates && !empty($data['camp_start_date'])) {
            $parsed_camp = $this->parseDate($data['camp_start_date']);
            if ($parsed_camp && $parsed_camp !== '1970-01-01') {
                $data['start_date'] = $parsed_camp;
                if (empty($data['end_date']) || $data['end_date'] === '1970-01-01') {
                    $camp_end = !empty($data['camp_end_date']) ? $this->parseDate($data['camp_end_date']) : null;
                    $data['end_date'] = ($camp_end && $camp_end !== '1970-01-01') ? $camp_end : $parsed_camp;
                }
            }
        }
        if ((empty($data['start_date']) || $data['start_date'] === '1970-01-01')
            && function_exists('intersoccer_reports_resolve_camp_schedule')) {
            $camp_terms = $data['camp_terms'] ?? $data['event_type'] ?? '';
            $season = $data['season'] ?? '';
            $order_item_id = isset($data['order_item_id']) ? (int) $data['order_item_id'] : 0;
            $variation_id = (int) ($data['variation_id'] ?? 0);
            list($resolved_start, $resolved_end) = intersoccer_reports_resolve_camp_schedule(
                $variation_id,
                $order_item_id > 0 ? $order_item_id : null,
                (string) $camp_terms,
                (string) $season
            );
            if (!empty($resolved_start) && $resolved_start !== '1970-01-01') {
                $data['start_date'] = $resolved_start;
                if (!empty($resolved_end) && $resolved_end !== '1970-01-01') {
                    $data['end_date'] = $resolved_end;
                } elseif (empty($data['end_date']) || $data['end_date'] === '1970-01-01') {
                    $data['end_date'] = $resolved_start;
                }
            }
        }

        foreach (['start_date', 'end_date'] as $date_key) {
            if (isset($data[$date_key]) && $data[$date_key] === '1970-01-01') {
                unset($data[$date_key]);
            }
        }
        
        return $data;
    }
    
    /**
     * Parse date string into Y-m-d format
     * 
     * Uses the unified date parser function for consistency across the plugin.
     * 
     * @param string $date_string Date string
     * @return string|null Parsed date or null
     */
    private function parseDate($date_string) {
        // Use the unified date parser function
        if (function_exists('intersoccer_parse_date_unified')) {
            return intersoccer_parse_date_unified($date_string, 'RosterBuilder');
        }
        
        // Fallback to basic parsing if function not available (shouldn't happen)
        $formats = [
            'Y-m-d',
            'd/m/Y',
            'm/d/Y',
            'd-m-Y',
            'm-d-Y',
            'Y/m/d'
        ];
        
        foreach ($formats as $format) {
            $date = \DateTime::createFromFormat($format, $date_string);
            if ($date && $date->format($format) === $date_string) {
                return $date->format('Y-m-d');
            }
        }
        
        // Try strtotime as fallback
        $timestamp = strtotime($date_string);
        if ($timestamp !== false) {
            return date('Y-m-d', $timestamp);
        }
        
        return null;
    }
    
    /**
     * Create or update roster entry
     * 
     * @param array $roster_data Complete roster data
     * @param array $options Processing options
     * @return Roster|null Created or updated roster
     */
    private function createOrUpdateRoster(array $roster_data, array $options) {
        $roster_data = $this->ensureRosterProductIds($roster_data);

        // Check for existing roster
        $existing_roster = null;
        if ($options['skip_duplicates'] || $options['update_existing']) {
            $existing_roster = $this->findExistingRoster($roster_data);
        }
        
        if ($existing_roster) {
            if ($options['skip_duplicates'] && !$options['update_existing']) {
                if (!empty($options['report_drift'])) {
                    $existing_roster = $this->reconcileExistingRowWithOrderLine($existing_roster, $roster_data, $options);
                }
                $this->logger->debug('Skipping duplicate roster entry', [
                    'existing_id' => $existing_roster->id,
                    'order_id' => $roster_data['order_id']
                ]);
                return $existing_roster;
            }
            
            if ($options['update_existing']) {
                $roster_data = $this->preserveExistingRosterFields($existing_roster, $roster_data);
                $roster_data = $this->ensureRosterProductIds($roster_data);
                // Do not update closed or past events (avoids re-opening rosters for staff reconciliation)
                $is_closed = isset($existing_roster->event_completed) && (int) $existing_roster->event_completed === 1;
                $end_date = isset($existing_roster->end_date) ? $existing_roster->end_date : null;
                if ($end_date instanceof \DateTimeInterface) {
                    $end_date = $end_date->format('Y-m-d');
                } elseif (is_object($end_date) && method_exists($end_date, 'format')) {
                    $end_date = $end_date->format('Y-m-d');
                } elseif ($end_date !== null && $end_date !== '') {
                    $end_date = (string) $end_date;
                }
                $is_past = $end_date !== null && $end_date !== '' && $end_date < date('Y-m-d');
                $update_past_events = !empty($options['update_past_events']);
                if ($is_closed || (!$update_past_events && $is_past)) {
                    $this->logger->debug('Skipping update for closed or past event roster', [
                        'existing_id' => $existing_roster->id,
                        'order_id' => $roster_data['order_id'],
                        'event_completed' => $existing_roster->event_completed ?? null,
                        'end_date' => $end_date
                    ]);
                    return $existing_roster;
                }
                // Preserve event_completed status if it was set to 1 (closed)
                // Also check if any roster with the same event_signature is marked as completed
                $event_signature_completed = false;
                if (!empty($roster_data['event_signature'])) {
                    $event_signature_completed = $this->roster_repository->where([
                        'event_signature' => $roster_data['event_signature'],
                        'event_completed' => 1
                    ])->count() > 0;
                }
                
                if ((isset($existing_roster->event_completed) && $existing_roster->event_completed == 1) || $event_signature_completed) {
                    $roster_data['event_completed'] = 1;
                    $this->logger->debug('Preserving event_completed=1 for existing roster entry', [
                        'id' => $existing_roster->id,
                        'order_id' => $roster_data['order_id'],
                        'event_signature' => $roster_data['event_signature'] ?? 'N/A',
                        'reason' => $event_signature_completed ? 'event_signature' : 'existing_entry'
                    ]);
                } elseif (!isset($roster_data['event_completed'])) {
                    // If not explicitly set and existing is not closed, ensure it's 0
                    $roster_data['event_completed'] = 0;
                }
                
                if (!empty($options['skip_age_group_validation'])) {
                    $roster_data['_skip_age_group_validation'] = true;
                }
                $updated_roster = $this->roster_repository->update($existing_roster->id, $roster_data);
                if ($updated_roster) {
                    $this->build_stats['rosters_updated']++;
                    $this->logger->debug('Updated existing roster entry', [
                        'id' => $existing_roster->id,
                        'order_id' => $roster_data['order_id']
                    ]);
                }
                return $updated_roster;
            }
        }
        
        // Rebuilds do not add a missing row without event dates: an undated row can show up as a
        // current event. It is listed (with where the dates were looked for) instead (#167 dry run).
        if (!empty($options['report_drift'])
            && $this->isEmptyRosterValue('start_date', $this->normalizeDriftValue('start_date', $roster_data['start_date'] ?? ''))) {
            $this->recordHeldUndatedRow($roster_data);
            return null;
        }
        // Nor one whose start year is not a year named in its season (e.g. 2025-01-04 on a
        // Winter 2026 course): the date needs checking before the row is added.
        if (!empty($options['report_drift']) && $this->startYearNotInSeason($roster_data)) {
            $this->recordHeldSuspectDateRow($roster_data);
            return null;
        }

        // Create new roster
        $roster_data = $this->ensureRosterProductIds($roster_data);
        if (!empty($options['skip_age_group_validation'])) {
            $roster_data['_skip_age_group_validation'] = true;
        }
        global $wpdb;
        if (isset($wpdb) && is_object($wpdb)) {
            $wpdb->last_error = '';
        }
        $roster = $this->roster_repository->create($roster_data);
        $db_error = (isset($wpdb) && is_object($wpdb) && !empty($wpdb->last_error))
            ? (string) $wpdb->last_error
            : '';
        if (!$roster && !empty($options['update_existing'])) {
            $existing_on_conflict = $this->findExistingRoster($roster_data);
            if ($existing_on_conflict) {
                if (!empty($options['skip_age_group_validation'])) {
                    $roster_data['_skip_age_group_validation'] = true;
                }
                $roster = $this->roster_repository->update($existing_on_conflict->id, $roster_data);
                if ($roster) {
                    $this->build_stats['rosters_updated']++;
                    $this->logger->debug('Updated roster after insert conflict on order_item_id', [
                        'id' => $existing_on_conflict->id,
                        'order_item_id' => $roster_data['order_item_id'] ?? null,
                    ]);
                }
                return $roster;
            }
        }
        if ($roster) {
            $this->build_stats['rosters_created']++;
            if (!empty($options['report_drift'])) {
                $this->recordCreatedRow($roster_data);
            }
            $this->logger->debug('Created new roster entry', [
                'id' => $roster->id,
                'order_id' => $roster_data['order_id']
            ]);
        } else {
            $reason = $this->formatRosterFailureReason(
                new \RuntimeException('roster_insert_failed'),
                $db_error
            );
            $this->recordRosterInsertFailure(
                (int) ($roster_data['order_id'] ?? 0),
                (int) ($roster_data['order_item_id'] ?? 0),
                $reason
            );
            $this->recordLineError(
                (int) ($roster_data['order_id'] ?? 0),
                (int) ($roster_data['order_item_id'] ?? 0),
                null,
                $db_error,
                $roster_data
            );
        }
        
        return $roster;
    }
    
    /**
     * Find existing roster entry
     * 
     * @param array $roster_data Roster data to match
     * @return Roster|null Existing roster or null
     */
    private function findExistingRoster(array $roster_data) {
        $order_item_id = (int) ($roster_data['order_item_id'] ?? 0);
        if ($order_item_id <= 0) {
            return null;
        }

        // Schema enforces one row per Woo line item (uniq_order_item_id).
        return $this->roster_repository->first(['order_item_id' => $order_item_id]);
    }

    /**
     * Keep stable identifiers on update when reconcile rebuild omits them.
     *
     * @param Roster $existing_roster
     * @param array $roster_data
     * @return array
     */
    private function preserveExistingRosterFields(Roster $existing_roster, array $roster_data): array {
        $existing_status = (string) ($existing_roster->order_status ?? '');
        $incoming_status = (string) ($roster_data['order_status'] ?? '');

        if (RosterRefundService::isFlaggedRowStatus($existing_status)) {
            $keep_flagged_status = RosterRefundService::isInactiveRebuildOrderStatus($incoming_status);
            $status_to_preserve = $existing_status;

            if (
                !$keep_flagged_status
                && (
                    RosterRefundService::isRefundedRowStatus($existing_status)
                    || RosterRefundService::isCancelledRowStatus($existing_status)
                )
            ) {
                $order_id = (int) ($roster_data['order_id'] ?? $existing_roster->order_id ?? 0);
                $order_item_id = (int) ($roster_data['order_item_id'] ?? $existing_roster->order_item_id ?? 0);
                if ($order_id > 0 && $order_item_id > 0 && function_exists('wc_get_order')) {
                    $order = wc_get_order($order_id);
                    if ($order && $this->getRosterRefundService()->isOrderItemFullyRefunded($order, $order_item_id)) {
                        $keep_flagged_status = true;
                        $status_to_preserve = Roster::STATUS_REFUNDED;
                    }
                }
            }

            if ($keep_flagged_status) {
                $roster_data['order_status'] = $status_to_preserve;
            }
        }
        if (empty($roster_data['product_id']) && !empty($existing_roster->product_id)) {
            $roster_data['product_id'] = (int) $existing_roster->product_id;
        }
        if (empty($roster_data['product_name']) && !empty($existing_roster->product_name)) {
            $roster_data['product_name'] = (string) $existing_roster->product_name;
        }
        if (empty($roster_data['days_selected']) && !empty($existing_roster->days_selected)) {
            $roster_data['days_selected'] = (string) $existing_roster->days_selected;
        }
        return $roster_data;
    }

    /**
     * Recover product identifiers when Woo product records were deleted.
     *
     * @param array $roster_data
     * @return array
     */
    private function ensureRosterProductIds(array $roster_data): array {
        $product_id = (int) ($roster_data['product_id'] ?? 0);
        $variation_id = (int) ($roster_data['variation_id'] ?? 0);

        if ($product_id <= 0 && $variation_id > 0 && function_exists('wc_get_product')) {
            $variation = wc_get_product($variation_id);
            if ($variation && method_exists($variation, 'get_parent_id')) {
                $parent_id = (int) $variation->get_parent_id();
                if ($parent_id > 0) {
                    $roster_data['product_id'] = $parent_id;
                    $product_id = $parent_id;
                }
            }
        }

        if ($product_id <= 0 && $variation_id > 0) {
            $wpdb = $this->database->get_wpdb();
            if ($wpdb) {
                $parent_id = (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT post_parent FROM {$wpdb->posts} WHERE ID = %d LIMIT 1",
                    $variation_id
                ));
                if ($parent_id > 0) {
                    $roster_data['product_id'] = $parent_id;
                    $product_id = $parent_id;
                }
            }
        }

        if (trim((string) ($roster_data['product_name'] ?? '')) === '' && $product_id > 0 && function_exists('wc_get_product')) {
            $product = wc_get_product($product_id);
            if ($product && method_exists($product, 'get_name')) {
                $name = trim((string) $product->get_name());
                if ($name !== '') {
                    $roster_data['product_name'] = $name;
                }
            }
        }

        return $roster_data;
    }
    
    /**
     * Get build statistics
     * 
     * @return array Build statistics
     */
    public function getBuildStatistics() {
        $stats = $this->build_stats;
        
        if ($stats['end_time']) {
            $stats['total_time'] = round($stats['end_time'] - $stats['start_time'], 2);
            $stats['orders_per_second'] = $stats['total_time'] > 0 ? 
                round($stats['orders_processed'] / $stats['total_time'], 2) : 0;
        }
        
        $stats['success_rate'] = $stats['orders_processed'] > 0 ? 
            round((($stats['orders_processed'] - $stats['skipped_orders']) / $stats['orders_processed']) * 100, 1) : 0;
            
        return $stats;
    }
    
    /**
     * Validate roster build integrity
     * 
     * @return array Validation results
     */
    public function validateBuildIntegrity() {
        try {
            $this->logger->info('Starting roster build integrity validation');
            
            $validation_results = [
                'total_rosters' => 0,
                'valid_rosters' => 0,
                'invalid_rosters' => 0,
                'missing_players' => 0,
                'orphaned_rosters' => 0,
                'date_conflicts' => 0,
                'age_group_mismatches' => 0,
                'issues' => []
            ];
            
            // Get all rosters for validation
            $all_rosters = $this->roster_repository->all();
            $validation_results['total_rosters'] = $all_rosters->count();
            
            // Validate each roster
            foreach ($all_rosters as $roster) {
                $roster_issues = $this->validateRosterIntegrity($roster);
                
                if (empty($roster_issues)) {
                    $validation_results['valid_rosters']++;
                } else {
                    $validation_results['invalid_rosters']++;
                    $validation_results['issues'][] = [
                        'roster_id' => $roster->id,
                        'order_id' => $roster->order_id,
                        'player' => $roster->getFullName(),
                        'issues' => $roster_issues
                    ];
                    
                    // Count specific issue types
                    foreach ($roster_issues as $issue) {
                        if (strpos($issue, 'missing player') !== false) {
                            $validation_results['missing_players']++;
                        } elseif (strpos($issue, 'orphaned') !== false) {
                            $validation_results['orphaned_rosters']++;
                        } elseif (strpos($issue, 'date conflict') !== false) {
                            $validation_results['date_conflicts']++;
                        } elseif (strpos($issue, 'age group') !== false) {
                            $validation_results['age_group_mismatches']++;
                        }
                    }
                }
            }
            
            $this->logger->info('Roster integrity validation completed', $validation_results);
            
            return $validation_results;
            
        } catch (\Exception $e) {
            $this->logger->error('Roster integrity validation failed', [
                'error' => $e->getMessage()
            ]);
            
            return ['error' => $e->getMessage()];
        }
    }
    
    /**
     * Validate individual roster integrity
     * 
     * @param Roster $roster Roster to validate
     * @return array Array of validation issues
     */
    private function validateRosterIntegrity(Roster $roster) {
        $issues = [];
        
        try {
            // Check if associated player exists
            $player = $this->player_repository->find($roster->customer_id . '_' . $roster->player_index);
            if (!$player) {
                $issues[] = 'Associated player data missing from user metadata';
            } else {
                // Validate player data consistency
                if ($player->first_name !== $roster->first_name || $player->last_name !== $roster->last_name) {
                    $issues[] = 'Player name mismatch between roster and player data';
                }
                
                if ($player->dob !== $roster->dob) {
                    $issues[] = 'Player date of birth mismatch';
                }
                
                // Check age group eligibility
                if (!empty($roster->age_group) && !$player->isEligibleForAgeGroup($roster->age_group, $roster->start_date)) {
                    $issues[] = 'Player not eligible for assigned age group';
                }
            }
            
            // Check if WooCommerce order exists
            $order = wc_get_order($roster->order_id);
            if (!$order) {
                $issues[] = 'Associated WooCommerce order not found - orphaned roster';
            } else {
                // Check order status consistency
                if ($order->get_status() !== $roster->order_status) {
                    $issues[] = 'Order status mismatch between WooCommerce and roster';
                }
                
                // Check customer ID consistency
                if ($order->get_customer_id() !== $roster->customer_id) {
                    $issues[] = 'Customer ID mismatch between order and roster';
                }
            }
            
            // Validate dates
            if (!empty($roster->start_date) && !empty($roster->end_date)) {
                if ($roster->end_date < $roster->start_date) {
                    $issues[] = 'End date is before start date';
                }
            }
            
            // Check for scheduling conflicts
            $conflicts = $this->findPlayerScheduleConflicts($roster);
            if (!empty($conflicts)) {
                $issues[] = 'Schedule conflict detected with other events';
            }
            
            return $issues;
            
        } catch (\Exception $e) {
            return ['Validation error: ' . $e->getMessage()];
        }
    }
    
    /**
     * Find schedule conflicts for a player
     * 
     * @param Roster $roster Roster to check
     * @return array Conflicting rosters
     */
    private function findPlayerScheduleConflicts(Roster $roster) {
        $criteria = [
            'customer_id' => $roster->customer_id,
            'player_index' => $roster->player_index
        ];
        
        $player_rosters = $this->roster_repository->where($criteria);
        
        $conflicts = [];
        foreach ($player_rosters as $other_roster) {
            if ($other_roster->id !== $roster->id && $roster->conflictsWith($other_roster)) {
                $conflicts[] = $other_roster;
            }
        }
        
        return $conflicts;
    }
    
    /**
     * Rebuild rosters for specific orders
     * 
     * @param array $order_ids Array of order IDs to rebuild
     * @param array $options Rebuild options
     * @return array Rebuild results
     */
    public function rebuildSpecificOrders(array $order_ids, array $options = []) {
        try {
            $this->logger->info('Rebuilding specific orders', [
                'order_ids' => $order_ids,
                'count' => count($order_ids)
            ]);

            $this->init_build_stats();
            $options = array_merge([
                'validate_data' => true,
                'update_past_events' => true,
                'skip_age_group_validation' => true,
                'overwrite_existing' => false,
                'dry_run' => false,
            ], $options);
            // Insert missing lines; existing rows are kept and differences reported unless
            // overwrite_existing is set (#160 review: a rebuild must not undo roster moves).
            $overwrite = !empty($options['overwrite_existing']);
            $options['update_existing'] = $overwrite;
            $options['skip_duplicates'] = !$overwrite;
            $options['report_drift'] = !$overwrite;
            $is_dry_run = !empty($options['dry_run']);
            $this->build_stats['dry_run'] = $is_dry_run;

            $refusal = $this->rebuildRefusalReason();
            if ($refusal !== null) {
                $this->build_stats['rebuild_failed'] = true;
                $this->build_stats['errors'][] = $refusal;
                $this->build_stats['end_time'] = microtime(true);
                return [
                    'rosters' => new RostersCollection(),
                    'statistics' => $this->getBuildStatistics(),
                    'age_mismatches' => [],
                    'not_checked' => ['count' => 0, 'order_item_ids' => []],
                    'rebuild_failed' => true,
                    'error' => $refusal,
                ];
            }

            $results = new RostersCollection();

            $work = function () use ($order_ids, $options, &$results) {
                foreach ($order_ids as $order_id) {
                    $order_id = (int) $order_id;
                    $order = wc_get_order($order_id);
                    if (!$order || !is_object($order)) {
                        $this->flagObsoleteRowsForOrder($order_id);
                        $this->build_stats['skipped_orders']++;
                        continue;
                    }

                    $allowed_statuses = function_exists('intersoccer_roster_rebuild_statuses')
                        ? intersoccer_roster_rebuild_statuses()
                        : ['completed', 'processing', 'on-hold'];
                    if (!in_array((string) $order->get_status(), $allowed_statuses, true)) {
                        $this->flagObsoleteRowsForOrder($order_id);
                        $this->build_stats['skipped_orders']++;
                        continue;
                    }

                    try {
                        $order_rosters = $this->processOrderItems($order, $options);
                        $results = $results->merge($order_rosters);
                        // Never delete: rows of lines no longer on the order are listed for review.
                        $this->flagObsoleteRowsForOrder($order_id);
                        $this->build_stats['orders_processed']++;
                    } catch (\Throwable $e) {
                        $this->rethrowIfRebuildAborted($e);
                        $this->build_stats['skipped_orders']++;
                        $this->build_stats['errors'][] = "Order {$order_id}: " . $e->getMessage();

                        $this->logger->error('Failed to rebuild order', [
                            'order_id' => $order_id,
                            'error' => $e->getMessage()
                        ]);
                    }
                }

                return true;
            };

            $tx_ok = $is_dry_run
                ? $this->runDryRunTransaction($work)
                : $this->database->transaction($work);

            $this->build_stats['end_time'] = microtime(true);

            if ($tx_ok === false) {
                $generic = 'Rebuild failed; no roster rows were changed.';
                $this->build_stats['rebuild_failed'] = true;
                $this->build_stats['errors'][] = $generic;
                $abort_error = $this->resolveRebuildAbortErrorMessage($generic);

                $this->logger->error('Specific orders rebuild transaction failed', $this->build_stats);

                return [
                    'rosters' => new RostersCollection(),
                    'statistics' => $this->getBuildStatistics(),
                    'age_mismatches' => $this->build_stats['age_mismatches'] ?? [],
                    'not_checked' => $this->build_stats['not_checked'] ?? ['count' => 0, 'order_item_ids' => []],
                    'rebuild_failed' => true,
                    'error' => $abort_error,
                ];
            }

            if (!$is_dry_run && !empty($this->build_stats['age_mismatches'])) {
                $this->logRebuildAgeMismatchAdminEntry($this->build_stats['age_mismatches']);
            }

            $this->logger->info('Specific orders rebuild completed', $this->build_stats);

            $statistics = $this->getBuildStatistics();
            $statistics['age_mismatches'] = $this->build_stats['age_mismatches'];
            $statistics['not_checked'] = $this->build_stats['not_checked'];

            return [
                'rosters' => $results,
                'statistics' => $statistics,
                'age_mismatches' => $this->build_stats['age_mismatches'],
                'not_checked' => $this->build_stats['not_checked'],
                'rows_for_review' => $this->build_stats['rows_for_review'],
                'row_drift' => $this->build_stats['row_drift'],
                'row_fill' => $this->build_stats['row_fill'],
                'created' => $this->build_stats['created'],
                'dry_run' => $is_dry_run,
            ];

        } catch (\Throwable $e) {
            $this->logger->error('Specific orders rebuild failed', [
                'error' => $e->getMessage()
            ]);

            return [
                'rosters' => new RostersCollection(),
                'statistics' => $this->getBuildStatistics(),
                'age_mismatches' => $this->build_stats['age_mismatches'] ?? [],
                'not_checked' => $this->build_stats['not_checked'] ?? ['count' => 0, 'order_item_ids' => []],
                'error' => $e->getMessage()
            ];
        }
    }
    
    /**
     * Rebuild event signatures for all roster entries
     * 
     * This regenerates event signatures for all existing rosters to ensure
     * proper grouping across languages and includes new signature components
     * like city and canton_region for tournaments.
     * 
     * @return array Results ['updated' => int, 'errors' => int, 'message' => string]
     */
    public function rebuildSignatures() {
        try {
            $this->logger->info('Starting event signature rebuild for all rosters');
            
            $results = [
                'updated' => 0,
                'errors' => 0,
                'message' => ''
            ];
            
            // Get all roster entries
            $rosters = $this->roster_repository->all();
            $total = $rosters->count();
            
            $this->logger->info('Found rosters to rebuild signatures', ['count' => $total]);
            
            if ($total === 0) {
                $results['message'] = __('No rosters found to rebuild signatures.', 'intersoccer-reports-rosters');
                return $results;
            }
            
            // Process each roster entry
            foreach ($rosters as $roster) {
                try {
                    // Prepare event data for signature generation
                    $event_data = [
                        'activity_type' => $roster->activity_type ?? '',
                        'venue' => $roster->venue ?? '',
                        'age_group' => $roster->age_group ?? '',
                        'camp_terms' => $roster->camp_terms ?? '',
                        'course_day' => $roster->course_day ?? '',
                        'times' => $roster->times ?? '',
                        'season' => $roster->season ?? '',
                        'girls_only' => $roster->girls_only ?? 0,
                        'city' => $roster->city ?? '',
                        'canton_region' => $roster->canton_region ?? '',
                        'product_id' => $roster->product_id ?? 0,
                        'variation_id' => $roster->variation_id ?? 0,
                        'start_date' => $roster->start_date ?? '', // Include for tournament signature generation
                    ];
                    $order_item_id = (int) ($roster->order_item_id ?? 0);
                    if ($order_item_id > 0 && function_exists('wc_get_order_item_meta') && function_exists('intersoccer_program_year_order_meta_keys')) {
                        foreach (intersoccer_program_year_order_meta_keys() as $year_key) {
                            if ($year_key === 'program_year') {
                                continue;
                            }
                            $year_value = wc_get_order_item_meta($order_item_id, $year_key, true);
                            if ($year_value !== '' && $year_value !== null && $year_value !== false) {
                                $event_data[$year_key] = is_array($year_value) ? ($year_value[0] ?? '') : $year_value;
                            }
                        }
                    }

                    $new_signature = function_exists('intersoccer_event_signature_from_event_data')
                        ? intersoccer_event_signature_from_event_data($event_data)
                        : $this->signature_generator->generate($event_data);
                    
                    if (empty($new_signature)) {
                        $results['errors']++;
                        $this->logger->warning('Generated empty signature for roster', [
                            'roster_id' => $roster->id,
                            'event_data' => $event_data
                        ]);
                        continue;
                    }
                    
                    // Update the roster with new signature (event_signature only, skip full validation)
                    $update_result = $this->roster_repository->updateEventSignature($roster->id, $new_signature);
                    
                    if ($update_result) {
                        $results['updated']++;
                    } else {
                        $results['errors']++;
                        $this->logger->warning('Failed to update roster signature', [
                            'roster_id' => $roster->id
                        ]);
                    }
                    
                } catch (\Exception $e) {
                    $results['errors']++;
                    $this->logger->error('Failed to rebuild signature for roster', [
                        'roster_id' => $roster->id ?? 'unknown',
                        'error' => $e->getMessage()
                    ]);
                }
            }
            
            $results['message'] = sprintf(
                __('Event signatures rebuilt. Updated: %d, Errors: %d', 'intersoccer-reports-rosters'),
                $results['updated'],
                $results['errors']
            );
            
            $this->logger->info('Event signature rebuild completed', $results);
            
            return $results;
            
        } catch (\Exception $e) {
            $this->logger->error('Event signature rebuild failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            
            return [
                'updated' => 0,
                'errors' => 1,
                'message' => __('Event signature rebuild failed: ', 'intersoccer-reports-rosters') . $e->getMessage()
            ];
        }
    }
    
    /**
     * Clean up orphaned roster entries
     * 
     * @return array Cleanup results
     */
    public function cleanupOrphanedRosters() {
        try {
            $this->logger->info('Starting orphaned roster cleanup');
            
            $cleanup_results = [
                'total_checked' => 0,
                'orphaned_found' => 0,
                'deleted' => 0,
                'errors' => []
            ];
            
            // Get all rosters
            $all_rosters = $this->roster_repository->all();
            $cleanup_results['total_checked'] = $all_rosters->count();
            
            $orphaned_rosters = [];
            
            // Check each roster for orphaned status
            foreach ($all_rosters as $roster) {
                // Check if WooCommerce order exists
                $order = wc_get_order($roster->order_id);
                if (!$order) {
                    $orphaned_rosters[] = $roster->id;
                    $cleanup_results['orphaned_found']++;
                    continue;
                }
                
                // Check if player still exists
                $player = $this->player_repository->find($roster->customer_id . '_' . $roster->player_index);
                if (!$player) {
                    $orphaned_rosters[] = $roster->id;
                    $cleanup_results['orphaned_found']++;
                    continue;
                }
            }
            
            // Delete orphaned rosters
            if (!empty($orphaned_rosters)) {
                $this->database->transaction(function() use ($orphaned_rosters, &$cleanup_results) {
                    foreach ($orphaned_rosters as $roster_id) {
                        try {
                            if ($this->roster_repository->delete($roster_id)) {
                                $cleanup_results['deleted']++;
                            }
                        } catch (\Exception $e) {
                            $cleanup_results['errors'][] = "Failed to delete roster {$roster_id}: " . $e->getMessage();
                        }
                    }
                });
            }
            
            $this->logger->info('Orphaned roster cleanup completed', $cleanup_results);
            
            return $cleanup_results;
            
        } catch (\Exception $e) {
            $this->logger->error('Orphaned roster cleanup failed', [
                'error' => $e->getMessage()
            ]);
            
            return [
                'total_checked' => 0,
                'orphaned_found' => 0,
                'deleted' => 0,
                'errors' => [$e->getMessage()]
            ];
        }
    }
    
    /**
     * Get roster build recommendations
     * 
     * @return array Build recommendations
     */
    public function getBuildRecommendations() {
        try {
            $recommendations = [
                'rebuild_recommended' => false,
                'reasons' => [],
                'priority' => 'low',
                'estimated_time' => '5-10 minutes',
                'affected_orders' => 0,
                'data_quality_issues' => []
            ];
            
            // Check for recent orders without rosters
            $recent_orders = wc_get_orders([
                'limit' => 100,
                'status' => ['completed', 'processing'],
                'date_created' => '>' . (time() - 7 * DAY_IN_SECONDS)
            ]);
            
            $orders_without_rosters = 0;
            foreach ($recent_orders as $order) {
                $existing_rosters = $this->roster_repository->where(['order_id' => $order->get_id()]);
                if ($existing_rosters->isEmpty()) {
                    $orders_without_rosters++;
                }
            }
            
            if ($orders_without_rosters > 0) {
                $recommendations['rebuild_recommended'] = true;
                $recommendations['reasons'][] = "{$orders_without_rosters} recent orders missing roster entries";
                $recommendations['affected_orders'] = $orders_without_rosters;
                $recommendations['priority'] = $orders_without_rosters > 10 ? 'high' : 'medium';
            }
            
            // Check for data integrity issues
            $integrity_validation = $this->validateBuildIntegrity();
            if ($integrity_validation['invalid_rosters'] > 0) {
                $recommendations['rebuild_recommended'] = true;
                $recommendations['reasons'][] = "{$integrity_validation['invalid_rosters']} rosters have data integrity issues";
                $recommendations['data_quality_issues'] = $integrity_validation['issues'];
                
                if ($integrity_validation['invalid_rosters'] > 20) {
                    $recommendations['priority'] = 'high';
                    $recommendations['estimated_time'] = '15-30 minutes';
                }
            }
            
            // Check for plugin updates that might affect roster structure
            $plugin_version = get_option('intersoccer_plugin_version');
            $db_version = get_option('intersoccer_db_version');
            
            if (version_compare($plugin_version, $db_version, '>')) {
                $recommendations['rebuild_recommended'] = true;
                $recommendations['reasons'][] = "Plugin updated - roster rebuild recommended for compatibility";
                $recommendations['priority'] = 'medium';
            }
            
            return $recommendations;
            
        } catch (\Exception $e) {
            $this->logger->error('Failed to get build recommendations', [
                'error' => $e->getMessage()
            ]);
            
            return [
                'rebuild_recommended' => true,
                'reasons' => ['Error checking system status - rebuild recommended as precaution'],
                'priority' => 'medium',
                'error' => $e->getMessage()
            ];
        }
    }
    
    /**
     * Preview roster build without making changes
     * 
     * @param array $options Preview options
     * @return array Preview results
     */
    public function previewRosterBuild(array $options = []) {
        try {
            $this->logger->info('Starting roster build preview');
            
            $options = array_merge([
                'limit' => 10,
                'order_statuses' => ['completed']
            ], $options);
            
            // Get sample orders
            $sample_orders = wc_get_orders([
                'limit' => $options['limit'],
                'status' => $options['order_statuses'],
                'return' => 'objects'
            ]);
            
            $preview_results = [
                'orders_sampled' => count($sample_orders),
                'estimated_rosters' => 0,
                'estimated_players' => 0,
                'activity_breakdown' => [],
                'venue_breakdown' => [],
                'potential_issues' => [],
                'sample_rosters' => []
            ];
            
            foreach ($sample_orders as $order) {
                try {
                    $customer_players = $this->player_repository->getPlayersByCustomerId($order->get_customer_id());
                    $customer_data = $this->extractCustomerData($order);
                    
                    foreach ($order->get_items() as $item_id => $item) {
                        $order_data = $this->extractOrderItemData($order, $item_id, $item);
                        $assigned_players = $this->player_matcher->getAssignedPlayers($item, $customer_players, ['skip_age_gender_validation' => true]);
                        
                        if (!empty($order_data['activity_type'])) {
                            $preview_results['activity_breakdown'][$order_data['activity_type']] = 
                                ($preview_results['activity_breakdown'][$order_data['activity_type']] ?? 0) + $assigned_players->count();
                        }
                        
                        if (!empty($order_data['venue'])) {
                            $preview_results['venue_breakdown'][$order_data['venue']] = 
                                ($preview_results['venue_breakdown'][$order_data['venue']] ?? 0) + $assigned_players->count();
                        }
                        
                        $preview_results['estimated_rosters'] += $assigned_players->count();
                        $preview_results['estimated_players'] += $assigned_players->count();
                        
                        // Add sample roster data
                        if (count($preview_results['sample_rosters']) < 5 && !$assigned_players->isEmpty()) {
                            $sample_player = $assigned_players->first();
                            $sample_roster_data = $this->buildRosterData($order_data, $sample_player, $customer_data);
                            
                            $preview_results['sample_rosters'][] = [
                                'order_id' => $order->get_id(),
                                'player_name' => $sample_player->getFullName(),
                                'activity_type' => $sample_roster_data['activity_type'] ?? 'Unknown',
                                'venue' => $sample_roster_data['venue'] ?? 'Unknown',
                                'start_date' => $sample_roster_data['start_date'] ?? 'Unknown'
                            ];
                        }
                        
                        // Check for potential issues
                        if ($assigned_players->isEmpty()) {
                            $preview_results['potential_issues'][] = "Order {$order->get_id()}, Item {$item_id}: No assigned players";
                        }
                        
                        if (empty($order_data['activity_type'])) {
                            $preview_results['potential_issues'][] = "Order {$order->get_id()}, Item {$item_id}: Missing activity type";
                        }
                    }
                    
                } catch (\Exception $e) {
                    $preview_results['potential_issues'][] = "Order {$order->get_id()}: " . $e->getMessage();
                }
            }
            
            $this->logger->info('Roster build preview completed', $preview_results);
            
            return $preview_results;
            
        } catch (\Exception $e) {
            $this->logger->error('Roster build preview failed', [
                'error' => $e->getMessage()
            ]);
            
            return [
                'error' => $e->getMessage(),
                'orders_sampled' => 0,
                'estimated_rosters' => 0
            ];
        }
    }

}