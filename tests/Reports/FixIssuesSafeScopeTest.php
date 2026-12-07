<?php
/**
 * Fix Issues (Safe) must stay on the entered order and prefer a full roster build.
 */

use InterSoccer\ReportsRosters\Core\Logger;
use InterSoccer\ReportsRosters\Services\ReportsRostersDiagnosticsService;
use PHPUnit\Framework\TestCase;

if (!function_exists('wp_generate_password')) {
    /**
     * @param int $length
     * @param bool $special_chars
     * @param bool $extra_special_chars
     */
    function wp_generate_password($length = 12, $special_chars = true, $extra_special_chars = false) {
        return 'safefix';
    }
}

class FixIssuesSafeScopeTest extends TestCase {
    /** @var mixed */
    private $previousWpdb;

    /** @var mixed */
    private $previousOrderCallback;

    /** @var string */
    private $logFile = '';

    public static function setUpBeforeClass(): void {
        require_once dirname(__DIR__, 2) . '/includes/advanced-tools-admin.php';
    }

    protected function setUp(): void {
        $this->previousWpdb = $GLOBALS['wpdb'] ?? null;
        $this->previousOrderCallback = $GLOBALS['intersoccer_test_wc_get_order_callback'] ?? null;
        $this->logFile = sys_get_temp_dir() . '/bay-rr-fixissues-log-' . uniqid('', true) . '.log';
        unset(
            $GLOBALS['intersoccer_rr_test_roster_builder'],
            $GLOBALS['intersoccer_rr_test_nonce_valid'],
            $GLOBALS['intersoccer_rr_diagnostics_service']
        );
        remove_filter('intersoccer_rr_diagnostics_service', 'intersoccer_rr_test_diagnostics_service_filter');
    }

    protected function tearDown(): void {
        $GLOBALS['wpdb'] = $this->previousWpdb;
        $GLOBALS['intersoccer_test_wc_get_order_callback'] = $this->previousOrderCallback;
        unset(
            $GLOBALS['intersoccer_rr_test_roster_builder'],
            $GLOBALS['intersoccer_rr_test_nonce_valid'],
            $GLOBALS['intersoccer_test_current_user_caps'],
            $GLOBALS['intersoccer_test_current_user']
        );
        if ($this->logFile !== '' && is_file($this->logFile)) {
            unlink($this->logFile);
        }
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
    }

    public function test_order_scoped_apply_does_not_write_other_orders(): void {
        $db = $this->installPairedOrders();
        $service = $this->serviceWithLogger();

        $applied = $service->runSafeFix(['year' => '', 'order_id' => 1001]);

        $this->assertSame([], $db->metaItemIdsOtherThan(501), 'Out-of-scope order-item meta must not be written');
        $this->assertNotEmpty($db->metaFor(501));
        $this->assertSame([], $db->rosterInsertsForOrder(2002));
        $this->assertSame(1, (int) ($applied['fixed_missing_in_woo_meta'] ?? 0));
    }

    public function test_order_scoped_preview_counts_match_apply_and_ignore_other_orders(): void {
        $db = $this->installPairedOrders();
        $preview = intersoccer_rr_tool_fix_issues(true, ['year' => '', 'order_id' => '1001']);
        $this->assertStringContainsString('Order-line details to fill in: 1', (string) $preview['summary']);
        $this->assertStringContainsString('Nothing was written.', (string) $preview['summary']);
        $this->assertNotContains('diag:502', $this->rowIds($preview));
        $this->assertContains('diag:501', $this->rowIds($preview));
        $this->assertSame([], $db->metaItemIds());

        $applied = intersoccer_rr_tool_fix_issues(false, ['year' => '', 'order_id' => '1001']);
        $this->assertStringContainsString('Order-line details to fill in: 1', (string) $applied['summary']);
        $this->assertSame(
            (int) $preview['counts']['fixed_missing_in_woo_meta'],
            (int) $applied['counts']['fixed_missing_in_woo_meta']
        );
        $this->assertSame([], $db->metaItemIdsOtherThan(501));
    }

    public function test_year_only_run_still_counts_every_order_in_that_year(): void {
        $this->installPairedOrders();
        $preview = intersoccer_rr_tool_fix_issues(true, ['year' => (string) date('Y'), 'order_id' => '']);
        $this->assertStringContainsString('Order-line details to fill in: 2', (string) $preview['summary']);
        $this->assertContains('diag:501', $this->rowIds($preview));
        $this->assertContains('diag:502', $this->rowIds($preview));
    }

    public function test_order_scoped_apply_uses_full_roster_build_instead_of_a_placeholder(): void {
        $db = $this->installMissingRoster();
        $builder = new FixIssuesSafeScopeBuilder($db, 701);
        $GLOBALS['intersoccer_rr_test_roster_builder'] = $builder;

        $applied = $this->serviceWithLogger()->runSafeFix(['year' => '', 'order_id' => 1001]);

        $this->assertNotEmpty($builder->calls);
        $this->assertSame(1001, (int) $builder->calls[0][0]);
        $this->assertFalse($db->hasPlaceholderRosterInsert());
        $this->assertSame(1, (int) ($applied['fixed_missing_in_rosters'] ?? 0));
        $this->assertSame([], $applied['fallback_reasons'] ?? []);
    }

    public function test_placeholder_fallback_is_logged_and_shown_when_full_sync_cannot_run(): void {
        $db = $this->installMissingRoster();
        $builder = new FixIssuesSafeScopeBuilder($db, 701);
        $builder->throw = true;
        $GLOBALS['intersoccer_rr_test_roster_builder'] = $builder;
        $service = $this->serviceWithLogger();

        $applied = $service->runSafeFix(['year' => '', 'order_id' => 1001]);

        $this->assertTrue($db->hasPlaceholderRosterInsert());
        $this->assertNotEmpty($applied['fallback_reasons'] ?? []);
        $this->assertStringContainsString('Full roster build failed.', (string) ($applied['message'] ?? ''));
        $this->assertStringContainsString('Full roster build failed.', $this->loggedText($service));

        $this->installMissingRoster();
        $tool = intersoccer_rr_tool_fix_issues(false, ['year' => '', 'order_id' => '1001']);
        $this->assertStringContainsString('Full roster build failed.', (string) ($tool['summary'] ?? ''));
    }

    public function test_write_guard_refuses_out_of_scope_order_item_meta_and_logs(): void {
        $db = $this->installPairedOrders();
        $service = $this->serviceWithLogger();
        try {
            $scope = new ReflectionProperty(ReportsRostersDiagnosticsService::class, 'safe_fix_order_scope');
            $scope->setAccessible(true);
            $scope->setValue($service, ['order_id' => 1001, 'order_item_id' => 0]);
        } catch (ReflectionException $e) {
            // Older code has no write scope. The backfill call below is still the behavior under test.
        }

        $method = new ReflectionMethod(ReportsRostersDiagnosticsService::class, 'backfillMissingWooMetaFromRoster');
        $method->setAccessible(true);
        $wrote = $method->invoke($service, 502, $this->rosterRow(502, 2002));

        $this->assertFalse($wrote, 'Out-of-scope order-item meta backfill must be refused');
        $this->assertSame([], $db->metaFor(502));
        $this->assertStringContainsString('outside the entered scope', $this->loggedText($service));
    }

    public function test_fix_issues_handler_requires_capability_and_nonce(): void {
        intersoccer_test_set_user_caps(['manage_options' => true]);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'intersoccer_rr_repair_tool' => 'fix_issues',
            'intersoccer_rr_repair_mode' => 'preview',
            '_wpnonce' => 'test-nonce',
            'year' => '',
            'order_id' => '1001',
        ];
        try {
            intersoccer_rr_advanced_tools_handle_request();
            $this->fail('Fix Issues without the repair capability must be refused.');
        } catch (Exception $e) {
            $this->assertStringContainsString('permission', strtolower($e->getMessage()));
        }

        intersoccer_test_set_user_caps(['intersoccer_run_repairs' => true]);
        $_POST['_wpnonce'] = '';
        unset($GLOBALS['intersoccer_rr_test_nonce_valid']);
        try {
            intersoccer_rr_advanced_tools_handle_request();
            $this->fail('Fix Issues without a nonce must be refused.');
        } catch (Exception $e) {
            $this->assertStringContainsString('Security check failed', $e->getMessage());
        }
    }

    /**
     * Blank Year with an order id must still find and fix a past-season order.
     *
     * @dataProvider blankYearOrderScopeProvider
     * @param mixed $year
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('blankYearOrderScopeProvider')]
    public function test_blank_year_order_scope_fixes_past_season_order($year, bool $omit_year): void {
        $db = $this->installPastSeasonMissingRoster();
        $builder = new FixIssuesSafeScopeBuilder($db, 3303);
        $GLOBALS['intersoccer_rr_test_roster_builder'] = $builder;

        $filters = ['order_id' => 3003];
        if (!$omit_year) {
            $filters['year'] = $year;
        }
        $service = $this->serviceWithLogger();
        $diag = $service->runDiagnostics($filters);
        $item_ids = [];
        foreach (is_array($diag['mismatches'] ?? null) ? $diag['mismatches'] : [] as $row) {
            if (is_array($row)) {
                $item_ids[] = (int) ($row['order_item_id'] ?? 0);
            }
        }
        $this->assertContains(3303, $item_ids);
        $this->assertSame('', (string) ($diag['year_scope_note'] ?? ''));

        $applied = $service->runSafeFix($filters);
        $this->assertSame(1, (int) ($applied['fixed_missing_in_rosters'] ?? 0));
        $this->assertSame('', (string) ($applied['year_scope_note'] ?? ''));
        $this->assertNotEmpty($builder->calls);
        $this->assertSame(3003, (int) $builder->calls[0][0]);
        $this->assertNotEmpty($db->rosterInsertsForOrder(3003));
        $this->assertSame([], $db->rosterInsertsForOrder(2002));
        $this->assertSame([], $db->metaItemIds());
        $this->assertFalse($db->hasPlaceholderRosterInsert());

        $this->installPastSeasonMissingRoster();
        $builder = new FixIssuesSafeScopeBuilder($GLOBALS['wpdb'], 3303);
        $GLOBALS['intersoccer_rr_test_roster_builder'] = $builder;
        $scope = ['order_id' => '3003'];
        if (!$omit_year) {
            $scope['year'] = $year;
        }
        $preview = intersoccer_rr_tool_fix_issues(true, $scope);
        $this->assertStringContainsString('Roster rows to insert: 1', (string) ($preview['summary'] ?? ''));
        $this->assertStringNotContainsString('does not match the selected year', (string) ($preview['summary'] ?? ''));
        $this->assertContains('diag:3303', $this->rowIds($preview));
        $this->assertNotContains('diag:502', $this->rowIds($preview));
        $this->assertSame([], $GLOBALS['wpdb']->rosterInsertsForOrder(3003));

        $tool = intersoccer_rr_tool_fix_issues(false, $scope);
        $this->assertStringContainsString('Roster rows to insert: 1', (string) ($tool['summary'] ?? ''));
        $this->assertSame(1, (int) ($tool['counts']['fixed_missing_in_rosters'] ?? 0));
        $this->assertNotEmpty($GLOBALS['wpdb']->rosterInsertsForOrder(3003));
        $this->assertSame([], $GLOBALS['wpdb']->rosterInsertsForOrder(2002));
        $this->assertSame([], $GLOBALS['wpdb']->metaItemIds());
    }

    /**
     * A selected year that misses the order must be explained, and Apply must not write.
     *
     * @dataProvider mismatchedYearProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('mismatchedYearProvider')]
    public function test_selected_year_mismatch_is_explained_and_writes_nothing(string $year): void {
        $db = $this->installPastSeasonMissingRoster();
        $builder = new FixIssuesSafeScopeBuilder($db, 3303);
        $GLOBALS['intersoccer_rr_test_roster_builder'] = $builder;
        $expected = sprintf(
            'Order 3003 does not match the selected year (%d); nothing was changed.',
            (int) $year
        );
        $scope = ['year' => $year, 'order_id' => '3003'];

        $preview = intersoccer_rr_tool_fix_issues(true, $scope);
        $preview_summary = (string) ($preview['summary'] ?? '');
        $this->assertStringContainsString($expected, $preview_summary);
        $this->assertNotSame(
            'Roster rows to insert: 0. Order-line details to fill in: 0. Roster rows to set aside: 0. This repair has no rollback. Nothing was written.',
            $preview_summary
        );
        $this->assertSame([], $db->rosterInsertsForOrder(3003));
        $this->assertSame([], $db->metaItemIds());

        $applied = intersoccer_rr_tool_fix_issues(false, $scope);
        $applied_summary = (string) ($applied['summary'] ?? '');
        $this->assertStringContainsString($expected, $applied_summary);
        $this->assertNotSame(
            'Roster rows to insert: 0. Order-line details to fill in: 0. Roster rows to set aside: 0. This repair has no rollback.',
            $applied_summary
        );
        $this->assertSame([], $builder->calls);
        $this->assertSame([], $db->rosterInsertsForOrder(3003));
        $this->assertSame([], $db->rosterInsertsForOrder(2002));
        $this->assertSame([], $db->metaItemIds());
        $this->assertSame(0, (int) ($applied['counts']['changed'] ?? -1));
    }

    /**
     * @return array<string,array{0:mixed,1:bool}>
     */
    public static function blankYearOrderScopeProvider(): array {
        return [
            'empty string' => ['', false],
            'integer zero' => [0, false],
            'string zero' => ['0', false],
            'missing year' => [null, true],
        ];
    }

    /**
     * @return array<string,array{0:string}>
     */
    public static function mismatchedYearProvider(): array {
        return [
            'current year' => [(string) date('Y')],
            'other year' => ['2001'],
        ];
    }

    private function serviceWithLogger(): ReportsRostersDiagnosticsService {
        $service = new ReportsRostersDiagnosticsService();
        if (!class_exists(Logger::class)) {
            return $service;
        }
        try {
            $prop = new ReflectionProperty(ReportsRostersDiagnosticsService::class, 'logger');
            $prop->setAccessible(true);
            $prop->setValue($service, new Logger([
                'log_to_db' => false,
                'log_to_file' => true,
                'custom_log_file' => $this->logFile,
                'level' => 'debug',
            ]));
        } catch (ReflectionException $e) {
            // Older code has no logger property.
        }
        return $service;
    }

    private function loggedText(ReportsRostersDiagnosticsService $service): string {
        $file = is_file($this->logFile) ? (string) file_get_contents($this->logFile) : '';
        $messages = '';
        try {
            $prop = new ReflectionProperty(ReportsRostersDiagnosticsService::class, 'safe_fix_messages');
            $prop->setAccessible(true);
            $stored = $prop->getValue($service);
            if (is_array($stored)) {
                $messages = implode("\n", $stored);
            }
        } catch (ReflectionException $e) {
            $messages = '';
        }
        return $file . "\n" . $messages;
    }

    /**
     * @param array<string,mixed> $result
     * @return array<int,string>
     */
    private function rowIds(array $result): array {
        $ids = [];
        foreach (is_array($result['rows'] ?? null) ? $result['rows'] : [] as $row) {
            if (is_array($row)) {
                $ids[] = (string) ($row['id'] ?? '');
            }
        }
        return $ids;
    }

    private function installPairedOrders(): FixIssuesSafeScopeWpdb {
        $db = new FixIssuesSafeScopeWpdb();
        $db->wooByItem[501] = $this->wooRow(501, 1001);
        $db->wooByItem[502] = $this->wooRow(502, 2002);
        $db->rosterRows[] = $this->rosterRow(501, 1001);
        $db->rosterRows[] = $this->rosterRow(502, 2002);
        $this->bootOrders($db);
        return $db;
    }

    private function installMissingRoster(): FixIssuesSafeScopeWpdb {
        $db = new FixIssuesSafeScopeWpdb();
        $db->wooByItem[701] = $this->wooRow(701, 1001);
        $db->rosterRows[] = $this->rosterRow(502, 2002);
        $db->wooByItem[502] = $this->wooRow(502, 2002);
        $this->bootOrders($db);
        return $db;
    }

    /**
     * @param array<int,string> $dates_by_order
     */
    private function bootOrders(FixIssuesSafeScopeWpdb $db, array $dates_by_order = []): void {
        $GLOBALS['wpdb'] = $db;
        $default = date('Y') . '-06-01 10:00:00';
        $GLOBALS['intersoccer_test_wc_get_order_callback'] = static function ($order_id) use ($dates_by_order, $default) {
            $order_id = (int) $order_id;
            if (isset($dates_by_order[$order_id])) {
                return new FixIssuesSafeScopeOrder('completed', $dates_by_order[$order_id]);
            }
            if (!in_array($order_id, [1001, 2002], true)) {
                return false;
            }
            return new FixIssuesSafeScopeOrder('completed', $default);
        };
    }

    private function installPastSeasonMissingRoster(): FixIssuesSafeScopeWpdb {
        $db = new FixIssuesSafeScopeWpdb();
        $past = (string) ((int) date('Y') - 1);
        $past_order = $this->wooRow(3303, 3003);
        $past_order['season'] = 'Summer ' . $past;
        $db->wooByItem[3303] = $past_order;
        $db->wooByItem[502] = $this->wooRow(502, 2002);
        $db->rosterRows[] = $this->rosterRow(502, 2002);
        $this->bootOrders($db, [
            3003 => $past . '-06-01 10:00:00',
            2002 => date('Y') . '-06-01 10:00:00',
        ]);
        return $db;
    }

    /**
     * @return array<string,mixed>
     */
    private function wooRow(int $item_id, int $order_id): array {
        return [
            'order_item_id' => $item_id,
            'order_id' => $order_id,
            'order_item_name' => 'Summer Camp',
            'product_id' => 10,
            'variation_id' => 11,
            'venue_value' => '',
            'course_day_value' => '',
            'activity_type' => 'Camp',
            'product_activity_type_attr' => 'camp',
            'season' => 'Summer ' . date('Y'),
            'canton' => '',
            'line_subtotal' => '10',
            'line_total' => '10',
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function rosterRow(int $item_id, int $order_id): array {
        return [
            'id' => $item_id,
            'order_item_id' => $item_id,
            'order_id' => $order_id,
            'product_id' => 10,
            'variation_id' => 11,
            'activity_type' => 'Camp',
            'venue' => 'North Hall',
            'course_day' => '',
            'season' => 'Summer ' . date('Y'),
            'canton_region' => '',
            'start_date' => date('Y') . '-07-01',
            'end_date' => date('Y') . '-07-05',
            'player_name' => 'Camper Example',
            'player_first_name' => 'Camper',
            'player_last_name' => 'Example',
            'first_name' => 'Camper',
            'last_name' => 'Example',
            'product_name' => 'Summer Camp',
            'event_signature' => 'sig-' . $item_id,
            'is_placeholder' => 0,
            'age_group' => '8-10',
            'event_details' => 'camp week',
        ];
    }
}

class FixIssuesSafeScopeOrder {
    /** @var string */
    private $status;

    /** @var string */
    private $date;

    public function __construct(string $status, string $date) {
        $this->status = $status;
        $this->date = $date;
    }

    public function get_status(): string {
        return $this->status;
    }

    public function get_date_created(): FixIssuesSafeScopeDate {
        return new FixIssuesSafeScopeDate($this->date);
    }
}

class FixIssuesSafeScopeDate {
    /** @var string */
    private $value;

    public function __construct(string $value) {
        $this->value = $value;
    }

    public function date(string $format): string {
        return $this->value;
    }
}

class FixIssuesSafeScopeBuilder {
    /** @var FixIssuesSafeScopeWpdb */
    private $db;

    /** @var int */
    private $itemId;

    /** @var array<int,array{0:int,1:array<string,mixed>}> */
    public $calls = [];

    /** @var bool */
    public $throw = false;

    /** @var bool */
    public $returnEmpty = false;

    public function __construct(FixIssuesSafeScopeWpdb $db, int $itemId) {
        $this->db = $db;
        $this->itemId = $itemId;
    }

    /**
     * @param array<string,mixed> $options
     * @return array<int,int>
     */
    public function buildRosterFromOrder($order_id, array $options = []): array {
        $this->calls[] = [(int) $order_id, $options];
        if ($this->throw) {
            throw new RuntimeException('full sync unavailable');
        }
        if ($this->returnEmpty) {
            return [];
        }
        $this->db->insert($this->db->prefix . 'intersoccer_rosters', [
            'order_id' => (int) $order_id,
            'order_item_id' => $this->itemId,
            'start_date' => date('Y') . '-07-01',
            'end_date' => date('Y') . '-07-05',
            'age_group' => '8-10',
            'season' => 'Summer ' . date('Y'),
            'event_details' => 'camp week',
            'venue' => 'North Hall',
            'activity_type' => 'Camp',
            'is_placeholder' => 0,
        ]);
        return [$this->itemId];
    }
}

class FixIssuesSafeScopeWpdb extends InterSoccerTestWpdb {
    /** @var array<int,array<string,mixed>> */
    public $wooByItem = [];

    /** @var array<int,array<string,mixed>> */
    public $rosterRows = [];

    /** @var array<int,array<string,mixed>> */
    public $inserts = [];

    /** @var array<int,array<string,mixed>> */
    public $updates = [];

    public function get_results($query = null, $output = OBJECT) {
        $sql = (string) $query;
        if (stripos($sql, 'intersoccer_rosters') !== false && stripos($sql, 'order_item_id > 0') !== false) {
            $rows = $this->rosterRows;
            if (preg_match('/order_id IN \(([\d,\s]+)\)/', $sql, $match)) {
                $ids = array_map('intval', explode(',', $match[1]));
                $rows = array_values(array_filter($rows, static function ($row) use ($ids) {
                    return is_array($row) && in_array((int) ($row['order_id'] ?? 0), $ids, true);
                }));
            }
            return $rows;
        }
        if (stripos($sql, 'woocommerce_order_items') !== false && preg_match('/order_id IN \(([\d,\s]+)\)/', $sql, $match)) {
            $ids = array_map('intval', explode(',', $match[1]));
            $rows = [];
            foreach ($this->wooByItem as $row) {
                if (is_array($row) && in_array((int) ($row['order_id'] ?? 0), $ids, true)) {
                    $rows[] = $row;
                }
            }
            return $rows;
        }
        return [];
    }

    public function get_row($query = null, $output = OBJECT, $y = 0) {
        $sql = (string) $query;
        if (!preg_match('/order_item_id = (\d+)/', $sql, $match)) {
            return null;
        }
        $item_id = (int) $match[1];
        if (stripos($sql, 'intersoccer_rosters') !== false) {
            foreach (array_reverse($this->rosterRows) as $row) {
                if (is_array($row) && (int) ($row['order_item_id'] ?? 0) === $item_id) {
                    return $row;
                }
            }
            return null;
        }
        if (stripos($sql, 'woocommerce_order_items') !== false) {
            return $this->wooByItem[$item_id] ?? null;
        }
        return null;
    }

    public function get_var($query = null, $x = 0, $y = 0) {
        $sql = (string) $query;
        if (stripos($sql, 'COUNT') === false || !preg_match('/order_item_id = (\d+)/', $sql, $match)) {
            if (stripos($sql, 'SELECT order_id') !== false && preg_match('/order_item_id = (\d+)/', $sql, $id_match)) {
                $item_id = (int) $id_match[1];
                foreach ($this->rosterRows as $row) {
                    if (is_array($row) && (int) ($row['order_item_id'] ?? 0) === $item_id) {
                        return (int) ($row['order_id'] ?? 0);
                    }
                }
            }
            return 0;
        }
        $item_id = (int) $match[1];
        if (stripos($sql, 'woocommerce_order_items') !== false) {
            return isset($this->wooByItem[$item_id]) ? 1 : 0;
        }
        if (stripos($sql, 'intersoccer_rosters') !== false) {
            $count = 0;
            foreach ($this->rosterRows as $row) {
                if (is_array($row) && (int) ($row['order_item_id'] ?? 0) === $item_id) {
                    $count++;
                }
            }
            return $count;
        }
        return 0;
    }

    public function insert($table, $data, $format = null) {
        $this->inserts[] = ['table' => (string) $table, 'data' => is_array($data) ? $data : []];
        if (stripos((string) $table, 'intersoccer_rosters') !== false && is_array($data)) {
            $this->rosterRows[] = $data;
        }
        return 1;
    }

    public function update($table, $data, $where, $format = null, $where_format = null) {
        $this->updates[] = [
            'table' => (string) $table,
            'data' => is_array($data) ? $data : [],
            'where' => is_array($where) ? $where : [],
        ];
        return 1;
    }

    /**
     * @return array<int,int>
     */
    public function metaItemIds(): array {
        return $this->metaItemIdsOtherThan(0);
    }

    /**
     * @return array<int,int>
     */
    public function metaItemIdsOtherThan(int $allowed): array {
        $ids = [];
        foreach (array_merge($this->inserts, $this->updates) as $write) {
            if (stripos((string) ($write['table'] ?? ''), 'order_itemmeta') === false) {
                continue;
            }
            $item_id = (int) (($write['data']['order_item_id'] ?? 0) ?: ($write['where']['order_item_id'] ?? 0));
            if ($item_id > 0 && $item_id !== $allowed) {
                $ids[$item_id] = $item_id;
            }
        }
        return array_values($ids);
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function metaFor(int $item_id): array {
        $rows = [];
        foreach ($this->inserts as $write) {
            if (stripos((string) ($write['table'] ?? ''), 'order_itemmeta') === false) {
                continue;
            }
            if ((int) ($write['data']['order_item_id'] ?? 0) === $item_id) {
                $rows[] = $write['data'];
            }
        }
        return $rows;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function rosterInsertsForOrder(int $order_id): array {
        $rows = [];
        foreach ($this->inserts as $write) {
            if (stripos((string) ($write['table'] ?? ''), 'intersoccer_rosters') === false) {
                continue;
            }
            if ((int) ($write['data']['order_id'] ?? 0) === $order_id) {
                $rows[] = $write['data'];
            }
        }
        return $rows;
    }

    public function hasPlaceholderRosterInsert(): bool {
        foreach ($this->inserts as $write) {
            if (stripos((string) ($write['table'] ?? ''), 'intersoccer_rosters') === false) {
                continue;
            }
            $data = is_array($write['data'] ?? null) ? $write['data'] : [];
            $start = $data['start_date'] ?? null;
            $age = $data['age_group'] ?? null;
            $details = $data['event_details'] ?? null;
            if ($start === null && ($age === null || $age === '') && ($details === null || $details === '')) {
                return true;
            }
        }
        return false;
    }
}
