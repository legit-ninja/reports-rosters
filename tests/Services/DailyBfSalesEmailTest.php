<?php
/**
 * Daily sales email: Zurich bucketing, coupon window, VAT, and test send.
 *
 * Send-to: empty tokens are skipped and invalid tokens are dropped. A mixed
 * list sends to the valid addresses only. The send stops when none remain.
 * Logs store a reason code only.
 */

namespace {
    require_once dirname(__DIR__, 2) . '/includes/daily-bf-sales-email.php';
    require_once dirname(__DIR__) . '/ReportAccuracy/ReportAccuracyFixtures.php';

    if (!function_exists('intersoccer_rr_bf_note_db_call')) {
        /**
         * Counts wpdb reads while the sample-send test has counting turned on.
         *
         * @return void
         */
        function intersoccer_rr_bf_note_db_call() {
            if (empty($GLOBALS['intersoccer_rr_bf_db_counting'])) {
                return;
            }
            $GLOBALS['intersoccer_rr_bf_db_calls'] = (int) ($GLOBALS['intersoccer_rr_bf_db_calls'] ?? 0) + 1;
        }
    }

    if (!function_exists('intersoccer_rr_bf_note_shop_call')) {
        /**
         * Counts selected shop reads while the sample-send test has counting turned on.
         *
         * @param string $name
         * @return void
         */
        function intersoccer_rr_bf_note_shop_call($name) {
            if (empty($GLOBALS['intersoccer_rr_bf_shop_counting'])) {
                return;
            }
            if (!isset($GLOBALS['intersoccer_rr_bf_shop_calls']) || !is_array($GLOBALS['intersoccer_rr_bf_shop_calls'])) {
                $GLOBALS['intersoccer_rr_bf_shop_calls'] = [];
            }
            $name = (string) $name;
            $GLOBALS['intersoccer_rr_bf_shop_calls'][$name] = (int) ($GLOBALS['intersoccer_rr_bf_shop_calls'][$name] ?? 0) + 1;
        }
    }

    if (!function_exists('is_email')) {
        function is_email($email) {
            $email = trim((string) $email);
            if ($email === '' || preg_match('/\s/', $email)) {
                return false;
            }
            return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : false;
        }
    }

    if (!function_exists('wp_mail')) {
        function wp_mail($to, $subject, $message, $headers = '', $attachments = []) {
            if (!isset($GLOBALS['intersoccer_rr_bf_wp_mail_log']) || !is_array($GLOBALS['intersoccer_rr_bf_wp_mail_log'])) {
                $GLOBALS['intersoccer_rr_bf_wp_mail_log'] = [];
            }
            $paths = [];
            if (is_array($attachments)) {
                foreach ($attachments as $attachment) {
                    if (is_string($attachment) && $attachment !== '') {
                        $paths[] = $attachment;
                    }
                }
            } elseif (is_string($attachments) && $attachments !== '') {
                $paths[] = $attachments;
            }
            $copies = [];
            foreach ($paths as $path) {
                if (!is_file($path)) {
                    continue;
                }
                $copy = sys_get_temp_dir() . '/rr-bf-xlsx-copy-' . uniqid('', true) . '.xlsx';
                if (copy($path, $copy)) {
                    $copies[] = $copy;
                }
            }
            $GLOBALS['intersoccer_rr_bf_wp_mail_log'][] = [
                'to' => $to,
                'subject' => (string) $subject,
                'message' => (string) $message,
                'headers' => $headers,
                'attachments' => $paths,
                'attachment_copies' => $copies,
            ];
            if (!empty($GLOBALS['intersoccer_rr_bf_wp_mail_throw'])) {
                throw new \RuntimeException('Mailer threw');
            }
            if (!empty($GLOBALS['intersoccer_rr_bf_wp_mail_fail'])) {
                $error = isset($GLOBALS['intersoccer_rr_bf_wp_mail_error'])
                    ? (string) $GLOBALS['intersoccer_rr_bf_wp_mail_error']
                    : 'Mail failed';
                if (function_exists('do_action')) {
                    do_action('wp_mail_failed', new WP_Error('wp_mail_failed', $error));
                }
                return false;
            }
            return true;
        }
    }

    if (!function_exists('wc_get_coupon_id_by_code')) {
        function wc_get_coupon_id_by_code($code) {
            if (!isset($GLOBALS['intersoccer_rr_bf_coupon_lookup_calls'])) {
                $GLOBALS['intersoccer_rr_bf_coupon_lookup_calls'] = 0;
            }
            $GLOBALS['intersoccer_rr_bf_coupon_lookup_calls']++;
            $map = (isset($GLOBALS['intersoccer_rr_bf_coupon_ids']) && is_array($GLOBALS['intersoccer_rr_bf_coupon_ids']))
                ? $GLOBALS['intersoccer_rr_bf_coupon_ids']
                : [];
            return isset($map[$code]) ? (int) $map[$code] : 0;
        }
    }

    if (!function_exists('wc_format_coupon_code')) {
        function wc_format_coupon_code($code) {
            return strtolower(trim((string) $code));
        }
    }

    if (!function_exists('get_permalink')) {
        function get_permalink($post = 0, $leavename = false) {
            $id = is_object($post) && isset($post->ID) ? (int) $post->ID : (int) $post;
            if (isset($GLOBALS['intersoccer_rr_bf_permalinks']) && is_array($GLOBALS['intersoccer_rr_bf_permalinks']) && array_key_exists($id, $GLOBALS['intersoccer_rr_bf_permalinks'])) {
                return $GLOBALS['intersoccer_rr_bf_permalinks'][$id];
            }
            return false;
        }
    }

    if (!class_exists('WC_Coupon')) {
        class WC_Coupon {
            /** @var int */
            private $id;

            /**
             * @param mixed $data Coupon id.
             */
            public function __construct($data = 0) {
                if (!isset($GLOBALS['intersoccer_rr_bf_wc_coupon_calls'])) {
                    $GLOBALS['intersoccer_rr_bf_wc_coupon_calls'] = 0;
                }
                $GLOBALS['intersoccer_rr_bf_wc_coupon_calls']++;
                $this->id = is_object($data) && isset($data->ID) ? (int) $data->ID : (int) $data;
            }

            /**
             * @return \DateTimeInterface|null
             */
            public function get_date_expires() {
                $map = (isset($GLOBALS['intersoccer_rr_bf_coupon_expiries']) && is_array($GLOBALS['intersoccer_rr_bf_coupon_expiries']))
                    ? $GLOBALS['intersoccer_rr_bf_coupon_expiries']
                    : [];
                if (!array_key_exists($this->id, $map)) {
                    return null;
                }
                $value = $map[$this->id];
                return ($value instanceof \DateTimeInterface) ? $value : null;
            }

            /**
             * @return array<int,int>
             */
            public function get_product_ids() {
                return $this->limitList('product_ids');
            }

            /**
             * @return array<int,int>
             */
            public function get_excluded_product_ids() {
                return $this->limitList('excluded_product_ids');
            }

            /**
             * @return array<int,int>
             */
            public function get_product_categories() {
                return $this->limitList('product_categories');
            }

            /**
             * @return array<int,int>
             */
            public function get_excluded_product_categories() {
                return $this->limitList('excluded_product_categories');
            }

            /**
             * Same product and category rules as WooCommerce's coupon check.
             *
             * @param object $product
             * @param array  $values
             * @return bool
             */
            public function is_valid_for_product($product, $values = []) {
                if (!isset($GLOBALS['intersoccer_rr_bf_coupon_product_checks'])) {
                    $GLOBALS['intersoccer_rr_bf_coupon_product_checks'] = 0;
                }
                $GLOBALS['intersoccer_rr_bf_coupon_product_checks']++;
                if (!is_object($product) || !method_exists($product, 'get_id')) {
                    return false;
                }
                $productIds = $this->limitList('product_ids');
                $excludedProducts = $this->limitList('excluded_product_ids');
                $categories = $this->limitList('product_categories');
                $excludedCategories = $this->limitList('excluded_product_categories');
                $valid = ($productIds === [] && $categories === []);
                $ids = [(int) $product->get_id()];
                if (method_exists($product, 'get_parent_id')) {
                    $parent = (int) $product->get_parent_id();
                    if ($parent > 0) {
                        $ids[] = $parent;
                    }
                }
                if ($productIds !== [] && array_intersect($ids, $productIds) !== []) {
                    $valid = true;
                }
                $cats = [];
                if (method_exists($product, 'get_category_ids')) {
                    foreach ((array) $product->get_category_ids() as $cat) {
                        $cat = (int) $cat;
                        if ($cat > 0) {
                            $cats[] = $cat;
                        }
                    }
                }
                if ($categories !== [] && array_intersect($cats, $categories) !== []) {
                    $valid = true;
                }
                if ($excludedProducts !== [] && array_intersect($ids, $excludedProducts) !== []) {
                    $valid = false;
                }
                if ($excludedCategories !== [] && array_intersect($cats, $excludedCategories) !== []) {
                    $valid = false;
                }
                return $valid;
            }

            /**
             * @param string $key
             * @return array<int,int>
             */
            private function limitList($key) {
                $all = (isset($GLOBALS['intersoccer_rr_bf_coupon_limits']) && is_array($GLOBALS['intersoccer_rr_bf_coupon_limits']))
                    ? $GLOBALS['intersoccer_rr_bf_coupon_limits']
                    : [];
                $row = (isset($all[$this->id]) && is_array($all[$this->id])) ? $all[$this->id] : [];
                $raw = (isset($row[$key]) && is_array($row[$key])) ? $row[$key] : [];
                $ids = [];
                foreach ($raw as $id) {
                    $id = (int) $id;
                    if ($id > 0) {
                        $ids[$id] = $id;
                    }
                }
                return array_values($ids);
            }
        }
    }
}

namespace InterSoccer\ReportsRosters\Services {

    /**
     * Bootstrap records wp_schedule_event and reads wp_next_scheduled from separate
     * globals, and its wp_clear_scheduled_hook stub returns without recording the hook.
     * Unqualified calls in this namespace use these fallbacks so a scheduled event
     * stays visible to the next check, and a clear is visible to tests.
     */
    if (!function_exists(__NAMESPACE__ . '\\wp_schedule_event')) {
        function wp_schedule_event($timestamp, $recurrence, $hook, $args = [], $wp_error = false) {
            $result = \wp_schedule_event($timestamp, $recurrence, $hook, $args, $wp_error);
            if ($result) {
                if (!isset($GLOBALS['intersoccer_test_wp_next_scheduled']) || !is_array($GLOBALS['intersoccer_test_wp_next_scheduled'])) {
                    $GLOBALS['intersoccer_test_wp_next_scheduled'] = [];
                }
                $key = (string) $hook . '|' . \maybe_serialize($args);
                $GLOBALS['intersoccer_test_wp_next_scheduled'][$key] = (int) $timestamp;
            }
            return $result;
        }
    }

    if (!function_exists(__NAMESPACE__ . '\\wp_clear_scheduled_hook')) {
        function wp_clear_scheduled_hook($hook, $args = [], $wp_error = false) {
            if (!isset($GLOBALS['intersoccer_test_wp_clear_scheduled_hook_log']) || !is_array($GLOBALS['intersoccer_test_wp_clear_scheduled_hook_log'])) {
                $GLOBALS['intersoccer_test_wp_clear_scheduled_hook_log'] = [];
            }
            $GLOBALS['intersoccer_test_wp_clear_scheduled_hook_log'][] = [
                'hook' => (string) $hook,
                'args' => $args,
            ];
            if (isset($GLOBALS['intersoccer_test_wp_next_scheduled']) && is_array($GLOBALS['intersoccer_test_wp_next_scheduled'])) {
                $key = (string) $hook . '|' . \maybe_serialize($args);
                unset($GLOBALS['intersoccer_test_wp_next_scheduled'][$key]);
            }
            return \wp_clear_scheduled_hook($hook, $args, $wp_error);
        }
    }
}

namespace InterSoccer\ReportsRosters\Tests\Services {

use InterSoccer\ReportsRosters\Core\Database;
use InterSoccer\ReportsRosters\Core\Logger;
use InterSoccer\ReportsRosters\Services\DailyBfSalesEmail;
use InterSoccer\ReportsRosters\Services\FinancialReportService;
use InterSoccer\ReportsRosters\Services\ProductTypeClassifierService;
use InterSoccer\ReportsRosters\Tests\TestCase;

class DailyBfSalesEmailCapturingLogger extends Logger {
    public $entries = [];

    public function __construct() {
    }

    public function log($level, $message, array $context = []) {
        $this->entries[] = [
            'level' => $level,
            'message' => $message,
            'context' => $context,
        ];
    }
}

class DailyBfSalesEmailFixtureWpdb extends \InterSoccerTestWpdb {
    public $queries = [];
    public $orders = [];
    public $itemMeta = [];
    /** @var array<int,array> WooCommerce refund records: parent order ID => list of refunds. */
    public $refunds = [];

    /**
     * Null means the translation table is missing. An array is the table's rows.
     *
     * @var array<int,array<string,mixed>>|null
     */
    public $translationRows = null;

    public function get_var($query = null, $x = 0, $y = 0) {
        $query = (string) $query;
        $plain = str_replace('\\', '', $query);
        if (strpos($plain, "post_type = 'shop_coupon'") !== false) {
            if (function_exists('intersoccer_rr_bf_note_db_call')) {
                \intersoccer_rr_bf_note_db_call();
            }
            return $this->couponPostId($plain);
        }
        if (stripos($plain, 'icl_translations') === false) {
            return parent::get_var($query, $x, $y);
        }
        if (function_exists('intersoccer_rr_bf_note_db_call')) {
            \intersoccer_rr_bf_note_db_call();
        }
        $this->queries[] = $query;
        if (stripos($query, 'SHOW TABLES') !== false) {
            return is_array($this->translationRows) ? ($this->prefix . 'icl_translations') : null;
        }
        if (!is_array($this->translationRows)) {
            return null;
        }
        if (preg_match('/element_id = (\d+) AND element_type = \'([^\']+)\'/', $query, $matches)) {
            $id = (int) $matches[1];
            $type = (string) $matches[2];
            foreach ($this->translationRows as $row) {
                if ((int) ($row['element_id'] ?? 0) === $id && (string) ($row['element_type'] ?? '') === $type) {
                    return (string) (int) ($row['trid'] ?? 0);
                }
            }
            return null;
        }
        if (preg_match('/trid = (\d+) AND element_type = \'([^\']+)\' AND source_language_code IS NULL/', $query, $matches)) {
            $trid = (int) $matches[1];
            $type = (string) $matches[2];
            foreach ($this->translationRows as $row) {
                $source = array_key_exists('source_language_code', $row) ? $row['source_language_code'] : null;
                if ((int) ($row['trid'] ?? 0) === $trid
                    && (string) ($row['element_type'] ?? '') === $type
                    && $source === null
                ) {
                    return (string) (int) ($row['element_id'] ?? 0);
                }
            }
            return null;
        }
        return null;
    }

    /**
     * Non-publish coupon rows visible only to the status fallback.
     * wc_get_coupon_id_by_code keeps using intersoccer_rr_bf_coupon_ids.
     *
     * @param string $query
     * @return string|null
     */
    private function couponPostId($query) {
        if (!preg_match("/post_status IN \\(([^)]*)\\)/", $query, $statusMatch)) {
            return null;
        }
        preg_match_all("/'([^']*)'/", $statusMatch[1], $statusNames);
        $allowed = [];
        foreach ($statusNames[1] as $status) {
            $allowed[(string) $status] = true;
        }
        if (!preg_match("/LOWER\\(post_title\\) = LOWER\\('([^']*)'\\)/", $query, $codeMatch)) {
            return null;
        }
        $code = strtolower(stripslashes((string) $codeMatch[1]));
        if ($code === '') {
            return null;
        }
        $rows = (isset($GLOBALS['intersoccer_rr_bf_coupon_posts']) && is_array($GLOBALS['intersoccer_rr_bf_coupon_posts']))
            ? $GLOBALS['intersoccer_rr_bf_coupon_posts']
            : [];
        $found = 0;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowCode = strtolower(trim((string) ($row['code'] ?? '')));
            $status = (string) ($row['status'] ?? '');
            $id = (int) ($row['id'] ?? 0);
            if ($rowCode !== $code || $id <= 0 || !isset($allowed[$status])) {
                continue;
            }
            if ($id > $found) {
                $found = $id;
            }
        }
        return $found > 0 ? (string) $found : null;
    }

    public function get_results($query = null, $output = OBJECT) {
        if (function_exists('intersoccer_rr_bf_note_db_call')) {
            \intersoccer_rr_bf_note_db_call();
        }
        $query = (string) $query;
        $this->queries[] = $query;
        if (strpos($query, '_billing_email') !== false && strpos($query, "post_type = 'shop_order'") !== false) {
            return $this->customerHistoryRows($query);
        }
        if (strpos($query, "post_type = 'shop_order'") !== false) {
            if (strpos($query, '_date_paid') !== false) {
                return $this->bookingRows($query);
            }
            if (strpos($query, "'wc-failed'") !== false || strpos($query, "'wc-pending'") !== false) {
                return $this->createdStatusRows($query);
            }
            if ($this->isOnHoldCreatedQuery($query)) {
                return $this->createdStatusRows($query);
            }
            return [];
        }
        if (preg_match('/order_item_id = (\d+)/', $query, $matches)) {
            return $this->metaRows((int) $matches[1]);
        }
        if (strpos($query, '_customer_user') !== false && strpos($query, 'post_id IN') !== false) {
            return $this->customerUserRows($query);
        }
        return [];
    }

    /**
     * @param string $query
     * @return array<int,object>
     */
    private function customerUserRows($query) {
        if (!preg_match('/post_id IN \(([^)]+)\)/', $query, $matches)) {
            return [];
        }
        $ids = array_map('intval', explode(',', $matches[1]));
        $rows = [];
        foreach ($ids as $id) {
            if ($id <= 0) {
                continue;
            }
            $meta = (isset(\InterSoccerRRTestMeta::$data[$id]) && is_array(\InterSoccerRRTestMeta::$data[$id]))
                ? \InterSoccerRRTestMeta::$data[$id]
                : [];
            if (!array_key_exists('_customer_user', $meta)) {
                continue;
            }
            $rows[] = (object) [
                'post_id' => $id,
                'meta_value' => (string) $meta['_customer_user'],
            ];
        }
        return $rows;
    }

    /**
     * @param string $query
     * @return array<int,object>
     */
    private function customerHistoryRows($query) {
        $statuses = $this->statusList($query);
        $rows = [];
        foreach ($this->orders as $order) {
            $status = isset($order['status']) ? (string) $order['status'] : 'wc-completed';
            if ($statuses !== [] && !in_array($status, $statuses, true)) {
                continue;
            }
            $id = (int) $order['id'];
            $meta = (isset(\InterSoccerRRTestMeta::$data[$id]) && is_array(\InterSoccerRRTestMeta::$data[$id]))
                ? \InterSoccerRRTestMeta::$data[$id]
                : [];
            $rows[] = (object) [
                'order_id' => $id,
                'post_status' => $status,
                'post_date' => (string) ($order['post_date'] ?? ''),
                'customer_user' => isset($meta['_customer_user']) ? (string) $meta['_customer_user'] : '0',
                'billing_email' => isset($meta['_billing_email']) ? (string) $meta['_billing_email'] : '',
                'date_paid' => isset($order['date_paid']) ? (string) $order['date_paid'] : '',
            ];
        }
        return $rows;
    }

    public function get_col($query = null, $x = 0) {
        if (function_exists('intersoccer_rr_bf_note_db_call')) {
            \intersoccer_rr_bf_note_db_call();
        }
        $query = (string) $query;
        $this->queries[] = $query;
        if (strpos($query, "'shop_order_refund'") !== false) {
            return array_map('strval', array_keys($this->refunds));
        }
        if (strpos($query, "order_item_type = 'coupon'") !== false && preg_match('/order_id = (\d+)/', $query, $matches)) {
            $orderId = (int) $matches[1];
            foreach ($this->orders as $order) {
                if ((int) ($order['id'] ?? 0) !== $orderId) {
                    continue;
                }
                $coupons = (isset($order['coupons']) && is_array($order['coupons'])) ? $order['coupons'] : [];
                $names = [];
                foreach ($coupons as $coupon) {
                    $coupon = trim((string) $coupon);
                    if ($coupon !== '') {
                        $names[] = $coupon;
                    }
                }
                return $names;
            }
        }
        return [];
    }

    private function isOnHoldCreatedQuery($query) {
        return strpos($query, "'wc-on-hold'") !== false
            && strpos($query, "'wc-completed'") === false
            && strpos($query, 'p.post_date') !== false;
    }

    private function createdStatusRows($query) {
        if (!preg_match("/p\\.post_date >= '([^']+)' AND p\\.post_date < '([^']+)'/", $query, $created)) {
            return [];
        }
        $statuses = $this->statusList($query);
        $rows = [];
        foreach ($this->orders as $order) {
            $status = isset($order['status']) ? (string) $order['status'] : 'wc-completed';
            if ($statuses !== [] && !in_array($status, $statuses, true)) {
                continue;
            }
            $postDate = (string) $order['post_date'];
            if (strcmp($postDate, $created[1]) < 0 || strcmp($postDate, $created[2]) >= 0) {
                continue;
            }
            foreach ($order['items'] as $item) {
                $rows[] = (object) [
                    'order_id' => $order['id'],
                    'order_date' => $order['post_date'],
                    'order_status' => $status,
                    'order_item_id' => $item['id'],
                    'order_item_name' => $item['name'],
                    'product_id' => (string) $item['product_id'],
                    'variation_id' => (string) $item['variation_id'],
                    'quantity' => (string) $item['qty'],
                    'line_total' => $item['total'],
                    'line_subtotal' => $item['subtotal'],
                    'line_tax' => $item['tax'],
                    'date_paid_gmt' => isset($order['date_paid']) ? (string) $order['date_paid'] : '',
                ];
            }
        }
        return $rows;
    }

    private function bookingRows($query) {
        if (strpos($query, '_date_paid') === false) {
            return [];
        }
        $paidStart = 1;
        $paidEnd = PHP_INT_MAX;
        $hasWindow = preg_match('/CAST\(paid_meta\.meta_value AS UNSIGNED\) >= (\d+) AND CAST\(paid_meta\.meta_value AS UNSIGNED\) < (\d+)/', $query, $paid);
        if ($hasWindow) {
            $paidStart = (int) $paid[1];
            $paidEnd = (int) $paid[2];
        } elseif (strpos($query, "paid_meta.meta_value <> '0'") === false) {
            return [];
        }
        $createdFallback = strpos($query, 'paid_meta.meta_value IS NULL') !== false;
        $createdStart = '';
        $createdEnd = '';
        if ($createdFallback) {
            if (!preg_match("/p\\.post_date >= '([^']+)' AND p\\.post_date < '([^']+)'/", $query, $created)) {
                return [];
            }
            $createdStart = $created[1];
            $createdEnd = $created[2];
        }
        $statuses = $this->statusList($query);
        $rows = [];
        foreach ($this->orders as $order) {
            if (!$this->orderIncluded($order, $paidStart, $paidEnd, $createdFallback, $createdStart, $createdEnd, $statuses)) {
                continue;
            }
            foreach ($order['items'] as $item) {
                $rows[] = (object) [
                    'order_id' => $order['id'],
                    'order_date' => $order['post_date'],
                    'order_status' => isset($order['status']) ? (string) $order['status'] : 'wc-completed',
                    'order_item_id' => $item['id'],
                    'order_item_name' => $item['name'],
                    'product_id' => (string) $item['product_id'],
                    'variation_id' => (string) $item['variation_id'],
                    'quantity' => (string) $item['qty'],
                    'line_total' => $item['total'],
                    'line_subtotal' => $item['subtotal'],
                    'line_tax' => $item['tax'],
                    'date_paid_gmt' => (string) $order['date_paid'],
                ];
            }
        }
        return $rows;
    }

    private function statusList($query) {
        if (!preg_match("/post_status IN \(([^)]+)\)/", $query, $matches)) {
            return [];
        }
        preg_match_all("/'(wc-[a-z0-9_-]+)'/", $matches[1], $found);
        return isset($found[1]) ? $found[1] : [];
    }

    private function orderIncluded(array $order, $paidStart, $paidEnd, $createdFallback, $createdStart, $createdEnd, array $statuses) {
        $status = isset($order['status']) ? (string) $order['status'] : 'wc-completed';
        if ($statuses !== [] && !in_array($status, $statuses, true)) {
            return false;
        }
        $raw = isset($order['date_paid']) ? (string) $order['date_paid'] : '';
        if ($raw !== '' && $raw !== '0') {
            $stamp = (int) $raw;
            return $stamp >= $paidStart && $stamp < $paidEnd;
        }
        if (!$createdFallback) {
            return false;
        }
        $postDate = (string) $order['post_date'];
        return strcmp($postDate, $createdStart) >= 0 && strcmp($postDate, $createdEnd) < 0;
    }

    private function metaRows($itemId) {
        $meta = isset($this->itemMeta[$itemId]) ? $this->itemMeta[$itemId] : [];
        $rows = [];
        foreach ($meta as $key => $value) {
            $rows[] = (object) [
                'meta_key' => $key,
                'meta_value' => $value,
            ];
        }
        return $rows;
    }
}

class DailyBfCouponProductStub {
    /** @var int */
    private $id;

    /** @var int */
    private $parent;

    /**
     * @param int $id
     * @param int $parent
     */
    public function __construct($id, $parent = 0) {
        $this->id = (int) $id;
        $this->parent = (int) $parent;
    }

    /**
     * @return int
     */
    public function get_id() {
        return $this->id;
    }

    /**
     * @return int
     */
    public function get_parent_id() {
        return $this->parent;
    }

    /**
     * @param string $name
     * @return string
     */
    public function get_attribute($name) {
        return '';
    }

    /**
     * @param string $type
     * @return bool
     */
    public function is_type($type) {
        if ($this->parent > 0) {
            return (string) $type === 'variation';
        }
        return (string) $type === 'simple';
    }
}

class DailyBfSalesEmailTest extends TestCase {
    /** @var DailyBfSalesEmailCapturingLogger */
    private $logger;

    /** @var DailyBfSalesEmailFixtureWpdb */
    private $wpdb;

    /** @var FinancialReportService */
    private $reports;

    protected function setUp(): void {
        parent::setUp();
        $this->resetDailyBfIsolation();
        $this->logger = new DailyBfSalesEmailCapturingLogger();
    }

    protected function tearDown(): void {
        $this->resetDailyBfIsolation();
        parent::tearDown();
    }

    /**
     * Drop state left by earlier tests: the email's static registration flag,
     * cron bookkeeping, options, and hook callbacks.
     *
     * Brain Monkey teardown is intentionally not called here. Container reset
     * and Patchwork restore forget redefinitions that later tests still use,
     * and this class does not install its own Monkey patches.
     */
    private function resetDailyBfIsolation(): void {
        if (isset($GLOBALS['intersoccer_rr_bf_wp_mail_log']) && is_array($GLOBALS['intersoccer_rr_bf_wp_mail_log'])) {
            foreach ($GLOBALS['intersoccer_rr_bf_wp_mail_log'] as $mail) {
                if (!is_array($mail) || empty($mail['attachment_copies']) || !is_array($mail['attachment_copies'])) {
                    continue;
                }
                foreach ($mail['attachment_copies'] as $copy) {
                    if (is_string($copy) && is_file($copy)) {
                        unlink($copy);
                    }
                }
            }
        }
        unset($GLOBALS['intersoccer_rr_bf_permalinks']);
        $resetStatics = \Closure::bind(static function () {
            self::$hooksRegistered = false;
            self::$instance = null;
        }, null, DailyBfSalesEmail::class);
        $resetStatics();

        if (!isset($GLOBALS['intersoccer_test_wp_hooks']) || !is_array($GLOBALS['intersoccer_test_wp_hooks'])) {
            $GLOBALS['intersoccer_test_wp_hooks'] = ['actions' => [], 'filters' => []];
        }
        if (!isset($GLOBALS['intersoccer_test_wp_hooks']['actions']) || !is_array($GLOBALS['intersoccer_test_wp_hooks']['actions'])) {
            $GLOBALS['intersoccer_test_wp_hooks']['actions'] = [];
        }
        if (!isset($GLOBALS['intersoccer_test_wp_hooks']['filters']) || !is_array($GLOBALS['intersoccer_test_wp_hooks']['filters'])) {
            $GLOBALS['intersoccer_test_wp_hooks']['filters'] = [];
        }
        $actionHooks = [
            DailyBfSalesEmail::CRON_HOOK,
            'admin_menu',
            'admin_init',
            'update_option',
            'update_option_' . DailyBfSalesEmail::OPTION_SETTINGS,
        ];
        foreach ($actionHooks as $hook) {
            if (empty($GLOBALS['intersoccer_test_wp_hooks']['actions'][$hook]) || !is_array($GLOBALS['intersoccer_test_wp_hooks']['actions'][$hook])) {
                continue;
            }
            foreach ($GLOBALS['intersoccer_test_wp_hooks']['actions'][$hook] as $priority => $callbacks) {
                if (!is_array($callbacks)) {
                    continue;
                }
                $kept = [];
                foreach ($callbacks as $entry) {
                    $callback = is_array($entry) ? ($entry['callback'] ?? null) : null;
                    $owner = is_array($callback) ? ($callback[0] ?? null) : null;
                    if ($owner === DailyBfSalesEmail::class || $owner instanceof DailyBfSalesEmail) {
                        continue;
                    }
                    $kept[] = $entry;
                }
                $GLOBALS['intersoccer_test_wp_hooks']['actions'][$hook][$priority] = $kept;
            }
        }
        foreach ([
            DailyBfSalesEmail::PAID_ORDER_STATUSES_FILTER,
            DailyBfSalesEmail::COMPOSITE_SEASON_TYPE_FILTER,
            DailyBfSalesEmail::ATTENTION_ORDER_STATUSES_FILTER,
            'wpml_object_id',
        ] as $filterHook) {
            unset($GLOBALS['intersoccer_test_wp_hooks']['filters'][$filterHook]);
        }

        $GLOBALS['intersoccer_test_option_store'] = [];
        $GLOBALS['intersoccer_rr_bf_wp_mail_log'] = [];
        $GLOBALS['intersoccer_rr_bf_wp_mail_fail'] = false;
        $GLOBALS['intersoccer_rr_bf_wp_mail_throw'] = false;
        $GLOBALS['intersoccer_rr_bf_wp_mail_error'] = '';
        $GLOBALS['intersoccer_rr_bf_wc_coupon_calls'] = 0;
        $GLOBALS['intersoccer_rr_bf_coupon_lookup_calls'] = 0;
        $GLOBALS['intersoccer_rr_bf_db_calls'] = 0;
        $GLOBALS['intersoccer_rr_bf_db_counting'] = false;
        $GLOBALS['intersoccer_rr_bf_shop_calls'] = [];
        $GLOBALS['intersoccer_rr_bf_shop_counting'] = false;
        unset($GLOBALS['intersoccer_rr_test_api_counting_enabled'], $GLOBALS['intersoccer_rr_test_api_call_counts']);
        $GLOBALS['intersoccer_test_emit_wp_hooks'] = false;
        $GLOBALS['intersoccer_test_wp_schedule_event_log'] = [];
        $GLOBALS['intersoccer_test_wp_next_scheduled'] = [];
        $GLOBALS['intersoccer_test_wp_clear_scheduled_hook_log'] = [];
        unset(
            $GLOBALS['intersoccer_test_current_user_caps'],
            $GLOBALS['intersoccer_test_current_user'],
            $GLOBALS['intersoccer_test_get_posts_callback'],
            $GLOBALS['intersoccer_test_post_titles'],
            $GLOBALS['intersoccer_test_post_parents'],
            $GLOBALS['intersoccer_test_apply_filters_callback'],
            $GLOBALS['intersoccer_rr_bf_coupon_ids'],
            $GLOBALS['intersoccer_rr_bf_coupon_posts'],
            $GLOBALS['intersoccer_rr_bf_coupon_expiries'],
            $GLOBALS['intersoccer_rr_bf_coupon_limits'],
            $GLOBALS['intersoccer_rr_bf_coupon_product_checks'],
            $GLOBALS['intersoccer_rr_bf_hpos_enabled']
        );
        global $intersoccer_test_wc_get_order_callback, $intersoccer_test_wc_get_orders_callback;
        $intersoccer_test_wc_get_order_callback = null;
        $intersoccer_test_wc_get_orders_callback = null;
        \InterSoccerRRTestMeta::reset();

        global $wpdb;
        if (class_exists('InterSoccerTestWpdb', false)) {
            $wpdb = new \InterSoccerTestWpdb();
        }
    }

    public function test_zurich_day_bucketing_includes_dst_edges(): void {
        $utc = new \DateTimeZone('UTC');

        $this->assertSame('2026-03-28', $this->ymdFromUtc('2026-03-28 22:59:59'));
        $this->assertSame('2026-03-29', $this->ymdFromUtc('2026-03-28 23:00:00'));
        $this->assertSame('2026-03-29', $this->ymdFromUtc('2026-03-29 21:59:59'));
        $this->assertSame('2026-03-30', $this->ymdFromUtc('2026-03-29 22:00:00'));

        $this->assertSame('2026-10-24', $this->ymdFromUtc('2026-10-24 21:59:59'));
        $this->assertSame('2026-10-25', $this->ymdFromUtc('2026-10-24 22:00:00'));
        $this->assertSame('2026-10-25', $this->ymdFromUtc('2026-10-25 22:59:59'));
        $this->assertSame('2026-10-26', $this->ymdFromUtc('2026-10-25 23:00:00'));

        $this->assertSame('2026-03-29', DailyBfSalesEmail::zurichYmdFromSiteLocal('2026-03-28 23:30:00', $utc));
        $this->assertSame('2026-03-28', DailyBfSalesEmail::zurichYmdFromSiteLocal('2026-03-28 22:30:00', $utc));
        $this->assertSame('2026-10-25', DailyBfSalesEmail::zurichYmdFromSiteLocal('2026-10-24 22:00:00', $utc));
        $this->assertSame('2026-10-24', DailyBfSalesEmail::zurichYmdFromSiteLocal('2026-10-24 21:59:59', $utc));
    }

    public function test_paid_versus_created_fallback_and_footer_note(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $this->seedCatalogue();
        $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        $html = $service->renderHtml($digest);

        $this->assertSame('2026-11-28', $digest['report_date']);
        $this->assertSame(3, $digest['daily']['order_count']);
        $this->assertFalse($digest['used_created_fallback']);
        $this->assertStringContainsString(DailyBfSalesEmail::FOOTER_PAID_DATE, $html);
        $this->assertStringNotContainsString('no paid date', $html);
        $this->assertStringNotContainsString('City Birthday', $html);
        $this->assertStringContainsString('Regional Tournament', $html);
        $this->assertStringNotContainsString('Excluded Camp', $html);
        $this->assertStringNotContainsString('secret-buyer@example.com', $html);
        $this->assertStringNotContainsString('Secret Child', $html);
    }

    public function test_strict_paid_is_the_default_and_on_hold_is_separate(): void {
        $this->assertSame(['wc-processing', 'wc-completed'], DailyBfSalesEmail::PAID_ORDER_STATUSES);
        $this->assertSame(['wc-processing', 'wc-completed'], DailyBfSalesEmail::paidOrderStatuses());

        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $this->seedCatalogue();
        $before = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        $this->wpdb->orders[] = [
            'id' => 601,
            'status' => 'wc-processing',
            'post_date' => '2026-11-28 13:00:00',
            'date_paid' => (string) $this->unix('2026-11-28 13:00:00'),
            'items' => [
                $this->item(6011, 'Processing Camp', 100, 1004, 1, '20.00', '20.00', '1.54'),
            ],
        ];
        $this->wpdb->orders[] = [
            'id' => 602,
            'status' => 'wc-on-hold',
            'post_date' => '2026-11-28 14:00:00',
            'items' => [
                $this->item(6021, 'Held Camp', 100, 1005, 1, '100.00', '100.00', '7.70'),
            ],
        ];
        $this->wpdb->orders[] = [
            'id' => 603,
            'status' => 'wc-refunded',
            'post_date' => '2026-11-28 15:00:00',
            'date_paid' => (string) $this->unix('2026-11-28 15:00:00'),
            'items' => [
                $this->item(6031, 'Refunded Status Camp', 100, 1006, 1, '80.00', '80.00', '6.16'),
            ],
        ];
        $this->wpdb->itemMeta[6011] = ['_intersoccer_canonical_activity_type' => 'camp'];
        $this->wpdb->itemMeta[6021] = ['_intersoccer_canonical_activity_type' => 'camp'];
        $this->wpdb->itemMeta[6031] = ['_intersoccer_canonical_activity_type' => 'camp'];

        $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        $html = $service->renderHtml($digest);
        $this->assertSame($before['daily']['order_count'] + 1, $digest['daily']['order_count']);
        $this->assertSame(
            $this->cents($before['daily']['net_inc_vat'] + 21.54),
            $this->cents($digest['daily']['net_inc_vat'])
        );
        $this->assertSame(1, $digest['daily_on_hold']['order_count']);
        $this->assertSame('107.70', $this->cents($digest['daily_on_hold']['net_inc_vat']));
        $this->assertStringContainsString('Processing Camp', $html);
        $this->assertStringContainsString('On hold yesterday: 1 orders, 107.70 CHF incl. VAT. Not included in the totals.', $html);
        $this->assertStringNotContainsString('Held Camp', $html);
        $this->assertStringNotContainsString('Refunded Status Camp', $html);
        $this->assertStringContainsString('<th>Daily qty</th><th>Daily incl. VAT</th><th>Campaign qty</th><th>Campaign incl. VAT</th>', $html);

        $paidSql = $this->bookingSql();
        $this->assertStringContainsString("'wc-processing'", $paidSql);
        $this->assertStringContainsString("'wc-completed'", $paidSql);
        $this->assertStringNotContainsString('paid_meta.meta_value IS NULL', $paidSql);
        $this->assertStringNotContainsString("'wc-on-hold'", $paidSql);
        $this->assertStringNotContainsString("'wc-refunded'", $paidSql);

        $onHoldSql = '';
        foreach ($this->wpdb->queries as $query) {
            if (strpos($query, "post_type = 'shop_order'") !== false && strpos($query, "'wc-on-hold'") !== false) {
                $onHoldSql = $query;
            }
        }
        $this->assertNotSame('', $onHoldSql);
        $this->assertStringContainsString('p.post_date', $onHoldSql);
        $this->assertStringContainsString('_line_tax', $onHoldSql);
        $this->assertStringNotContainsString('_date_paid', $onHoldSql);
    }

    public function test_paid_status_filter_replaces_the_default_set(): void {
        $GLOBALS['intersoccer_test_emit_wp_hooks'] = true;
        $filter = DailyBfSalesEmail::PAID_ORDER_STATUSES_FILTER;
        add_filter($filter, static function () {
            return ['wc-completed'];
        });
        try {
            $this->assertSame(['wc-completed'], DailyBfSalesEmail::paidOrderStatuses());
            $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
            $this->seedCatalogue();
            $this->wpdb->orders[] = [
                'id' => 604,
                'status' => 'wc-processing',
                'post_date' => '2026-11-28 13:00:00',
                'date_paid' => (string) $this->unix('2026-11-28 13:00:00'),
                'items' => [
                    $this->item(6041, 'Filtered Processing Camp', 100, 1007, 1, '15.00', '15.00', '1.16'),
                ],
            ];
            $this->wpdb->itemMeta[6041] = ['_intersoccer_canonical_activity_type' => 'camp'];
            $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
            $this->assertStringNotContainsString('Filtered Processing Camp', $service->renderHtml($digest));
            $this->assertStringNotContainsString("'wc-processing'", $this->bookingSql());
        } finally {
            unset($GLOBALS['intersoccer_test_wp_hooks']['filters'][$filter]);
            $GLOBALS['intersoccer_test_emit_wp_hooks'] = false;
        }
    }

    public function test_booking_report_default_path_is_unchanged(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $this->seedCatalogue();
        $this->reports->getFinancialBookingReport('2026-11-28', '2026-11-28');
        $sql = '';
        foreach ($this->wpdb->queries as $query) {
            if (strpos($query, "post_type = 'shop_order'") !== false && strpos($query, '_date_paid') === false) {
                $sql = $query;
            }
        }
        $this->assertNotSame('', $sql);
        $this->assertStringContainsString('p.post_date', $sql);
        $this->assertStringContainsString("'wc-completed'", $sql);
        $this->assertStringContainsString("'wc-processing'", $sql);
        $this->assertStringContainsString("'wc-on-hold'", $sql);
        $this->assertStringContainsString("'wc-refunded'", $sql);
        $this->assertStringNotContainsString('CAST(paid_meta.meta_value', $sql);
        unset($service);
    }

    public function test_footer_omits_created_fallback_when_every_order_was_paid(): void {
        $service = $this->enabledService([
            'start' => $this->unix('2026-11-29 00:00:00'),
            'expires' => $this->unix('2026-11-30 23:59:59'),
        ], 'ops@example.com');
        $this->seedCatalogue();
        $digest = $service->buildDigest($this->zurich('2026-11-30 08:00:00'));
        $html = $service->renderHtml($digest);

        $this->assertFalse($digest['used_created_fallback']);
        $this->assertStringContainsString(DailyBfSalesEmail::FOOTER_PAID_DATE, $html);
        $this->assertStringNotContainsString('no paid date', $html);
        $this->assertSame(1, $digest['daily']['order_count']);
    }

    public function test_vat_columns_include_ex_vat_and_inc_vat(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $this->seedCatalogue();
        $html = $service->renderHtml($service->buildDigest($this->zurich('2026-11-29 08:00:00')));

        $this->assertStringContainsString('<strong>414.95 CHF</strong> incl. VAT', $html);
        $this->assertStringContainsString('<th>Daily qty</th><th>Daily incl. VAT</th><th>Campaign qty</th><th>Campaign incl. VAT</th>', $html);
        $this->assertStringNotContainsString('Gross ex-VAT', $html);
        $this->assertStringNotContainsString('Net ex-VAT', $html);
        $this->assertStringContainsString('323.10', $html);

        $this->wpdb->orders = [[
            'id' => 700,
            'post_date' => '2026-11-28 10:00:00',
            'date_paid' => (string) $this->unix('2026-11-28 10:00:00'),
            'items' => [[
                'id' => 7001,
                'name' => 'Refunded Camp',
                'product_id' => 70,
                'variation_id' => 701,
                'qty' => 1,
                'subtotal' => '100.00',
                'total' => '100.00',
                'tax' => '7.70',
            ]],
        ]];
        $this->wpdb->itemMeta = [
            7001 => [
                '_intersoccer_canonical_activity_type' => 'camp',
                '_intersoccer_item_refund' => '50',
            ],
        ];
        // WooCommerce refund record for the refund of 50, linked to the line. The report
        // takes refunds only from WooCommerce refund records; the stored meta above is kept
        // but not read.
        $order = (new \InterSoccer\ReportsRosters\Tests\ReportAccuracy\FakeOrder(700, 'completed', '2026-11-28 10:00:00'))
            ->addLine(new \InterSoccer\ReportsRosters\Tests\ReportAccuracy\FakeLineItem(7001, ['subtotal' => 100.0, 'total' => 100.0], [
                '_line_tax' => '7.70',
            ]));
        $order->addRefund(new \InterSoccer\ReportsRosters\Tests\ReportAccuracy\FakeRefund(7009, 50.0, [
            new \InterSoccer\ReportsRosters\Tests\ReportAccuracy\FakeRefundLine(7001, -50.0),
        ]));
        $this->wpdb->refunds = [700 => [7009]];
        $previous_callback = $GLOBALS['intersoccer_test_wc_get_order_callback'] ?? null;
        $GLOBALS['intersoccer_test_wc_get_order_callback'] = static function ($id) use ($order) {
            return (int) $id === 700 ? $order : false;
        };

        try {
            $refunded = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        } finally {
            $GLOBALS['intersoccer_test_wc_get_order_callback'] = $previous_callback;
        }
        $camp = $this->typeByLabel($refunded['daily'], 'Camp');
        $this->assertSame('50.00', $this->cents($camp['net_ex_vat']));
        $this->assertSame('53.85', $this->cents($camp['net_inc_vat']));
        $refundedHtml = $service->renderHtml($refunded);
        $this->assertStringContainsString('<strong>53.85 CHF</strong> incl. VAT', $refundedHtml);
        $this->assertStringContainsString('53.85', $refundedHtml);
        $comparison = $this->htmlSection($refundedHtml, '<h3>Regions</h3>', '<h2>Running total since campaign start</h2>');
        $this->assertStringNotContainsString('>50.00<', $comparison);
    }

    public function test_coupon_window_includes_morning_after_expiry_and_skips_outside_days(): void {
        $this->assertWindow('2026-11-28 08:00:00', 'outside_window', false);
        $this->assertWindow('2026-11-29 07:59:00', 'before_send_time', false);
        $this->assertWindow('2026-11-29 08:00:00', 'sent', true);
        $this->assertWindow('2026-11-30 08:00:00', 'sent', true);
        $this->assertWindow('2026-12-01 08:00:00', 'sent', true);
        $this->assertWindow('2026-12-02 08:00:00', 'sent', true);

        $GLOBALS['intersoccer_rr_bf_wp_mail_log'] = [];
        $GLOBALS['intersoccer_test_option_store'][DailyBfSalesEmail::OPTION_STATE] = [];
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $service->runScheduled($this->zurich('2026-12-01 08:00:00'));
        $this->assertNotEmpty($GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $this->assertStringContainsString('2026-11-30', $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['subject']);
        $this->assertArrayHasKey('2026-11-30', $service->state()['sent_dates']);
    }

    public function test_end_of_day_and_midnight_expiry_share_the_final_send_morning(): void {
        $start = $this->unix('2026-11-18 00:00:00');
        $endOfDay = $this->unix('2026-11-30 23:59:59');
        $midnight = $this->unix('2026-12-01 00:00:00');

        foreach ([$endOfDay, $midnight] as $expires) {
            $this->assertTrue(DailyBfSalesEmail::zurichDayOverlapsWindow('2026-11-30', $start, $expires));
            $this->assertFalse(DailyBfSalesEmail::zurichDayOverlapsWindow('2026-12-01', $start, $expires));
            $this->assertTrue(DailyBfSalesEmail::isFinalCampaignDay('2026-11-30', $start, $expires));
            $this->assertFalse(DailyBfSalesEmail::isFinalCampaignDay('2026-12-01', $start, $expires));
            $this->assertFalse(DailyBfSalesEmail::isFinalCampaignDay('2026-11-29', $start, $expires));
        }
        $this->assertSame($endOfDay, DailyBfSalesEmail::effectiveExpiryUnix($endOfDay));
        $this->assertSame($endOfDay, DailyBfSalesEmail::effectiveExpiryUnix($midnight));

        $endOfDayCoupon = ['start' => $start, 'expires' => $endOfDay];
        $midnightCoupon = ['start' => $start, 'expires' => $midnight];
        $this->assertExpiryMorning($endOfDayCoupon, '2026-12-01 08:00:00', 'sent', true, '2026-11-30');
        $this->assertExpiryMorning($endOfDayCoupon, '2026-12-02 08:00:00', 'sent', true, '2026-11-30');
        $this->assertExpiryMorning($midnightCoupon, '2026-12-01 08:00:00', 'sent', true, '2026-11-30');
        $this->assertExpiryMorning($midnightCoupon, '2026-12-02 08:00:00', 'sent', true, '2026-11-30');
    }

    public function test_woo_coupon_midnight_expiry_is_stored_as_the_previous_day(): void {
        $zone = new \DateTimeZone('Europe/Zurich');
        $endOfDay = new \DateTime('2026-11-30 23:59:59', $zone);
        $midnight = new \WC_DateTime('2026-12-01 00:00:00', $zone);
        $GLOBALS['intersoccer_rr_bf_coupon_ids'] = ['END' => 71, 'MIDNIGHT' => 72, 'META' => 73];
        $GLOBALS['intersoccer_rr_bf_coupon_expiries'] = [
            71 => $endOfDay,
            72 => $midnight,
        ];
        \InterSoccerRRTestMeta::$data[73]['date_expires'] = (string) $midnight->getTimestamp();

        $service = $this->wooService();
        $method = new \ReflectionMethod(DailyBfSalesEmail::class, 'loadCouponFromWoo');
        $method->setAccessible(true);
        $end = $method->invoke($service, 'END');
        $mid = $method->invoke($service, 'MIDNIGHT');
        $meta = $method->invoke($service, 'META');
        $this->assertSame($endOfDay->getTimestamp(), $end['expires']);
        $this->assertSame($endOfDay->getTimestamp(), $mid['expires']);
        $this->assertSame($endOfDay->getTimestamp(), $meta['expires']);

        $settings = [
            'enabled' => true,
            'recipients' => 'ops@example.com',
            'send_time' => '08:00',
            'coupon_code' => 'MIDNIGHT',
            'campaign_start' => '2026-11-18',
        ];
        $GLOBALS['intersoccer_test_option_store'][DailyBfSalesEmail::OPTION_SETTINGS] = $settings;
        $this->assertSame('sent', $service->runScheduled($this->zurich('2026-12-01 08:00:00')));
        $this->assertStringContainsString('Final ', $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['subject']);
        $this->assertStringContainsString('2026-11-30', $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['subject']);
        $this->assertStringNotContainsString('2026-12-01', $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['subject']);

        $keptState = $service->state();
        $GLOBALS['intersoccer_rr_bf_wp_mail_log'] = [];
        $GLOBALS['intersoccer_test_option_store'] = [
            DailyBfSalesEmail::OPTION_SETTINGS => $settings,
            DailyBfSalesEmail::OPTION_STATE => $keptState,
        ];
        $again = $this->wooService();
        $this->assertSame('outside_window', $again->runScheduled($this->zurich('2026-12-02 08:00:00')));
        $this->assertSame([], $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $this->assertArrayHasKey('2026-11-30', $again->state()['sent_dates']);

        $GLOBALS['intersoccer_rr_bf_wp_mail_log'] = [];
        $GLOBALS['intersoccer_test_option_store'] = [
            DailyBfSalesEmail::OPTION_SETTINGS => [
                'enabled' => true,
                'recipients' => 'ops@example.com',
                'send_time' => '08:00',
                'coupon_code' => 'META',
                'campaign_start' => '2026-11-18',
            ],
        ];
        $fromMeta = $this->wooService();
        $this->assertSame('sent', $fromMeta->runScheduled($this->zurich('2026-12-01 08:00:00')));
        $this->assertStringStartsWith('Final ', $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['subject']);
        $this->assertStringContainsString('2026-11-30', $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['subject']);
        $GLOBALS['intersoccer_rr_bf_wp_mail_log'] = [];
        $GLOBALS['intersoccer_test_option_store'][DailyBfSalesEmail::OPTION_STATE] = [];
        $this->assertSame('sent', $fromMeta->runScheduled($this->zurich('2026-12-02 08:00:00')));
        $this->assertStringStartsWith('Final ', $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['subject']);
        $this->assertStringContainsString('2026-11-30', $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['subject']);
        $this->assertArrayHasKey('2026-11-30', $fromMeta->state()['sent_dates']);
        $GLOBALS['intersoccer_rr_bf_wp_mail_log'] = [];
        $this->assertSame('outside_window', $fromMeta->runScheduled($this->zurich('2026-12-03 08:00:00')));
        $this->assertSame([], $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
    }

    public function test_campaign_start_setting_and_woo_expiry_set_the_window(): void {
        $zone = new \DateTimeZone('Europe/Zurich');
        $GLOBALS['intersoccer_rr_bf_coupon_ids'] = ['BF' => 93];
        $GLOBALS['intersoccer_rr_bf_coupon_expiries'] = [
            93 => new \WC_DateTime('2026-11-30 23:59:59', $zone),
        ];
        \InterSoccerRRTestMeta::$data[93]['date_starts'] = '2026-12-20';
        \InterSoccerRRTestMeta::$data[93]['_date_starts'] = '2026-12-20';
        \InterSoccerRRTestMeta::$data[93]['date_expires'] = (string) $this->unix('2026-12-31 23:59:59');

        $service = $this->wooService();
        $GLOBALS['intersoccer_test_option_store'][DailyBfSalesEmail::OPTION_SETTINGS] = [
            'enabled' => true,
            'recipients' => 'ops@example.com',
            'send_time' => '08:00',
            'coupon_code' => 'BF',
            'campaign_start' => '2026-11-18',
        ];
        $this->logger->entries = [];

        $this->assertSame('outside_window', $service->runScheduled($this->zurich('2026-11-18 08:00:00')));
        $this->assertSame([], $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $this->assertSame('sent', $service->runScheduled($this->zurich('2026-11-19 08:00:00')));
        $this->assertStringContainsString('2026-11-18', $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['subject']);
        $this->assertStringNotContainsString('Final', $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['subject']);
        $GLOBALS['intersoccer_rr_bf_wp_mail_log'] = [];
        $this->assertSame('sent', $service->runScheduled($this->zurich('2026-12-31 08:00:00')));
        $this->assertSame('Final Daily sales report 2026-11-30', $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['subject']);
        $GLOBALS['intersoccer_rr_bf_wp_mail_log'] = [];
        $this->assertSame('outside_window', $service->runScheduled($this->zurich('2026-12-31 09:00:00')));
        $this->assertSame([], $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $this->assertNoAddressesLogged();

        ob_start();
        $service->renderPage();
        $html = (string) ob_get_clean();
        $this->assertStringContainsString('name="bf_campaign_start"', $html);
        $this->assertStringContainsString('value="2026-11-18"', $html);
        $this->assertStringContainsString('date_expires', $html);
        $this->assertStringNotContainsString('_date_starts', $html);
        $this->assertStringNotContainsString('date_starts', $html);
        $this->assertStringNotContainsString('notice-warning', $html);
        $this->assertStringContainsString('Totals are CHF incl. VAT', $html);
        $this->assertStringNotContainsString('inc-VAT', $html);
    }

    public function test_loader_start_is_ignored_and_the_setting_opens_the_window(): void {
        $service = $this->enabledService([
            'start' => $this->unix('2026-12-20 00:00:00'),
            'expires' => $this->unix('2026-11-30 23:59:59'),
        ], 'ops@example.com');
        $stored = $GLOBALS['intersoccer_test_option_store'][DailyBfSalesEmail::OPTION_SETTINGS];
        $stored['campaign_start'] = '2026-11-18';
        $GLOBALS['intersoccer_test_option_store'][DailyBfSalesEmail::OPTION_SETTINGS] = $stored;

        $this->assertSame('outside_window', $service->runScheduled($this->zurich('2026-11-18 08:00:00')));
        $this->assertSame('sent', $service->runScheduled($this->zurich('2026-11-19 08:00:00')));
        $this->assertStringContainsString('2026-11-18', $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['subject']);
    }

    public function test_missing_campaign_start_shows_a_notice_and_does_not_send(): void {
        $GLOBALS['intersoccer_rr_bf_coupon_ids'] = ['BF' => 94];
        $GLOBALS['intersoccer_rr_bf_coupon_expiries'] = [
            94 => new \WC_DateTime('2026-11-30 23:59:59', new \DateTimeZone('Europe/Zurich')),
        ];
        $service = $this->wooService();
        $saved = $service->handleAdminPost([
            'bf_save' => '1',
            '_wpnonce' => 'test',
            'bf_enabled' => '1',
            'bf_recipients' => 'ops@example.com',
            'bf_send_time' => '08:00',
            'bf_coupon_code' => 'BF',
            'bf_campaign_start' => '',
        ]);
        $this->assertTrue($saved['ok']);
        $this->assertSame('', $service->settings()['campaign_start']);

        $this->logger->entries = [];
        $this->assertSame('campaign_start_missing', $service->runScheduled($this->zurich('2026-11-29 08:00:00')));
        $this->assertSame([], $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $this->assertSame([], $service->state()['sent_dates']);
        $this->assertSame('campaign_start_missing', $service->state()['last_result']);
        $this->assertNoAddressesLogged();

        unset($_GET['bf_notice'], $_GET['bf_detail']);
        ob_start();
        $service->renderPage();
        $html = (string) ob_get_clean();
        $this->assertStringContainsString('Campaign start date is not set. The scheduled email will not send.', $html);
        $this->assertStringContainsString('notice-warning', $html);
        $warning = $this->htmlSection($html, 'notice-warning', '</div>');
        $this->assertStringNotContainsString('@', $warning);
        $this->assertStringNotContainsString('ops@example.com', $warning);
    }

    public function test_missing_coupon_expiry_shows_a_notice_and_does_not_send(): void {
        $GLOBALS['intersoccer_rr_bf_coupon_ids'] = ['BF' => 95];
        $service = $this->wooService();
        $GLOBALS['intersoccer_test_option_store'][DailyBfSalesEmail::OPTION_SETTINGS] = [
            'enabled' => true,
            'recipients' => 'ops@example.com',
            'send_time' => '08:00',
            'coupon_code' => 'BF',
            'campaign_start' => '2026-11-18',
        ];
        $this->logger->entries = [];
        $this->assertSame('coupon_missing_expiry', $service->runScheduled($this->zurich('2026-11-29 08:00:00')));
        $this->assertSame([], $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $this->assertSame([], $service->state()['sent_dates']);
        $this->assertSame('coupon_missing_expiry', $service->state()['last_result']);
        $this->assertNoAddressesLogged();

        unset($_GET['bf_notice'], $_GET['bf_detail']);
        ob_start();
        $service->renderPage();
        $html = (string) ob_get_clean();
        $this->assertStringContainsString('The coupon has no expiry date. The scheduled email will not send.', $html);
        $this->assertStringNotContainsString('Campaign start date is not set.', $html);
        $warning = $this->htmlSection($html, 'notice-warning', '</div>');
        $this->assertStringNotContainsString('@', $warning);
    }

    public function test_invalid_campaign_start_is_rejected_and_an_empty_start_can_be_saved(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $before = $service->settings();
        $rejected = $service->handleAdminPost([
            'bf_save' => '1',
            '_wpnonce' => 'test',
            'bf_enabled' => '1',
            'bf_recipients' => 'ops@example.com',
            'bf_send_time' => '08:00',
            'bf_coupon_code' => 'BF',
            'bf_campaign_start' => '2026-02-31',
        ]);
        $this->assertFalse($rejected['ok']);
        $this->assertSame('invalid_campaign_start', $rejected['code']);
        $this->assertStringContainsString('YYYY-MM-DD', $rejected['message']);
        $this->assertSame($before, $service->settings());

        $cleared = $service->handleAdminPost([
            'bf_save' => '1',
            '_wpnonce' => 'test',
            'bf_enabled' => '1',
            'bf_recipients' => 'ops@example.com',
            'bf_send_time' => '08:00',
            'bf_coupon_code' => 'BF',
            'bf_campaign_start' => '',
        ]);
        $this->assertTrue($cleared['ok']);
        $this->assertSame('', $service->settings()['campaign_start']);
        $this->logger->entries = [];
        $this->assertSame('campaign_start_missing', $service->runScheduled($this->zurich('2026-11-29 08:00:00')));
        $this->assertSame([], $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $this->assertNoAddressesLogged();
    }

    public function test_dst_mornings_still_send_inside_the_window(): void {
        $spring = $this->enabledService([
            'start' => $this->unix('2026-03-28 00:00:00'),
            'expires' => $this->unix('2026-03-28 23:59:59'),
        ], 'ops@example.com');
        $this->assertSame('sent', $spring->runScheduled($this->zurich('2026-03-29 08:00:00')));

        $GLOBALS['intersoccer_rr_bf_wp_mail_log'] = [];
        $GLOBALS['intersoccer_test_option_store'] = [];
        $autumn = $this->enabledService([
            'start' => $this->unix('2026-10-24 00:00:00'),
            'expires' => $this->unix('2026-10-24 23:59:59'),
        ], 'ops@example.com');
        $this->assertSame('sent', $autumn->runScheduled($this->zurich('2026-10-25 08:00:00')));
    }

    public function test_second_scheduled_send_in_the_same_window_is_not_sent(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $this->seedCatalogue();
        $now = $this->zurich('2026-11-29 08:00:00');
        $this->assertSame('sent', $service->runScheduled($now));
        $this->assertSame('already_sent', $service->runScheduled($now));
        $this->assertCount(1, $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $this->assertStringNotContainsString('[TEST]', $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['subject']);
        $this->assertSame(['2026-11-28' => $now->getTimestamp()], $service->state()['sent_dates']);
    }

    public function test_send_to_empty_invalid_and_mixed_lists_do_not_send_or_log_addresses(): void {
        $cases = [
            '' => 'empty_recipients',
            '   ' => 'empty_recipients',
            ',' => 'empty_recipients',
            'not-an-email' => 'invalid_recipient',
            'not-an-email, also-bad' => 'invalid_recipient',
            'ops@example.com;other@example.test' => 'invalid_recipient',
            'ops@example.com other@example.test' => 'invalid_recipient',
        ];
        foreach ($cases as $recipients => $reason) {
            $GLOBALS['intersoccer_rr_bf_wp_mail_log'] = [];
            $this->logger->entries = [];
            $service = $this->enabledService($this->novemberCoupon(), (string) $recipients);
            $this->assertSame($reason, $service->runScheduled($this->zurich('2026-11-29 08:00:00')), (string) $recipients);
            $this->assertSame([], $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
            $this->assertSame([], $service->state()['sent_dates']);
            $this->assertNoAddressesLogged();
        }

        $GLOBALS['intersoccer_rr_bf_wp_mail_log'] = [];
        $this->logger->entries = [];
        $mixed = $this->enabledService($this->novemberCoupon(), 'ops@example.com, not-an-email, other@example.test');
        $this->assertSame('sent', $mixed->runScheduled($this->zurich('2026-11-29 08:00:00')));
        $this->assertSame(
            ['ops@example.com', 'other@example.test'],
            $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['to']
        );
        $this->assertArrayHasKey('2026-11-28', $mixed->state()['sent_dates']);
        $this->assertNoAddressesLogged();
    }

    public function test_mixed_recipient_save_keeps_valid_addresses_and_notices_dropped_tokens(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'keep@example.com');
        $this->logger->entries = [];
        $result = $service->handleAdminPost([
            'bf_save' => '1',
            '_wpnonce' => 'test',
            'bf_enabled' => '1',
            'bf_recipients' => "ops@example.com, not-an-email, other@example.test\n",
            'bf_send_time' => '08:00',
            'bf_coupon_code' => 'BF',
            'bf_campaign_start' => '2026-11-28',
        ]);
        $this->assertTrue($result['ok']);
        $this->assertSame('saved', $result['code']);
        $this->assertStringContainsString('not-an-email', $result['message']);
        $this->assertStringNotContainsString('ops@example.com', $result['message']);
        $this->assertSame('ops@example.com, other@example.test', $service->settings()['recipients']);
        $this->assertSame('2026-11-28', $service->settings()['campaign_start']);
        $this->assertNoAddressesLogged();

        $_GET['bf_notice'] = $result['code'];
        $_GET['bf_detail'] = $result['message'];
        ob_start();
        $service->renderPage();
        $html = (string) ob_get_clean();
        unset($_GET['bf_notice'], $_GET['bf_detail']);
        $this->assertStringContainsString('notice-success', $html);
        $this->assertStringContainsString('not-an-email', $html);
        $this->assertNoAddressesLogged();
    }

    public function test_mixed_recipient_list_sends_only_to_valid_addresses(): void {
        $service = $this->enabledService(
            $this->novemberCoupon(),
            'ops@example.com, not-an-email, bad;token, other@example.test'
        );
        $this->logger->entries = [];
        $this->assertSame('sent', $service->runScheduled($this->zurich('2026-11-29 08:00:00')));
        $this->assertCount(1, $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $this->assertSame(
            ['ops@example.com', 'other@example.test'],
            $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['to']
        );
        $this->assertSame('sent', $service->state()['last_result']);
        $this->assertNoAddressesLogged();
    }

    public function test_all_invalid_recipients_fail_on_save_and_send_without_logging_addresses(): void {
        $direct = $this->enabledService($this->novemberCoupon(), 'not-an-email, also-bad');
        $this->logger->entries = [];
        $this->assertSame('invalid_recipient', $direct->runScheduled($this->zurich('2026-11-29 08:00:00')));
        $this->assertSame([], $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $this->assertSame([], $direct->state()['sent_dates']);
        $this->assertNoAddressesLogged();

        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $this->logger->entries = [];
        $saved = $service->handleAdminPost([
            'bf_save' => '1',
            '_wpnonce' => 'test',
            'bf_enabled' => '1',
            'bf_recipients' => 'not-an-email, also-bad',
            'bf_send_time' => '08:00',
            'bf_coupon_code' => 'BF',
            'bf_campaign_start' => '2026-11-28',
        ]);
        $this->assertFalse($saved['ok']);
        $this->assertSame('invalid_recipient', $saved['code']);
        $this->assertStringContainsString('not-an-email', $saved['message']);
        $this->assertStringContainsString('also-bad', $saved['message']);
        $this->assertSame('', $service->settings()['recipients']);
        $this->assertStringNotContainsString('Test email sent', $saved['message']);
        $this->assertNoAddressesLogged();

        $this->assertSame('empty_recipients', $service->runScheduled($this->zurich('2026-11-29 08:00:00')));
        $this->assertSame([], $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $this->assertSame([], $service->state()['sent_dates']);
        $this->assertNoAddressesLogged();
    }

    public function test_empty_recipient_list_saves_a_clear_result_and_does_not_send(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $this->logger->entries = [];
        $saved = $service->handleAdminPost([
            'bf_save' => '1',
            '_wpnonce' => 'test',
            'bf_enabled' => '1',
            'bf_recipients' => ' , ',
            'bf_send_time' => '09:30',
            'bf_coupon_code' => 'BF',
            'bf_campaign_start' => '2026-11-28',
        ]);
        $this->assertFalse($saved['ok']);
        $this->assertSame('empty_recipients', $saved['code']);
        $this->assertStringContainsString('empty', $saved['message']);
        $this->assertSame('', $service->settings()['recipients']);
        $this->assertSame('09:30', $service->settings()['send_time']);
        $this->assertNoAddressesLogged();

        $this->assertSame('empty_recipients', $service->runScheduled($this->zurich('2026-11-29 09:30:00')));
        $this->assertSame([], $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $this->assertSame('empty_recipients', $service->state()['last_result']);
        $this->assertNoAddressesLogged();
    }

    public function test_valid_send_to_list_is_mailed_once_without_logging_addresses(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com, other@example.test');
        $this->assertSame('sent', $service->runScheduled($this->zurich('2026-11-29 08:00:00')));
        $this->assertCount(1, $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $this->assertSame(
            ['ops@example.com', 'other@example.test'],
            $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['to']
        );
        $this->assertStringNotContainsString('ops@example.com', $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['message']);
        $this->assertNoAddressesLogged();
    }

    public function test_region_buckets_group_french_german_and_english_labels(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $paid = (string) $this->unix('2026-11-28 10:00:00');
        $orders = [];
        $meta = [];
        $add = function ($id, $name, $itemMeta) use (&$orders, &$meta, $paid) {
            $orders[] = [
                'id' => $id,
                'post_date' => '2026-11-28 10:00:00',
                'date_paid' => $paid,
                'items' => [
                    $this->item($id * 10, $name, $id, 0, 1, '10.00', '10.00', '0.77'),
                ],
            ];
            $itemMeta['_intersoccer_canonical_activity_type'] = 'camp';
            $meta[$id * 10] = $itemMeta;
        };
        $add(801, 'Canonical Geneva Camp', ['_intersoccer_canonical_canton' => 'geneva']);
        $add(802, 'French Label Camp', ['Canton / Région' => 'Genève']);
        $add(803, 'German Label Camp', ['Kanton / Region' => 'Genf']);
        $add(804, 'English Geneva Camp', ['Canton / Region' => 'Geneva']);
        $add(805, 'French Basel Camp', ['Canton / Region' => 'Bâle']);
        $add(806, 'English Basel Camp', ['pa_canton-region' => 'Basel']);
        $add(807, 'Product Region Camp', []);
        $add(808, 'Canonical Vaud Camp', [
            '_intersoccer_canonical_canton' => 'vaud',
            'Canton / Région' => 'Genf',
        ]);
        $this->wpdb->orders = $orders;
        $this->wpdb->itemMeta = $meta;
        \InterSoccerRRTestMeta::$data[807]['attribute_pa_canton-region'] = 'Zurich';

        $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        $this->assertSame(4, $this->regionByLabel($digest['daily'], 'Geneva/Versoix')['quantity']);
        $this->assertSame(2, $this->regionByLabel($digest['daily'], 'Basel')['quantity']);
        $this->assertSame(1, $this->regionByLabel($digest['daily'], 'Zurich')['quantity']);
        $this->assertSame(1, $this->regionByLabel($digest['daily'], 'Vaud')['quantity']);

        $html = $service->renderHtml($digest);
        $this->assertStringContainsString('<h3>Regions</h3>', $html);
        $this->assertStringContainsString('Geneva/Versoix', $html);
        $this->assertStringContainsString('>Basel<', $html);
        $this->assertStringContainsString('Zurich', $html);
        $this->assertStringNotContainsString('Basel-Stadt', $html);
        $this->assertStringNotContainsString('Genève', $html);
        $this->assertStringNotContainsString('Genf', $html);
        $this->assertStringNotContainsString('Bâle', $html);
    }

    public function test_seasons_normalize_and_easter_promotes_spring_camps_only(): void {
        $this->assertTrue(DailyBfSalesEmail::COMPOSITE_SEASON_TYPE_LABELS);
        $this->assertTrue(DailyBfSalesEmail::compositeSeasonTypeLabels());

        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $paid = (string) $this->unix('2026-11-28 10:00:00');
        $orders = [];
        $meta = [];
        $add = function ($id, $name, $type, array $itemMeta) use (&$orders, &$meta, $paid) {
            $orders[] = [
                'id' => $id,
                'post_date' => '2026-11-28 10:00:00',
                'date_paid' => $paid,
                'items' => [
                    $this->item($id * 10, $name, $id, 0, 1, '10.00', '10.00', '0.77'),
                ],
            ];
            $itemMeta['_intersoccer_canonical_activity_type'] = $type;
            $meta[$id * 10] = $itemMeta;
        };
        $add(901, 'Monday Course', 'course', ['Saison (Programm)' => 'Hiver']);
        $add(902, 'Easter skills course', 'course', ['Jahreszeit' => 'Frühling']);
        $add(903, 'Plain Camp', 'camp', ['Season' => 'Spring']);
        $add(904, 'Lakeside Camp', 'camp', ['Saison' => 'Printemps', 'Semaine de camp' => 'Pâques']);
        $add(905, 'Holiday Camp', 'camp', ['Season' => 'Ostern']);
        $add(906, 'Skills Course', 'course', ['attribute_pa_program-season' => 'Paques']);
        $this->wpdb->orders = $orders;
        $this->wpdb->itemMeta = $meta;

        $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        $daily = $digest['daily'];
        $this->assertSame(1, $this->seasonTypeByLabel($daily, 'Winter Courses')['quantity']);
        $this->assertSame(1, $this->seasonTypeByLabel($daily, 'Spring Courses')['quantity']);
        $this->assertSame(1, $this->seasonTypeByLabel($daily, 'Spring Camps')['quantity']);
        $this->assertSame(2, $this->seasonTypeByLabel($daily, 'Easter Camps')['quantity']);
        $this->assertSame(1, $this->seasonTypeByLabel($daily, 'Easter Courses')['quantity']);
        $this->assertSame(1, $this->seasonByLabel($daily, 'Winter')['quantity']);
        $this->assertSame(2, $this->seasonByLabel($daily, 'Spring')['quantity']);
        $this->assertSame(3, $this->seasonByLabel($daily, 'Easter')['quantity']);

        $html = $service->renderHtml($digest);
        $this->assertStringContainsString('<h3>Regions</h3>', $html);
        $this->assertStringContainsString('<h3>Season and type</h3>', $html);
        $this->assertStringContainsString('<h3>Products</h3>', $html);
        $this->assertStringContainsString('Winter Courses', $html);
        $this->assertStringContainsString('Easter Camps', $html);
        $this->assertStringContainsString('Spring Courses', $html);
        $this->assertStringNotContainsString('<h3>Seasons</h3>', $html);
        $this->assertStringNotContainsString('<th>Product type</th>', $html);

        $GLOBALS['intersoccer_test_emit_wp_hooks'] = true;
        $filter = DailyBfSalesEmail::COMPOSITE_SEASON_TYPE_FILTER;
        add_filter($filter, static function () {
            return false;
        });
        try {
            $this->assertFalse(DailyBfSalesEmail::compositeSeasonTypeLabels());
            $split = $service->renderHtml($digest);
            $this->assertStringContainsString('<h3>Seasons</h3>', $split);
            $this->assertStringContainsString('<th>Product type</th>', $split);
            $this->assertStringContainsString('<h3>Regions</h3>', $split);
            $this->assertStringNotContainsString('Winter Courses', $split);
            $this->assertStringNotContainsString('Easter Camps', $split);
            $this->assertStringNotContainsString('<h3>Season and type</h3>', $split);
            $this->assertStringContainsString('Easter', $split);
            $this->assertStringContainsString('Spring', $split);
        } finally {
            unset($GLOBALS['intersoccer_test_wp_hooks']['filters'][$filter]);
            $GLOBALS['intersoccer_test_emit_wp_hooks'] = false;
        }
    }

    public function test_easter_season_field_counts_when_the_camp_term_does_not_mention_easter(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $paid = (string) $this->unix('2026-11-28 10:00:00');
        $this->wpdb->orders = [
            [
                'id' => 921,
                'post_date' => '2026-11-28 10:00:00',
                'date_paid' => $paid,
                'items' => [
                    $this->item(9210, 'Sample Camp B', 921, 0, 1, '10.00', '10.00', '0.77'),
                ],
            ],
        ];
        $this->wpdb->itemMeta = [
            9210 => [
                '_intersoccer_canonical_activity_type' => 'camp',
                'Season' => 'Easter',
                'Camp Terms' => 'Week 1: March 22-25 (4 days)',
            ],
        ];
        $GLOBALS['intersoccer_test_get_posts_callback'] = static function ($args) {
            $type = isset($args['post_type']) ? (string) $args['post_type'] : '';
            if ($type === 'product') {
                return [8601];
            }
            return [];
        };
        $GLOBALS['intersoccer_test_post_titles'] = [
            8601 => 'Sample Camp A',
        ];
        \InterSoccerRRTestMeta::$data[8601] = [
            '_intersoccer_product_type' => 'camp',
            'attribute_pa_program-season' => 'Easter',
            'attribute_pa_program-year' => '2027',
            'attribute_pa_camp-terms' => 'Week 1: March 22-25 (4 days)',
            '_camp_start_date' => '2027-03-22',
        ];
        try {
            $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
            $this->assertSame(1, $this->seasonTypeByLabel($digest['daily'], 'Easter Camps')['quantity']);
            $this->assertSame(1, $this->seasonByLabel($digest['daily'], 'Easter')['quantity']);
            $this->assertSame(['Sample Camp A'], $this->bookingLabels($digest['zero_bookings']));
            $this->assertSame('Easter', $digest['zero_bookings'][0]['season']);
        } finally {
            unset($GLOBALS['intersoccer_test_get_posts_callback'], $GLOBALS['intersoccer_test_post_titles']);
        }
    }

    public function test_empty_course_season_meta_uses_terms_then_the_item_name(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $paid = (string) $this->unix('2026-11-28 10:00:00');
        $lines = [
            [9811, 'course', 'North City Spring/Summer Football Courses 2027', ['Season' => '']],
            [9812, 'course', 'East City Fruhjahrs-/Sommerfussballkurse 2027', []],
            [9813, 'course', 'East City Frühjahrs-/Sommerfussballkurse 2027', []],
            [9814, 'course', 'North City Autumn Football Courses 2026', []],
            [9815, 'course', "Cours de foot d'automne East City 2026", []],
            [9816, 'course', 'North City Winter Indoor Football Courses 2027', []],
            [9817, 'course', "Cours de foot d'hiver North City 2027", []],
            [9818, 'course', 'East City Winter Fussballkurse 2027', []],
            [9819, 'course', 'North City Winter Indoor Football Courses 2027', ['Season' => 'Autumn']],
            [9820, 'course', 'East City Frühjahrs-/Sommerfussballkurse 2027', ['Saison' => 'Hiver']],
            [9821, 'course', 'North City Winter Indoor Football Courses 2027', ['Camp Terms' => 'Autumn week']],
            [9822, 'camp', 'North City Easter Camp', ['Semaine de camp' => 'Printemps']],
            [9823, 'course', 'North City Easter Course', ['Semaine de camp' => 'Printemps']],
            [9824, 'camp', 'North City Spring Camp', []],
        ];
        $orders = [];
        $meta = [];
        foreach ($lines as $line) {
            $id = $line[0];
            $orders[] = [
                'id' => $id,
                'post_date' => '2026-11-28 10:00:00',
                'date_paid' => $paid,
                'items' => [
                    $this->item($id * 10, $line[2], $id, 0, 1, '10.00', '10.00', '0.00'),
                ],
            ];
            $itemMeta = $line[3];
            $itemMeta['_intersoccer_canonical_activity_type'] = $line[1];
            $meta[$id * 10] = $itemMeta;
        }
        $this->wpdb->orders = $orders;
        $this->wpdb->itemMeta = $meta;

        $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        $daily = $digest['daily'];
        $this->assertSame(4, $this->seasonTypeByLabel($daily, 'Spring Courses')['quantity']);
        $this->assertSame(4, $this->seasonTypeByLabel($daily, 'Autumn Courses')['quantity']);
        $this->assertSame(4, $this->seasonTypeByLabel($daily, 'Winter Courses')['quantity']);
        $this->assertSame(1, $this->seasonTypeByLabel($daily, 'Easter Camps')['quantity']);
        $this->assertSame(1, $this->seasonTypeByLabel($daily, 'Spring Camps')['quantity']);
        foreach ($daily['season_types'] as $row) {
            $this->assertNotSame('Courses', $row['label'] ?? '');
        }
    }

    public function test_failed_and_pending_orders_list_order_number_date_and_link_only(): void {
        $this->assertSame(['wc-failed', 'wc-pending'], DailyBfSalesEmail::ATTENTION_ORDER_STATUSES);
        $this->assertSame(['wc-failed', 'wc-pending'], DailyBfSalesEmail::attentionOrderStatuses());

        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $this->wpdb->orders = [
            [
                'id' => 711,
                'status' => 'wc-failed',
                'post_date' => '2026-11-28 10:30:00',
                'date_paid' => '',
                'items' => [
                    $this->item(7111, 'Failed Camp', 711, 0, 1, '10.00', '10.00', '0.77'),
                    $this->item(7112, 'Failed Camp Extra', 711, 0, 1, '5.00', '5.00', '0.39'),
                ],
            ],
            [
                'id' => 716,
                'status' => 'wc-failed',
                'post_date' => '2026-11-29 09:15:00',
                'date_paid' => '',
                'items' => [
                    $this->item(7161, 'Older Failed Camp', 716, 0, 1, '10.00', '10.00', '0.77'),
                ],
            ],
            [
                'id' => 712,
                'status' => 'wc-pending',
                'post_date' => '2026-11-30 16:05:00',
                'date_paid' => '',
                'items' => [
                    $this->item(7121, 'Pending Course', 712, 0, 1, '10.00', '10.00', '0.77'),
                ],
            ],
            [
                'id' => 713,
                'status' => 'wc-cancelled',
                'post_date' => '2026-11-29 11:00:00',
                'date_paid' => '',
                'items' => [
                    $this->item(7131, 'Cancelled Camp', 713, 0, 1, '10.00', '10.00', '0.77'),
                ],
            ],
            [
                'id' => 714,
                'status' => 'wc-on-hold',
                'post_date' => '2026-11-30 12:00:00',
                'date_paid' => '',
                'items' => [
                    $this->item(7141, 'Held Created Camp', 714, 0, 1, '10.00', '10.00', '0.77'),
                ],
            ],
            [
                'id' => 715,
                'status' => 'wc-failed',
                'post_date' => '2026-11-27 23:00:00',
                'date_paid' => '',
                'items' => [
                    $this->item(7151, 'Earlier Failed Camp', 715, 0, 1, '10.00', '10.00', '0.77'),
                ],
            ],
            [
                'id' => 717,
                'status' => 'wc-pending',
                'post_date' => '2026-12-01 08:00:00',
                'date_paid' => '',
                'items' => [
                    $this->item(7171, 'Later Pending Course', 717, 0, 1, '10.00', '10.00', '0.77'),
                ],
            ],
        ];
        $this->wpdb->itemMeta = [
            7111 => [
                '_intersoccer_canonical_activity_type' => 'camp',
                'Attendee Name' => 'Secret Child',
                'Parent Phone' => '079 555 12 12',
                'Emergency Phone' => '+41 79 123 45 67',
            ],
            7112 => [
                'Attendee Name' => 'Secret Child',
            ],
            7121 => [
                '_intersoccer_canonical_activity_type' => 'course',
                'Attendee Name' => 'Pending Child',
            ],
        ];
        \InterSoccerRRTestMeta::$data[711]['_billing_email'] = 'booker@example.com';
        \InterSoccerRRTestMeta::$data[711]['_billing_phone'] = '+41 79 123 45 67';
        \InterSoccerRRTestMeta::$data[711]['_billing_first_name'] = 'Secret Booker';
        \InterSoccerRRTestMeta::$data[712]['_billing_email'] = 'pending@example.test';

        $digest = $service->buildDigest($this->zurich('2026-12-01 08:00:00'));
        $numbers = [];
        foreach ($digest['attention_orders'] as $order) {
            $this->assertSame(['order_number', 'created_at', 'admin_url'], array_keys($order));
            $numbers[] = $order['order_number'];
        }
        $this->assertSame(['712', '716', '711'], $numbers);
        $this->assertSame('2026-11-30 16:05', $digest['attention_orders'][0]['created_at']);
        $this->assertSame('2026-11-29 09:15', $digest['attention_orders'][1]['created_at']);
        $this->assertSame('2026-11-28 10:30', $digest['attention_orders'][2]['created_at']);
        $this->assertStringContainsString('post.php?post=712&action=edit', $digest['attention_orders'][0]['admin_url']);
        $this->assertStringNotContainsString('wc-orders&action=edit', $digest['attention_orders'][0]['admin_url']);

        $html = $service->renderHtml($digest);
        $this->assertStringContainsString('<h3>Failed and pending orders</h3>', $html);
        $this->assertStringContainsString('>711<', $html);
        $this->assertStringContainsString('2026-11-28 10:30', $html);
        $this->assertStringContainsString('post.php?post=711&action=edit', $html);
        $this->assertStringContainsString('>716<', $html);
        $this->assertStringContainsString('2026-11-29 09:15', $html);
        $this->assertStringContainsString('>712<', $html);
        $this->assertStringContainsString('2026-11-30 16:05', $html);
        $this->assertTrue(strpos($html, '>712<') < strpos($html, '>716<'));
        $this->assertTrue(strpos($html, '>716<') < strpos($html, '>711<'));
        $this->assertStringNotContainsString('>713<', $html);
        $this->assertStringNotContainsString('>714<', $html);
        $this->assertStringNotContainsString('>715<', $html);
        $this->assertStringNotContainsString('>717<', $html);
        $this->assertStringNotContainsString('Cancelled Camp', $html);
        $this->assertStringNotContainsString('Held Created Camp', $html);
        $this->assertStringNotContainsString('Earlier Failed Camp', $html);
        $this->assertStringNotContainsString('Secret Child', $html);
        $this->assertStringNotContainsString('Secret Booker', $html);
        $this->assertStringNotContainsString('Pending Child', $html);
        $this->assertStringNotContainsString('booker@example.com', $html);
        $this->assertStringNotContainsString('pending@example.test', $html);
        $this->assertStringNotContainsString('mailto:', $html);
        $this->assertStringNotContainsString('+41 79 123 45 67', $html);
        $this->assertStringNotContainsString('079 555 12 12', $html);
        $this->assertSame(0, preg_match('/\+\d[\d\s().-]{6,}/', $html));
        $this->assertSame(0, preg_match('/\b0\d{2}[\s.-]?\d{3}[\s.-]?\d{2}[\s.-]?\d{2}\b/', $html));
        $this->assertSame(1, substr_count($html, 'post.php?post=711&action=edit'));

        $attentionSql = '';
        foreach ($this->wpdb->queries as $query) {
            if (strpos($query, "'wc-failed'") !== false) {
                $attentionSql = $query;
                break;
            }
        }
        $this->assertNotSame('', $attentionSql);
        $this->assertStringContainsString("'wc-pending'", $attentionSql);
        $this->assertStringContainsString('p.post_date', $attentionSql);
        $this->assertStringContainsString("p.post_date >= '2026-11-28 00:00:00'", $attentionSql);
        $this->assertStringContainsString("p.post_date < '2026-12-01 00:00:00'", $attentionSql);
        $this->assertStringNotContainsString('_date_paid', $attentionSql);
        $this->assertStringNotContainsString("'wc-cancelled'", $attentionSql);
        $this->assertStringNotContainsString("'wc-on-hold'", $attentionSql);

        $GLOBALS['intersoccer_test_emit_wp_hooks'] = true;
        $filter = DailyBfSalesEmail::ATTENTION_ORDER_STATUSES_FILTER;
        add_filter($filter, static function () {
            return ['wc-failed'];
        });
        try {
            $narrow = $service->buildDigest($this->zurich('2026-12-01 08:00:00'));
            $narrowNumbers = [];
            foreach ($narrow['attention_orders'] as $order) {
                $narrowNumbers[] = $order['order_number'];
            }
            $this->assertSame(['716', '711'], $narrowNumbers);
        } finally {
            unset($GLOBALS['intersoccer_test_wp_hooks']['filters'][$filter]);
            $GLOBALS['intersoccer_test_emit_wp_hooks'] = false;
        }
    }

    public function test_product_lines_reconcile_to_type_totals_and_the_booking_report(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $this->seedCatalogue();
        $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        $daily = $digest['daily'];

        $this->assertProductLinesMatchTypes($daily);
        $camp = $this->typeByLabel($daily, 'Camp');
        $course = $this->typeByLabel($daily, 'Course');
        $this->assertSame(3, $camp['quantity']);
        $this->assertSame('300.00', $this->cents($camp['net_ex_vat']));
        $this->assertSame('323.10', $this->cents($camp['net_inc_vat']));
        $this->assertSame('80.00', $this->cents($course['gross_ex_vat']));
        $this->assertSame('30.00', $this->cents($course['discounts']));
        $this->assertSame('50.00', $this->cents($course['net_ex_vat']));

        $alpine = $this->productByLabel($daily, 'Alpine Camp Week');
        $this->assertSame(3, $alpine['quantity']);
        $this->assertSame('300.00', $this->cents($alpine['net_ex_vat']));

        $report = $this->reports->getFinancialBookingReport(
            '2026-11-28',
            '2026-11-28',
            '',
            '',
            DailyBfSalesEmail::paidWindowOptions('2026-11-28', '2026-11-28', new \DateTimeZone('Europe/Zurich'))
        );
        foreach ($daily['types'] as $type) {
            $reported = (float) $report['revenue_by_type'][$type['key']]['net'];
            $this->assertSame($this->cents($reported), $this->cents($type['net_ex_vat']), $type['label']);
        }

        $sql = $this->bookingSql();
        $this->assertStringContainsString('_date_paid', $sql);
        $this->assertStringContainsString('wc-completed', $sql);
        $this->assertStringContainsString('wc-processing', $sql);
        $this->assertStringNotContainsString('paid_meta.meta_value IS NULL', $sql);
        $this->assertStringNotContainsString('wc-on-hold', $sql);
        $this->assertStringNotContainsString('wc-refunded', $sql);
        $this->assertFalse(stripos($sql, 'INSERT') !== false, $sql);
        $this->assertFalse(stripos($sql, 'UPDATE') !== false, $sql);
        $this->assertFalse(stripos($sql, 'DELETE') !== false, $sql);

        $html = $service->renderHtml($digest);
        $this->assertStringContainsString('page=intersoccer-reports', $html);
        $this->assertStringContainsString('start_date=2026-11-28', $html);
        $this->assertStringContainsString('end_date=2026-11-28', $html);
    }

    public function test_running_total_reconciles_to_the_booking_report_and_daily_sum(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $this->seedCatalogue();
        $dayOne = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        $dayTwo = $service->buildDigest($this->zurich('2026-11-30 08:00:00'));

        $this->assertSame(1, $dayTwo['daily']['order_count']);
        $this->assertSame('40.00', $this->cents($dayTwo['daily']['net_ex_vat']));
        $this->assertTrue($dayTwo['campaign_started']);
        $this->assertSame(4, $dayTwo['campaign']['order_count']);
        $this->assertSame(
            $this->cents($dayOne['daily']['net_ex_vat'] + $dayTwo['daily']['net_ex_vat']),
            $this->cents($dayTwo['campaign']['net_ex_vat'])
        );
        $this->assertSame(
            $this->cents($dayOne['daily']['net_inc_vat'] + $dayTwo['daily']['net_inc_vat']),
            $this->cents($dayTwo['campaign']['net_inc_vat'])
        );
        $this->assertProductLinesMatchTypes($dayTwo['campaign']);

        $report = $this->reports->getFinancialBookingReport(
            '2026-11-28',
            '2026-11-29',
            '',
            '',
            DailyBfSalesEmail::paidWindowOptions('2026-11-28', '2026-11-29', new \DateTimeZone('Europe/Zurich'))
        );
        $reported = 0.0;
        foreach ($report['revenue_by_type'] as $bucket) {
            $reported += (float) $bucket['net'];
        }
        $this->assertSame($this->cents($reported), $this->cents($dayTwo['campaign']['net_ex_vat']));

        $html = $service->renderHtml($dayTwo);
        $this->assertStringContainsString('Running total since campaign start', $html);
        $this->assertStringContainsString('2026-11-28 through 2026-11-29', $html);
        $this->assertStringContainsString(
            'Campaign total: ' . $this->cents($dayTwo['campaign']['net_inc_vat']) . ' CHF incl. VAT.',
            $html
        );
        $this->assertStringContainsString('<th>Daily qty</th><th>Daily incl. VAT</th><th>Campaign qty</th><th>Campaign incl. VAT</th>', $html);
        $this->assertStringContainsString('43.08', $html);
        $this->assertStringContainsString('323.10', $html);
        $this->assertSame('366.18', $this->cents((float) $this->seasonTypeByLabel($dayTwo['campaign'], 'Camps')['net_inc_vat']));
        $season = $this->htmlSection($html, '<h3>Season and type</h3>', '<h3>Products</h3>');
        $this->assertStringContainsString('>Other</td><td>1</td><td>43.08</td><td>7</td><td>458.03</td>', $season);
        $this->assertStringNotContainsString(DailyBfSalesEmail::FINAL_CAMPAIGN_LINE, $html);
    }

    public function test_final_morning_reports_the_expiry_day_and_whole_campaign_total(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $this->seedCatalogue();
        $this->seedExpiryDayOrder();

        $dayOne = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        $dayTwo = $service->buildDigest($this->zurich('2026-11-30 08:00:00'));
        $final = $service->buildDigest($this->zurich('2026-12-01 08:00:00'));

        $this->assertSame('2026-11-28', $dayOne['report_date']);
        $this->assertSame('2026-11-29', $dayTwo['report_date']);
        $this->assertSame('2026-11-30', $final['report_date']);
        $this->assertFalse($dayOne['final_campaign']);
        $this->assertFalse($dayTwo['final_campaign']);
        $this->assertTrue($final['final_campaign']);
        $this->assertSame('2026-11-28', $final['campaign_start']);
        $this->assertSame('55.00', $this->cents($final['daily']['net_ex_vat']));
        $this->assertSame(1, $final['daily']['order_count']);

        $dailyEx = $dayOne['daily']['net_ex_vat'] + $dayTwo['daily']['net_ex_vat'] + $final['daily']['net_ex_vat'];
        $dailyInc = $dayOne['daily']['net_inc_vat'] + $dayTwo['daily']['net_inc_vat'] + $final['daily']['net_inc_vat'];
        $dailyOrders = $dayOne['daily']['order_count'] + $dayTwo['daily']['order_count'] + $final['daily']['order_count'];
        $this->assertSame($this->cents($dailyEx), $this->cents($final['campaign']['net_ex_vat']));
        $this->assertSame($this->cents($dailyInc), $this->cents($final['campaign']['net_inc_vat']));
        $this->assertSame($dailyOrders, $final['campaign']['order_count']);
        $this->assertGreaterThan($dayTwo['campaign']['net_ex_vat'], $final['campaign']['net_ex_vat']);

        $html = $service->renderHtml($final);
        $this->assertStringContainsString('2026-11-28 through 2026-11-30', $html);
        $this->assertStringContainsString(DailyBfSalesEmail::FINAL_CAMPAIGN_LINE, $html);
        $this->assertStringContainsString(
            'Campaign total: ' . $this->cents($final['campaign']['net_inc_vat']) . ' CHF incl. VAT.',
            $html
        );
        $this->assertStringContainsString('<th>Daily qty</th><th>Daily incl. VAT</th><th>Campaign qty</th><th>Campaign incl. VAT</th>', $html);
        $this->assertStringContainsString('Closing Camp', $html);

        $GLOBALS['intersoccer_rr_bf_wp_mail_log'] = [];
        $this->assertSame('sent', $service->runScheduled($this->zurich('2026-12-01 08:00:00')));
        $this->assertCount(1, $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $mail = $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0];
        $this->assertSame('Final Daily sales report 2026-11-30', $mail['subject']);
        $this->assertStringNotContainsString('[TEST]', $mail['subject']);
        $this->assertStringContainsString(DailyBfSalesEmail::FINAL_CAMPAIGN_LINE, $mail['message']);
        $this->assertSame(['ops@example.com'], (array) $mail['to']);
        $this->assertArrayHasKey('2026-11-30', $service->state()['sent_dates']);
    }

    public function test_morning_before_the_final_morning_is_not_marked_final(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'list@example.test');
        $this->seedCatalogue();
        $now = $this->zurich('2026-11-30 08:00:00');
        $digest = $service->buildDigest($now);

        $this->assertSame('2026-11-29', $digest['report_date']);
        $this->assertFalse($digest['final_campaign']);
        $html = $service->renderHtml($digest);
        $this->assertStringNotContainsString(DailyBfSalesEmail::FINAL_CAMPAIGN_LINE, $html);

        $GLOBALS['intersoccer_rr_bf_wp_mail_log'] = [];
        $before = $service->state();
        $test = $service->sendTest('ops@example.com', $now);
        $this->assertTrue($test['ok']);
        $this->assertSame('[TEST] Daily sales report 2026-11-29', $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['subject']);
        $this->assertStringNotContainsString('Final', $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['subject']);
        $this->assertStringNotContainsString(DailyBfSalesEmail::FINAL_CAMPAIGN_LINE, $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['message']);
        $this->assertSame('ops@example.com', $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['to']);
        $this->assertSame($before, $service->state());

        $GLOBALS['intersoccer_rr_bf_wp_mail_log'] = [];
        $this->assertSame('sent', $service->runScheduled($now));
        $mail = $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0];
        $this->assertSame('Daily sales report 2026-11-29', $mail['subject']);
        $this->assertStringNotContainsString('Final', $mail['subject']);
        $this->assertStringNotContainsString('[TEST]', $mail['subject']);
        $this->assertStringNotContainsString(DailyBfSalesEmail::FINAL_CAMPAIGN_LINE, $mail['message']);
    }

    public function test_morning_after_the_final_morning_sends_nothing(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $this->seedCatalogue();
        $this->seedExpiryDayOrder();

        $this->assertSame('sent', $service->runScheduled($this->zurich('2026-12-01 08:00:00')));
        $this->assertArrayHasKey('2026-11-30', $service->state()['sent_dates']);
        $GLOBALS['intersoccer_rr_bf_wp_mail_log'] = [];

        $this->assertSame('outside_window', $service->runScheduled($this->zurich('2026-12-02 08:00:00')));
        $this->assertSame([], $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $this->assertArrayNotHasKey('2026-12-01', $service->state()['sent_dates']);
    }

    public function test_private_coupon_still_filters_and_fills_the_campaign_report(): void {
        $this->installCouponPost('bftest', 6101, 'private', '2026-11-30 23:59:59', [
            'product_ids' => [8101],
            'excluded_product_ids' => [],
            'product_categories' => [],
            'excluded_product_categories' => [],
        ]);
        $this->installWooWindowSettings('BFTEST', '2026-11-28');
        $service = $this->wooService();
        $this->stubCouponProducts([
            8101 => new DailyBfCouponProductStub(8101, 0),
            8109 => new DailyBfCouponProductStub(8109, 0),
        ]);
        $paid = (string) $this->unix('2026-11-28 10:00:00');
        $this->wpdb->orders = [[
            'id' => 77101,
            'post_date' => '2026-11-28 10:00:00',
            'date_paid' => $paid,
            'coupons' => ['bftest'],
            'items' => [
                $this->item(771011, 'Eligible Course', 8101, 0, 2, '20.00', '20.00', '0.00'),
                $this->item(771012, 'Ineligible Camp', 8109, 0, 5, '50.00', '50.00', '0.00'),
            ],
        ]];
        $this->wpdb->itemMeta = [
            771011 => ['_intersoccer_canonical_activity_type' => 'course'],
            771012 => ['_intersoccer_canonical_activity_type' => 'camp'],
        ];

        $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        $this->assertGreaterThan(0, (int) $GLOBALS['intersoccer_rr_bf_coupon_lookup_calls']);
        $this->assertGreaterThan(0, (int) $GLOBALS['intersoccer_rr_bf_wc_coupon_calls']);
        $this->assertTrue($digest['campaign_available']);
        $this->assertTrue($digest['campaign_started']);
        $this->assertSame(2, $this->summaryQuantity($digest['daily']));
        $this->assertSame(2, $this->summaryQuantity($digest['campaign']));
        $this->assertGreaterThan(0, (int) $GLOBALS['intersoccer_rr_bf_coupon_product_checks']);
        $this->assertNotEmpty($digest['workbook']['lines']);
        $this->assertNotEmpty($digest['workbook']['orders']);
        $products = (string) $digest['workbook']['orders'][0]['products'];
        $this->assertStringContainsString('Eligible Course', $products);
        $this->assertStringNotContainsString('Ineligible Camp', $products);

        $html = $service->renderHtml($digest);
        $this->assertStringNotContainsString('The coupon window is not available', $html);
        $this->assertStringContainsString('Campaign total: 20.00 CHF incl. VAT.', $html);

        $before = $service->state();
        $GLOBALS['intersoccer_rr_bf_wp_mail_log'] = [];
        $test = $service->sendTest('desk@example.test', $this->zurich('2026-11-29 08:00:00'));
        $this->assertTrue($test['ok']);
        $mail = $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0];
        $this->assertSame('desk@example.test', $mail['to']);
        $this->assertStringContainsString('Campaign total: 20.00 CHF incl. VAT.', $mail['message']);
        $this->assertStringNotContainsString('The coupon window is not available', $mail['message']);
        $this->assertNotEmpty($mail['attachment_copies']);
        $this->assertSame($before, $service->state());

        $GLOBALS['intersoccer_rr_bf_wp_mail_log'] = [];
        $this->assertSame('sent', $service->runScheduled($this->zurich('2026-11-29 08:00:00')));
        $scheduled = $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0];
        $this->assertSame(['ops@example.com'], (array) $scheduled['to']);
        $this->assertStringContainsString('Eligible Course', $scheduled['message']);
        $this->assertStringNotContainsString('Ineligible Camp', $scheduled['message']);
    }

    /**
     * @dataProvider nonPublishLiveCouponStatuses
     */
    public function test_draft_pending_and_future_coupons_can_send(string $status): void {
        $this->installCouponPost('BFTEST', 6201, $status, '2026-11-30 23:59:59');
        $this->installWooWindowSettings('BFTEST', '2026-11-28');
        $service = $this->wooService();
        $this->seedSimplePaidOrder();

        $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        $this->assertTrue($digest['campaign_available']);
        $this->assertGreaterThan(0.0, (float) $digest['campaign']['net_inc_vat']);
        $this->assertNotEmpty($digest['workbook']['lines']);
        $this->assertSame('sent', $service->runScheduled($this->zurich('2026-11-29 08:00:00')));
        $this->assertSame(['ops@example.com'], (array) $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['to']);
    }

    /**
     * @return array<string,array{0:string}>
     */
    public function nonPublishLiveCouponStatuses(): array {
        return [
            'draft' => ['draft'],
            'pending' => ['pending'],
            'future' => ['future'],
        ];
    }

    public function test_trashed_coupon_is_not_found_and_does_not_send(): void {
        $this->installCouponPost('BFTEST', 6401, 'trash', '2026-11-30 23:59:59');
        $this->installWooWindowSettings('BFTEST', '2026-11-28');
        $service = $this->wooService();
        $this->seedSimplePaidOrder();

        $this->assertSame('coupon_not_found', $service->runScheduled($this->zurich('2026-11-29 08:00:00')));
        $this->assertSame([], $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $this->assertSame([], $service->state()['sent_dates']);
        $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        $this->assertFalse($digest['campaign_available']);
        $this->assertSame([], $digest['workbook']['lines']);
        $html = $service->renderHtml($digest);
        $this->assertStringContainsString('The coupon window is not available', $html);
    }

    public function test_expired_published_coupon_still_reports_on_the_final_morning(): void {
        $GLOBALS['intersoccer_rr_bf_coupon_ids'] = ['BFTEST' => 6301];
        $GLOBALS['intersoccer_rr_bf_coupon_expiries'] = [
            6301 => new \DateTimeImmutable('2026-11-30 23:59:59', new \DateTimeZone('Europe/Zurich')),
        ];
        $this->installWooWindowSettings('BFTEST', '2026-11-28');
        $service = $this->wooService();
        $this->seedCatalogue();
        $this->seedExpiryDayOrder();

        $digest = $service->buildDigest($this->zurich('2026-12-01 08:00:00'));
        $this->assertTrue($digest['final_campaign']);
        $this->assertSame('2026-11-30', $digest['report_date']);
        $this->assertGreaterThan(0, (int) $digest['daily']['order_count']);
        $this->assertGreaterThan(0, (int) $digest['campaign']['order_count']);
        $this->assertNotEmpty($digest['workbook']['lines']);

        $GLOBALS['intersoccer_rr_bf_wp_mail_log'] = [];
        $this->assertSame('sent', $service->runScheduled($this->zurich('2026-12-01 08:00:00')));
        $this->assertSame('Final Daily sales report 2026-11-30', $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['subject']);
        $this->assertSame(['ops@example.com'], (array) $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['to']);
    }

    public function test_private_expired_coupon_still_reports_and_sends_the_catch_up_final(): void {
        $this->installCouponPost('BFTEST', 6501, 'private', '2026-12-01 00:00:00');
        $this->installWooWindowSettings('BFTEST', '2026-11-28');
        $service = $this->wooService();
        $this->seedCatalogue();
        $this->seedExpiryDayOrder();

        $digest = $service->buildDigest($this->zurich('2026-12-01 08:00:00'));
        $this->assertTrue($digest['campaign_available']);
        $this->assertTrue($digest['final_campaign']);
        $this->assertSame('2026-11-30', $digest['report_date']);
        $this->assertGreaterThan(0, (int) $digest['campaign']['order_count']);
        $this->assertNotEmpty($digest['workbook']['lines']);
        $this->assertSame([], $service->state()['sent_dates']);

        $GLOBALS['intersoccer_rr_bf_wp_mail_log'] = [];
        $this->assertSame('sent', $service->runScheduled($this->zurich('2026-12-02 08:00:00')));
        $this->assertSame('Final Daily sales report 2026-11-30', $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['subject']);
        $this->assertSame(['ops@example.com'], (array) $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['to']);
        $this->assertArrayHasKey('2026-11-30', $service->state()['sent_dates']);

        $GLOBALS['intersoccer_rr_bf_wp_mail_log'] = [];
        $this->assertSame('outside_window', $service->runScheduled($this->zurich('2026-12-03 08:00:00')));
        $this->assertSame([], $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
    }

    public function test_later_day_sends_one_final_for_the_unsent_last_window_day(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com, desk@example.test');
        $this->seedCatalogue();
        $this->seedExpiryDayOrder();

        $GLOBALS['intersoccer_rr_bf_wp_mail_fail'] = true;
        $this->assertSame('mail_failed', $service->runScheduled($this->zurich('2026-12-02 08:00:00')));
        $this->assertSame([], $service->state()['sent_dates']);
        $GLOBALS['intersoccer_rr_bf_wp_mail_fail'] = false;
        $GLOBALS['intersoccer_rr_bf_wp_mail_log'] = [];

        $this->assertSame('sent', $service->runScheduled($this->zurich('2026-12-02 08:00:00')));
        $this->assertCount(1, $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $mail = $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0];
        $this->assertSame('Final Daily sales report 2026-11-30', $mail['subject']);
        $this->assertSame(['ops@example.com', 'desk@example.test'], array_values((array) $mail['to']));
        $this->assertStringContainsString('Closing Camp', $mail['message']);
        $this->assertArrayHasKey('2026-11-30', $service->state()['sent_dates']);
        $this->assertArrayNotHasKey('2026-12-01', $service->state()['sent_dates']);

        $GLOBALS['intersoccer_rr_bf_wp_mail_log'] = [];
        $this->assertSame('outside_window', $service->runScheduled($this->zurich('2026-12-03 08:00:00')));
        $this->assertSame([], $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $this->assertArrayNotHasKey('2026-12-02', $service->state()['sent_dates']);
    }

    public function test_catch_up_final_waits_until_send_time(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $this->assertSame('before_send_time', $service->runScheduled($this->zurich('2026-12-02 07:59:00')));
        $this->assertSame([], $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $this->assertSame([], $service->state()['sent_dates']);

        $this->assertSame('sent', $service->runScheduled($this->zurich('2026-12-02 08:00:00')));
        $this->assertSame('Final Daily sales report 2026-11-30', $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['subject']);
        $this->assertSame(['ops@example.com'], (array) $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['to']);
    }

    public function test_midnight_expiry_catch_up_sends_the_previous_day(): void {
        $service = $this->enabledService([
            'start' => $this->unix('2026-11-18 00:00:00'),
            'expires' => $this->unix('2026-12-01 00:00:00'),
        ], 'ops@example.com');
        $this->assertSame('sent', $service->runScheduled($this->zurich('2026-12-02 08:00:00')));
        $this->assertSame('Final Daily sales report 2026-11-30', $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['subject']);
        $this->assertStringNotContainsString('2026-12-01', $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['subject']);
        $this->assertArrayHasKey('2026-11-30', $service->state()['sent_dates']);
    }

    public function test_extending_expiry_does_not_resend_a_marked_final_day(): void {
        $coupon = [
            'start' => $this->unix('2026-11-18 00:00:00'),
            'expires' => $this->unix('2026-12-01 00:00:00'),
        ];
        $service = $this->enabledService($coupon, 'ops@example.com');
        $this->assertSame('sent', $service->runScheduled($this->zurich('2026-12-01 08:00:00')));
        $this->assertArrayHasKey('2026-11-30', $service->state()['sent_dates']);
        $GLOBALS['intersoccer_rr_bf_wp_mail_log'] = [];

        $extended = $coupon;
        $extended['expires'] = $this->unix('2026-12-15 23:59:59');
        $next = $this->enabledService($extended, 'ops@example.com');
        $this->assertSame('sent', $next->runScheduled($this->zurich('2026-12-02 08:00:00')));
        $this->assertCount(1, $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $this->assertSame('Daily sales report 2026-12-01', $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['subject']);
        $this->assertArrayHasKey('2026-11-30', $next->state()['sent_dates']);
        $this->assertArrayHasKey('2026-12-01', $next->state()['sent_dates']);
    }

    public function test_enable_off_blocks_the_catch_up_until_it_is_turned_on(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $settings = $service->settings();
        $settings['enabled'] = false;
        update_option(DailyBfSalesEmail::OPTION_SETTINGS, $settings, false);

        $this->assertSame('disabled', $service->runScheduled($this->zurich('2026-12-02 08:00:00')));
        $this->assertSame([], $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $this->assertSame([], $service->state()['sent_dates']);

        $settings['enabled'] = true;
        update_option(DailyBfSalesEmail::OPTION_SETTINGS, $settings, false);
        $this->assertSame('sent', $service->runScheduled($this->zurich('2026-12-02 08:00:00')));
        $this->assertSame('Final Daily sales report 2026-11-30', $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['subject']);
        $this->assertSame(['ops@example.com'], (array) $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['to']);
    }

    public function test_test_send_on_the_final_morning_includes_final_after_the_test_prefix(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'list@example.test');
        $this->seedCatalogue();
        $this->seedExpiryDayOrder();
        $before = $service->state();

        $result = $service->sendTest('ops@example.com', $this->zurich('2026-12-01 08:00:00'));
        $this->assertTrue($result['ok']);
        $this->assertCount(1, $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $mail = $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0];
        $this->assertSame('[TEST] Final Daily sales report 2026-11-30', $mail['subject']);
        $this->assertStringStartsWith('[TEST] Final ', $mail['subject']);
        $this->assertStringContainsString(DailyBfSalesEmail::FINAL_CAMPAIGN_LINE, $mail['message']);
        $this->assertStringContainsString('2026-11-28 through 2026-11-30', $mail['message']);
        $this->assertSame('ops@example.com', $mail['to']);
        $this->assertStringNotContainsString('list@example.test', $mail['message']);
        $this->assertSame($before, $service->state());
    }

    public function test_schedule_uses_hourly_wp_cron(): void {
        $GLOBALS['intersoccer_test_wp_schedule_event_log'] = [];
        $GLOBALS['intersoccer_test_wp_next_scheduled'] = [];
        $GLOBALS['intersoccer_test_option_store'][DailyBfSalesEmail::OPTION_SETTINGS] = $this->settingsOption(true);
        DailyBfSalesEmail::ensureScheduled();
        $log = $this->salesCronEvents();
        $this->assertCount(1, $log);
        $last = $log[count($log) - 1];
        $this->assertSame(DailyBfSalesEmail::CRON_HOOK, $last['hook']);
        $this->assertSame('hourly', $last['recurrence']);
    }

    public function test_register_and_ensure_scheduled_schedule_nothing_when_enable_is_off(): void {
        $GLOBALS['intersoccer_test_option_store'] = [];
        DailyBfSalesEmail::register();
        DailyBfSalesEmail::ensureScheduled();

        $this->assertSame([], $this->salesCronEvents());
        $this->assertSame([], $this->salesCronClears());
        $this->assertFalse(wp_next_scheduled(DailyBfSalesEmail::CRON_HOOK));
        $this->assertActionRegistered('update_option', 'onOptionUpdated', 3);
        $this->assertActionRegistered('update_option_' . DailyBfSalesEmail::OPTION_SETTINGS, 'onSettingsUpdated', 3);
        $this->assertActionRegistered(DailyBfSalesEmail::CRON_HOOK, 'runScheduledFromCron', 1);
        $this->assertActionRegistered('admin_menu', 'registerMenu', 1);
        $this->assertActionRegistered('admin_init', 'maybeHandlePost', 1);
    }

    public function test_turning_enable_on_schedules_the_hourly_event_once(): void {
        $GLOBALS['intersoccer_test_emit_wp_hooks'] = true;
        $GLOBALS['intersoccer_test_option_store'][DailyBfSalesEmail::OPTION_SETTINGS] = $this->settingsOption(false);
        DailyBfSalesEmail::register();
        $this->assertSame([], $this->salesCronEvents());

        $enabled = $this->settingsOption(true);
        update_option(DailyBfSalesEmail::OPTION_SETTINGS, $enabled, false);
        $events = $this->salesCronEvents();
        $this->assertCount(1, $events);
        $this->assertSame(DailyBfSalesEmail::CRON_HOOK, $events[0]['hook']);
        $this->assertSame('hourly', $events[0]['recurrence']);

        update_option(DailyBfSalesEmail::OPTION_SETTINGS, $enabled, false);
        DailyBfSalesEmail::ensureScheduled();
        DailyBfSalesEmail::onSettingsUpdated(null, $enabled, DailyBfSalesEmail::OPTION_SETTINGS);
        $this->assertCount(1, $this->salesCronEvents());
        $this->assertNotFalse(wp_next_scheduled(DailyBfSalesEmail::CRON_HOOK));
    }

    public function test_turning_enable_off_unschedules_the_event(): void {
        $GLOBALS['intersoccer_test_emit_wp_hooks'] = false;
        $GLOBALS['intersoccer_test_option_store'][DailyBfSalesEmail::OPTION_SETTINGS] = $this->settingsOption(true);
        DailyBfSalesEmail::ensureScheduled();
        $this->assertCount(1, $this->salesCronEvents());

        $service = $this->makeService($this->novemberCoupon());
        $result = $service->handleAdminPost([
            'bf_save' => '1',
            '_wpnonce' => 'test',
            'bf_recipients' => 'ops@example.com',
            'bf_send_time' => '08:00',
            'bf_coupon_code' => 'BF',
        ]);

        $this->assertTrue($result['ok']);
        $this->assertSame('saved', $result['code']);
        $this->assertFalse($service->settings()['enabled']);
        $clears = $this->salesCronClears();
        $this->assertNotEmpty($clears);
        $this->assertSame(DailyBfSalesEmail::CRON_HOOK, $clears[0]['hook']);
        $this->assertFalse(wp_next_scheduled(DailyBfSalesEmail::CRON_HOOK));
        $this->assertCount(1, $this->salesCronEvents());
    }

    public function test_plugin_deactivation_unschedules_the_event(): void {
        $GLOBALS['intersoccer_test_option_store'][DailyBfSalesEmail::OPTION_SETTINGS] = $this->settingsOption(true);
        DailyBfSalesEmail::ensureScheduled();
        $this->assertNotFalse(wp_next_scheduled(DailyBfSalesEmail::CRON_HOOK));

        $this->pluginForDeactivation()->deactivate();

        $clears = $this->salesCronClears();
        $this->assertNotEmpty($clears);
        $this->assertSame(DailyBfSalesEmail::CRON_HOOK, $clears[count($clears) - 1]['hook']);
        $this->assertFalse(wp_next_scheduled(DailyBfSalesEmail::CRON_HOOK));
    }

    public function test_test_send_works_with_enable_off_without_scheduling_the_event(): void {
        $GLOBALS['intersoccer_test_option_store'] = [
            DailyBfSalesEmail::OPTION_SETTINGS => [
                'enabled' => false,
                'recipients' => 'list@example.test',
                'send_time' => '08:00',
                'coupon_code' => 'BF',
            ],
            DailyBfSalesEmail::OPTION_STATE => [
                'sent_dates' => ['2026-10-01' => 1],
                'last_sent_at' => '2026-10-02 08:00',
                'last_result' => 'sent',
            ],
        ];
        DailyBfSalesEmail::register();
        DailyBfSalesEmail::ensureScheduled();
        $this->assertSame([], $this->salesCronEvents());

        $service = $this->makeService([
            'start' => $this->unix('2026-12-01 00:00:00'),
            'expires' => $this->unix('2026-12-31 23:59:59'),
        ]);
        $now = $this->zurich('2026-11-01 09:00:00');
        $before = $service->state();

        $this->assertSame('disabled', $service->runScheduled($now));
        $this->assertSame([], $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $result = $service->sendTest('ops@example.com', $now);

        $this->assertTrue($result['ok']);
        $this->assertSame('test_sent', $result['code']);
        $this->assertCount(1, $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $mail = $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0];
        $this->assertSame('ops@example.com', $mail['to']);
        $this->assertStringStartsWith('[TEST] ', $mail['subject']);
        $this->assertSame($before, $service->state());
        $this->assertSame([], $this->salesCronEvents());
        $this->assertFalse(wp_next_scheduled(DailyBfSalesEmail::CRON_HOOK));
    }

    public function test_test_send_goes_only_to_the_typed_address_with_test_subject(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'list@example.test');
        $this->seedCatalogue();
        $before = $service->state();
        $result = $service->sendTest('  ops@example.com  ', $this->zurich('2026-11-29 08:00:00'));

        $this->assertTrue($result['ok']);
        $this->assertSame('Test email sent.', $result['message']);
        $this->assertCount(1, $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $mail = $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0];
        $this->assertSame('ops@example.com', $mail['to']);
        $this->assertStringStartsWith('[TEST] ', $mail['subject']);
        $this->assertStringContainsString('Daily sales report 2026-11-28', $mail['subject']);
        $this->assertStringNotContainsString('list@example.test', $mail['message']);
        $this->assertStringNotContainsString('list@example.test', (string) json_encode($mail['to']));
        $this->assertSame($before, $service->state());
    }

    public function test_test_send_works_when_disabled_and_before_the_campaign_starts(): void {
        $GLOBALS['intersoccer_test_option_store'] = [
            DailyBfSalesEmail::OPTION_SETTINGS => [
                'enabled' => false,
                'recipients' => 'list@example.test',
                'send_time' => '08:00',
                'coupon_code' => 'BF',
            ],
            DailyBfSalesEmail::OPTION_STATE => [
                'sent_dates' => ['2026-10-01' => 1],
                'last_sent_at' => '2026-10-02 08:00',
                'last_result' => 'sent',
            ],
        ];
        $service = $this->makeService([
            'start' => $this->unix('2026-12-01 00:00:00'),
            'expires' => $this->unix('2026-12-31 23:59:59'),
        ]);
        $now = $this->zurich('2026-11-01 09:00:00');
        $before = $service->state();

        $this->assertSame('disabled', $service->runScheduled($now));
        $this->assertSame([], $GLOBALS['intersoccer_rr_bf_wp_mail_log']);

        $result = $service->sendTest('ops@example.com', $now);
        $this->assertTrue($result['ok']);
        $this->assertCount(1, $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $mail = $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0];
        $this->assertSame('ops@example.com', $mail['to']);
        $this->assertStringStartsWith('[TEST] ', $mail['subject']);
        $this->assertStringContainsString('The campaign has not started', $mail['message']);
        $this->assertStringNotContainsString('list@example.test', $mail['message']);
        $this->assertSame($before, $service->state());
    }

    public function test_test_send_does_not_change_the_sent_marker(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'list@example.test');
        $service->runScheduled($this->zurich('2026-11-29 08:00:00'));
        $before = $service->state();
        $GLOBALS['intersoccer_rr_bf_wp_mail_log'] = [];

        $result = $service->sendTest('ops@example.com', $this->zurich('2026-11-29 08:00:00'));
        $this->assertTrue($result['ok']);
        $this->assertSame($before['sent_dates'], $service->state()['sent_dates']);
        $this->assertSame($before['last_sent_at'], $service->state()['last_sent_at']);
        $this->assertSame($before['last_result'], $service->state()['last_result']);
        $this->assertSame('ops@example.com', $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['to']);
    }

    /**
     * @dataProvider invalidTestAddressProvider
     */
    public function test_test_send_rejects_invalid_and_multiple_addresses(string $address): void {
        $service = $this->enabledService($this->novemberCoupon(), 'list@example.test');
        $before = $service->state();
        $result = $service->handleAdminPost([
            'bf_test_send' => '1',
            '_wpnonce' => 'test',
            'bf_test_address' => $address,
        ]);
        $this->assertFalse($result['ok']);
        $this->assertSame('test_invalid', $result['code']);
        $this->assertNotSame('', $result['message']);
        $this->assertSame([], $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $this->assertSame($before, $service->state());
    }

    public function invalidTestAddressProvider(): array {
        return [
            'empty' => [''],
            'blank' => ['   '],
            'bad format' => ['not-an-email'],
            'comma' => ['ops@example.com,other@example.com'],
            'semicolon' => ['ops@example.com;other@example.com'],
            'spaces' => ['ops@example.com other@example.com'],
        ];
    }

    public function test_test_send_mailer_failure_surfaces_the_error(): void {
        $GLOBALS['intersoccer_test_emit_wp_hooks'] = true;
        $GLOBALS['intersoccer_rr_bf_wp_mail_fail'] = true;
        $GLOBALS['intersoccer_rr_bf_wp_mail_error'] = 'SMTP rejected the message for ops@example.com';
        $service = $this->enabledService($this->novemberCoupon(), 'list@example.test');
        $before = $service->state();
        $result = $service->handleAdminPost([
            'bf_test_send' => '1',
            '_wpnonce' => 'test',
            'bf_test_address' => 'ops@example.com',
        ]);

        $this->assertFalse($result['ok']);
        $this->assertSame('test_failed', $result['code']);
        $this->assertStringContainsString('SMTP rejected the message for ops@example.com', $result['message']);
        $this->assertSame($before, $service->state());
        $this->assertNoAddressesLogged();
    }

    public function test_admin_page_prefills_the_test_address(): void {
        $user = new \stdClass();
        $user->ID = 5;
        $user->user_email = 'admin@example.com';
        $GLOBALS['intersoccer_test_current_user'] = $user;
        $service = $this->makeService($this->novemberCoupon());
        ob_start();
        $service->renderPage();
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('Test address', $html);
        $this->assertStringContainsString('Send test email', $html);
        $this->assertStringContainsString('value="admin@example.com"', $html);
        $this->assertStringContainsString('name="bf_enabled" value="1" />', $html);
        $this->assertStringContainsString('final campaign email', $html);
        $this->assertStringContainsString('with Final in the subject', $html);
        $this->assertStringContainsString('Last sent', $html);
        $this->assertStringContainsString('Never', $html);
        $this->assertStringContainsString('Last result', $html);
        $this->assertStringContainsString('None', $html);
        $this->assertStringContainsString('value="08:00"', $html);
    }

    public function test_test_send_requires_manage_options(): void {
        $GLOBALS['intersoccer_test_current_user_caps'] = ['manage_options' => false];
        $service = $this->enabledService($this->novemberCoupon(), 'list@example.test');
        $result = $service->handleAdminPost([
            'bf_test_send' => '1',
            '_wpnonce' => 'test',
            'bf_test_address' => 'ops@example.com',
        ]);
        $this->assertSame('forbidden', $result['code']);
        $this->assertSame([], $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
    }

    public function test_sample_send_does_not_read_shop_data(): void {
        $this->installDisabledSampleSettings();
        DailyBfSalesEmail::register();
        DailyBfSalesEmail::ensureScheduled();
        $this->assertSame([], $this->salesCronEvents());

        $service = $this->wooService();
        $this->wpdb->orders[] = [
            'id' => 900,
            'status' => 'wc-completed',
            'post_date' => '2026-11-10 10:00:00',
            'date_paid' => '1',
            'items' => [
                $this->item(9001, 'Should Not Load', 1, 1, 1, '1.00', '1.00', '0.00'),
            ],
        ];
        $beforeState = $service->state();
        $beforeOptions = $GLOBALS['intersoccer_test_option_store'];
        $beforeQueries = $this->wpdb->queries;

        $this->beginShopReadCounting();
        $result = $service->handleAdminPost([
            'bf_sample_send' => '1',
            '_wpnonce' => 'test',
            'bf_test_address' => 'ops@example.com',
        ]);
        $api = (isset($GLOBALS['intersoccer_rr_test_api_call_counts']) && is_array($GLOBALS['intersoccer_rr_test_api_call_counts']))
            ? $GLOBALS['intersoccer_rr_test_api_call_counts']
            : [];
        $shop = (isset($GLOBALS['intersoccer_rr_bf_shop_calls']) && is_array($GLOBALS['intersoccer_rr_bf_shop_calls']))
            ? $GLOBALS['intersoccer_rr_bf_shop_calls']
            : [];
        $dbCalls = (int) ($GLOBALS['intersoccer_rr_bf_db_calls'] ?? 0);
        $couponCalls = (int) ($GLOBALS['intersoccer_rr_bf_wc_coupon_calls'] ?? 0);
        $couponLookups = (int) ($GLOBALS['intersoccer_rr_bf_coupon_lookup_calls'] ?? 0);
        $this->endShopReadCounting();

        $this->assertTrue($result['ok']);
        $this->assertSame('sample_sent', $result['code']);
        $this->assertSame(0, (int) ($api['wc_get_orders'] ?? 0));
        $this->assertSame(0, (int) ($api['wc_get_order'] ?? 0));
        $this->assertSame(0, (int) ($api['wc_get_product'] ?? 0));
        $this->assertSame(0, (int) ($api['get_post_meta'] ?? 0));
        $this->assertSame(0, (int) ($shop['get_posts'] ?? 0));
        $this->assertSame(1, (int) ($shop['get_option'] ?? 0));
        $this->assertSame(0, $couponCalls);
        $this->assertSame(0, $couponLookups);
        $this->assertSame(0, $dbCalls);
        $this->assertSame($beforeQueries, $this->wpdb->queries);
        $this->assertSame($beforeOptions, $GLOBALS['intersoccer_test_option_store']);
        $this->assertSame($beforeState, $service->state());
        $this->assertSame([], $this->salesCronEvents());
        $this->assertFalse(wp_next_scheduled(DailyBfSalesEmail::CRON_HOOK));

        $this->assertCount(1, $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $mail = $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0];
        $this->assertSame('ops@example.com', $mail['to']);
        $this->assertStringNotContainsString('list@example.test', (string) json_encode($mail['to']));
        $this->assertStringNotContainsString('Should Not Load', $mail['message']);
        $this->assertStringNotContainsString('page=intersoccer-reports', $mail['message']);
        $this->assertStringStartsWith('[SAMPLE] ', $mail['subject']);
        $this->assertSame(['Content-Type: text/html; charset=UTF-8'], $mail['headers']);
    }

    public function test_sample_body_is_the_shared_renderer_plus_banner(): void {
        $service = $this->wooService();
        $result = $service->sendSample('ops@example.com');
        $this->assertTrue($result['ok']);
        $this->assertCount(1, $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $mail = $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0];
        $digest = $this->invokeSampleDigest($service);
        $rendered = $service->renderHtml($digest);

        $this->assertStringNotContainsString(DailyBfSalesEmail::SAMPLE_BANNER, $rendered);
        $this->assertSame('<p>' . DailyBfSalesEmail::SAMPLE_BANNER . '</p>' . $rendered, $mail['message']);
        $this->assertStringContainsString('Sample data, not real sales.', $mail['message']);
        $this->assertSame('[SAMPLE] Final Daily sales report 2026-11-10', $mail['subject']);
        $this->assertStringStartsWith('[SAMPLE] ', $mail['subject']);
        $this->assertStringContainsString('Yesterday (2026-11-10, Europe/Zurich)', $mail['message']);
        $this->assertStringContainsString('<h3>Season and type</h3>', $mail['message']);
        $this->assertStringContainsString('Easter Camps', $mail['message']);
        $this->assertStringContainsString('Autumn Courses', $mail['message']);
        $this->assertStringContainsString('Winter Courses', $mail['message']);
        $this->assertStringContainsString('Spring Courses', $mail['message']);
        $this->assertStringContainsString('Summer Camps', $mail['message']);
        $this->assertSame(2, $this->seasonTypeByLabel($digest['daily'], 'Winter Camps')['quantity']);
        $this->assertSame(1, $this->seasonTypeByLabel($digest['daily'], 'Summer Tournaments')['quantity']);
        foreach ([
            'Sample Camp A',
            'Sample Camp B',
            'Sample Camp C',
            'Sample Camp D',
            'Sample Course A',
            'Sample Course B',
            'Sample Course C',
            'Sample Venue B',
            'Sample Birthday A',
            'Sample Tournament A',
        ] as $label) {
            $this->assertStringContainsString($label, $mail['message'], $label);
        }
        $this->assertCount(10, $digest['daily']['products']);
        foreach (['Geneva/Versoix', 'Vaud', 'Basel', 'Zug/Cham', 'Zurich', 'Unknown'] as $region) {
            $this->assertStringContainsString($region, $mail['message'], $region);
        }
        $this->assertStringNotContainsString('Sample Region', $mail['message']);
        $this->assertStringContainsString('<h3>Paid orders</h3>', $mail['message']);
        $this->assertStringContainsString('>900201<', $mail['message']);
        $this->assertStringContainsString('Organic: Google', $mail['message']);
        $this->assertStringContainsString('Source: Fb', $mail['message']);
        $this->assertStringContainsString('Hall North; Hall West', $mail['message']);
        $this->assertStringContainsString('Daily % bookings', $mail['message']);
        $this->assertStringContainsString('>900101<', $mail['message']);
        $this->assertStringContainsString('>900102<', $mail['message']);
        $this->assertStringContainsString('>900103<', $mail['message']);
        $this->assertStringContainsString('https://example.com/sample-order/900101', $mail['message']);
        $this->assertStringContainsString('https://example.com/sample-order/900102', $mail['message']);
        $this->assertStringContainsString('https://example.test/sample-order/900103', $mail['message']);
        $this->assertStringContainsString('https://example.com/sample-booking-report/900001', $mail['message']);
        $this->assertStringContainsString('Sample Camp E', $mail['message']);
        $this->assertStringContainsString('Sample Course D', $mail['message']);
        $this->assertStringContainsString('Sample Tournament B', $mail['message']);
        $this->assertStringContainsString('>Sample Camp F<', $mail['message']);
        $scopedSeasons = ['Winter', 'Spring', 'Easter'];
        foreach (['low_bookings', 'zero_bookings'] as $list) {
            $this->assertNotEmpty($digest[$list], $list);
            foreach ($digest[$list] as $row) {
                $this->assertTrue(
                    in_array((string) ($row['season'] ?? ''), $scopedSeasons, true),
                    (string) ($row['label'] ?? $list)
                );
            }
        }
        $sampleTournament = null;
        foreach ($digest['low_bookings'] as $row) {
            if (($row['label'] ?? '') === 'Sample Tournament B') {
                $sampleTournament = $row;
            }
        }
        $this->assertIsArray($sampleTournament);
        $this->assertSame('Easter', $sampleTournament['season']);
        $this->assertSame('Tournament', $sampleTournament['type']);
        $lowHtml = $this->htmlSection($mail['message'], '<h3>Low bookings</h3>', '<h3>Zero bookings</h3>');
        $zeroHtml = $this->htmlSection($mail['message'], '<h3>Zero bookings</h3>', '<h2>Running total since campaign start</h2>');
        $this->assertStringContainsString('>Sample Tournament B</td><td>Easter</td>', $lowHtml);
        $this->assertStringNotContainsString('Summer', $lowHtml);
        $this->assertStringNotContainsString('Autumn', $lowHtml);
        $this->assertStringNotContainsString('Summer', $zeroHtml);
        $this->assertStringNotContainsString('Autumn', $zeroHtml);
        $this->assertStringContainsString('>0<', $mail['message']);
        $this->assertStringContainsString('On hold yesterday: 2 orders, 45.00 CHF incl. VAT.', $mail['message']);
        $this->assertStringContainsString('On hold in the campaign: 3 orders, 90.50 CHF incl. VAT.', $mail['message']);
        $this->assertStringContainsString('Orders: 4', $mail['message']);
        $this->assertStringContainsString('Orders: 9', $mail['message']);
        $this->assertStringContainsString('<h2>Running total since campaign start</h2>', $mail['message']);
        $this->assertStringContainsString('2026-11-01 through 2026-11-10', $mail['message']);
        $this->assertStringContainsString(DailyBfSalesEmail::FINAL_CAMPAIGN_LINE, $mail['message']);
        $this->assertStringContainsString('<h3>Failed and pending orders</h3>', $mail['message']);
        $this->assertStringContainsString('<h3>Low bookings</h3>', $mail['message']);
        $this->assertStringContainsString('<h3>Zero bookings</h3>', $mail['message']);
        $this->assertStringContainsString('<h3>Products</h3>', $mail['message']);
        $this->assertStringContainsString('<h3>Regions</h3>', $mail['message']);
        $this->assertTrue($digest['campaign_available']);
        $this->assertTrue($digest['campaign_started']);
        $this->assertTrue($digest['final_campaign']);
    }

    public function test_test_send_keeps_the_test_prefix_and_omits_the_sample_banner(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'list@example.test');
        $this->seedCatalogue();
        $result = $service->sendTest('ops@example.com', $this->zurich('2026-11-29 08:00:00'));
        $this->assertTrue($result['ok']);
        $this->assertSame('test_sent', $result['code']);
        $mail = $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0];
        $this->assertStringStartsWith('[TEST] ', $mail['subject']);
        $this->assertStringContainsString('Daily sales report 2026-11-28', $mail['subject']);
        $this->assertStringNotContainsString('[SAMPLE]', $mail['subject']);
        $this->assertStringNotContainsString(DailyBfSalesEmail::SAMPLE_BANNER, $mail['message']);
        $this->assertSame('ops@example.com', $mail['to']);
    }

    /**
     * @dataProvider invalidTestAddressProvider
     */
    public function test_sample_send_rejects_empty_invalid_and_multiple_addresses(string $address): void {
        $service = $this->wooService();
        $before = $service->state();
        $result = $service->handleAdminPost([
            'bf_sample_send' => '1',
            '_wpnonce' => 'test',
            'bf_test_address' => $address,
        ]);
        $this->assertFalse($result['ok']);
        $this->assertSame('test_invalid', $result['code']);
        $this->assertNotSame('', $result['message']);
        $this->assertSame([], $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $this->assertSame($before, $service->state());
    }

    public function test_sample_send_goes_only_to_the_typed_address_when_enable_is_off(): void {
        $this->installDisabledSampleSettings();
        DailyBfSalesEmail::register();
        DailyBfSalesEmail::ensureScheduled();
        $service = $this->wooService();
        $before = $service->state();

        $result = $service->sendSample('  ops@example.com  ');

        $this->assertTrue($result['ok']);
        $this->assertSame('sample_sent', $result['code']);
        $this->assertSame('Sample email sent.', $result['message']);
        $this->assertCount(1, $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $mail = $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0];
        $this->assertSame('ops@example.com', $mail['to']);
        $this->assertStringNotContainsString('list@example.test', (string) json_encode($mail['to']));
        $this->assertStringNotContainsString('list@example.test', $mail['message']);
        $this->assertStringStartsWith('[SAMPLE] ', $mail['subject']);
        $this->assertSame($before, $service->state());
        $this->assertSame($before['sent_dates'], $service->state()['sent_dates']);
        $this->assertSame($before['last_sent_at'], $service->state()['last_sent_at']);
        $this->assertSame($before['last_result'], $service->state()['last_result']);
        $this->assertSame([], $this->salesCronEvents());
        $this->assertFalse(wp_next_scheduled(DailyBfSalesEmail::CRON_HOOK));
    }

    public function test_sample_send_mailer_failure_does_not_mark_the_day(): void {
        $GLOBALS['intersoccer_test_emit_wp_hooks'] = true;
        $GLOBALS['intersoccer_rr_bf_wp_mail_fail'] = true;
        $GLOBALS['intersoccer_rr_bf_wp_mail_error'] = 'SMTP rejected the message for ops@example.com';
        $this->installDisabledSampleSettings();
        $service = $this->wooService();
        $before = $service->state();

        $result = $service->sendSample('ops@example.com');

        $this->assertFalse($result['ok']);
        $this->assertSame('sample_failed', $result['code']);
        $this->assertStringContainsString('SMTP rejected the message for ops@example.com', $result['message']);
        $this->assertSame($before, $service->state());
    }

    public function test_sample_send_requires_manage_options(): void {
        $GLOBALS['intersoccer_test_current_user_caps'] = ['manage_options' => false];
        $service = $this->wooService();
        $result = $service->handleAdminPost([
            'bf_sample_send' => '1',
            '_wpnonce' => 'test',
            'bf_test_address' => 'ops@example.com',
        ]);
        $this->assertSame('forbidden', $result['code']);
        $this->assertSame([], $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
    }

    public function test_admin_page_offers_sample_send_beside_the_test_send(): void {
        $service = $this->makeService($this->novemberCoupon());
        ob_start();
        $service->renderPage();
        $html = (string) ob_get_clean();

        $addressAt = strpos($html, 'name="bf_test_address"');
        $this->assertNotFalse($addressAt);
        $form = substr($html, (int) $addressAt);
        $formEnd = strpos($form, '</form>');
        $this->assertNotFalse($formEnd);
        $form = substr($form, 0, (int) $formEnd);
        $this->assertStringContainsString('name="bf_test_send"', $form);
        $this->assertStringContainsString('name="bf_sample_send"', $form);
        $this->assertStringContainsString('Send sample email', $form);
        $this->assertStringContainsString('Send test email', $form);
        $this->assertStringContainsString('[SAMPLE]', $html);
        $this->assertStringContainsString('sample (fake) data', $html);
        $this->assertStringContainsString('does not use real sales', $html);
        $this->assertStringContainsString('does not use the Send to list', $html);
        $this->assertStringContainsString('does not require Enable', $html);
        $this->assertStringContainsString('does not mark the day as sent', $html);

        $_GET['bf_notice'] = 'sample_sent';
        $_GET['bf_detail'] = 'Sample email sent.';
        ob_start();
        $service->renderPage();
        $notice = (string) ob_get_clean();
        unset($_GET['bf_notice'], $_GET['bf_detail']);
        $this->assertStringContainsString('notice notice-success', $notice);
        $this->assertStringNotContainsString('notice-error', $notice);
        $this->assertStringContainsString('Sample email sent.', $notice);
    }

    public function test_settings_default_to_disabled_and_an_empty_recipient_list(): void {
        $service = $this->makeService($this->novemberCoupon());
        unset($GLOBALS['intersoccer_test_option_store'][DailyBfSalesEmail::OPTION_SETTINGS]);
        $settings = $service->settings();
        $this->assertFalse($settings['enabled']);
        $this->assertSame('', $settings['recipients']);
        $this->assertSame('08:00', $settings['send_time']);
        $this->assertSame('', $settings['coupon_code']);
        $this->assertSame('', $settings['campaign_start']);
        $this->assertSame(3, $settings['low_booking_threshold']);
        $this->assertSame(3, DailyBfSalesEmail::DEFAULT_LOW_BOOKING_THRESHOLD);
        $this->assertSame('', $settings['from_name']);
        $this->assertSame('', $settings['from_email']);
        $this->assertSame('', $settings['reply_to']);
    }

    public function test_low_and_zero_bookings_use_the_threshold_and_the_2027_scope(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        ob_start();
        $service->renderPage();
        $page = (string) ob_get_clean();
        $this->assertStringContainsString('name="bf_low_booking_threshold"', $page);
        $this->assertStringContainsString('value="3"', $page);
        $this->assertSame(3, $service->settings()['low_booking_threshold']);

        $products = [8301, 8302, 8303, 8304, 8305, 8306, 8307, 8308, 8401, 8402];
        $GLOBALS['intersoccer_test_get_posts_callback'] = static function ($args) use ($products) {
            $type = isset($args['post_type']) ? (string) $args['post_type'] : '';
            if ($type === 'product_variation') {
                $parent = isset($args['post_parent']) ? (int) $args['post_parent'] : 0;
                return $parent === 8306 ? [83061] : [];
            }
            if ($type === 'product') {
                return $products;
            }
            return [];
        };
        $GLOBALS['intersoccer_test_post_titles'] = [
            8301 => 'Busy Winter Camp',
            8302 => 'Quiet Winter Camp',
            8303 => 'Empty Winter Camp',
            8304 => 'Summer Future Camp',
            8305 => 'Year 2026 Camp',
            8306 => 'Past Winter Camp',
            8307 => 'Lakeside Spring Camp',
            8308 => 'City Spring Course',
            8399 => 'Draft Winter Camp',
            8401 => 'Shared Winter Camp',
            8402 => 'Camp Hiver Traduction',
        ];
        $meta = [
            8301 => [
                '_intersoccer_product_type' => 'camp',
                'attribute_pa_program-season' => 'Winter',
                'attribute_pa_program-year' => '2027',
                '_camp_start_date' => '2027-01-04',
                'attribute_pa_canton-region' => 'Geneva',
            ],
            8302 => [
                '_intersoccer_product_type' => 'camp',
                'pa_program-season' => 'Winter',
                'pa_program-year' => '2027',
                '_camp_start_date' => '2027-01-11',
                'pa_canton-region' => 'Zurich',
            ],
            8303 => [
                '_intersoccer_product_type' => 'camp',
                'Season' => 'Winter',
                'Program Year' => '2027',
                '_camp_start_date' => '2026-11-29',
                'Canton / Region' => 'Vaud',
            ],
            8304 => [
                '_intersoccer_product_type' => 'camp',
                'Jahreszeit' => 'Sommer',
                'Jahr' => '2027',
                '_camp_start_date' => '2027-07-01',
            ],
            8305 => [
                '_intersoccer_product_type' => 'camp',
                'Saison' => 'Hiver',
                'Année' => '2026',
                '_camp_start_date' => '2027-12-01',
            ],
            8306 => [
                '_intersoccer_product_type' => 'camp',
                'attribute_pa_program-season' => 'Winter',
                'attribute_pa_program-year' => '2027',
            ],
            83061 => [
                'attribute_pa_program-year' => '2027',
                '_camp_start_date' => '2026-01-04',
            ],
            8307 => [
                '_intersoccer_product_type' => 'camp',
                'Saison' => 'Printemps',
                'Semaine de camp' => 'Pâques',
                'attribute_pa_program-year' => '2027',
                '_camp_start_date' => '2027-04-06',
                'Canton / Région' => 'Bâle',
            ],
            8308 => [
                '_intersoccer_product_type' => 'course',
                'Jahreszeit' => 'Frühling',
                'pa_program-year' => '2027',
                '_camp_start_date' => '2027-03-02',
            ],
            8399 => [
                '_intersoccer_product_type' => 'camp',
                'attribute_pa_program-season' => 'Winter',
                'attribute_pa_program-year' => '2027',
                '_camp_start_date' => '2027-02-01',
            ],
            8401 => [
                '_intersoccer_product_type' => 'camp',
                'attribute_pa_program-season' => 'Winter',
                'attribute_pa_program-year' => '2027',
                '_camp_start_date' => '2027-02-02',
                'attribute_pa_canton-region' => 'Zug',
            ],
            8402 => [
                '_intersoccer_product_type' => 'camp',
                'Saison' => 'Hiver',
                'attribute_pa_program-year' => '2027',
                '_camp_start_date' => '2027-02-02',
            ],
        ];
        foreach ($meta as $postId => $pairs) {
            foreach ($pairs as $key => $value) {
                \InterSoccerRRTestMeta::$data[$postId][$key] = $value;
            }
        }

        $paid = (string) $this->unix('2026-11-28 10:00:00');
        $this->wpdb->orders = [
            [
                'id' => 901,
                'status' => 'wc-completed',
                'post_date' => '2026-11-28 10:00:00',
                'date_paid' => $paid,
                'items' => [
                    $this->item(9011, 'Busy Winter Camp', 8301, 0, 4, '40.00', '40.00', '3.08'),
                ],
            ],
            [
                'id' => 902,
                'status' => 'wc-processing',
                'post_date' => '2026-11-28 11:00:00',
                'date_paid' => $paid,
                'items' => [
                    $this->item(9021, 'Quiet Winter Camp', 8302, 0, 3, '30.00', '30.00', '2.31'),
                ],
            ],
            [
                'id' => 903,
                'status' => 'wc-on-hold',
                'post_date' => '2026-11-28 12:00:00',
                'date_paid' => $paid,
                'items' => [
                    $this->item(9031, 'Held Empty Camp', 8303, 0, 2, '20.00', '20.00', '1.54'),
                ],
            ],
            [
                'id' => 904,
                'status' => 'wc-completed',
                'post_date' => '2026-11-28 13:00:00',
                'date_paid' => '',
                'items' => [
                    $this->item(9041, 'Unpaid Empty Camp', 8303, 0, 5, '50.00', '50.00', '3.85'),
                ],
            ],
            [
                'id' => 905,
                'status' => 'wc-completed',
                'post_date' => '2026-11-28 14:00:00',
                'date_paid' => $paid,
                'items' => [
                    $this->item(9051, 'Shared Winter Camp', 8401, 0, 2, '20.00', '20.00', '1.54'),
                ],
            ],
            [
                'id' => 906,
                'status' => 'wc-completed',
                'post_date' => '2026-11-28 15:00:00',
                'date_paid' => $paid,
                'items' => [
                    $this->item(9061, 'Shared Winter Camp', 8402, 0, 2, '20.00', '20.00', '1.54'),
                ],
            ],
        ];
        $this->wpdb->itemMeta = [
            9011 => [
                'Attendee Name' => 'Hidden Player',
                'Parent Phone' => '555 010 0199',
            ],
            9021 => ['_intersoccer_canonical_activity_type' => 'camp'],
            9031 => ['Emergency Phone' => '+1 555 010 2000'],
            9041 => ['Attendee Name' => 'Hidden Player'],
            9051 => ['_intersoccer_canonical_activity_type' => 'camp'],
            9061 => ['_intersoccer_canonical_activity_type' => 'camp'],
        ];
        \InterSoccerRRTestMeta::$data[901]['_billing_email'] = 'booker@example.com';
        \InterSoccerRRTestMeta::$data[901]['_billing_phone'] = '555 010 0199';
        \InterSoccerRRTestMeta::$data[901]['_billing_first_name'] = 'Hidden Booker';
        \InterSoccerRRTestMeta::$data[904]['_billing_email'] = 'player@example.test';

        $hook = 'wpml_object_id';
        $GLOBALS['intersoccer_test_emit_wp_hooks'] = true;
        add_filter($hook, static function ($id) {
            return (int) $id === 8402 ? 8401 : $id;
        });
        try {
            $now = $this->zurich('2026-11-29 08:00:00');
            $digest = $service->buildDigest($now);
            $this->assertSame(['Quiet Winter Camp'], $this->bookingLabels($digest['low_bookings']));
            $quiet = $digest['low_bookings'][0];
            $this->assertSame(['label', 'season', 'type', 'region', 'count'], array_keys($quiet));
            $this->assertSame('Winter', $quiet['season']);
            $this->assertSame('Camp', $quiet['type']);
            $this->assertSame('Zurich', $quiet['region']);
            $this->assertSame(3, $quiet['count']);
            $this->assertSame(
                ['City Spring Course', 'Empty Winter Camp', 'Lakeside Spring Camp'],
                $this->bookingLabels($digest['zero_bookings'])
            );
            $zero = [];
            foreach ($digest['zero_bookings'] as $row) {
                $this->assertSame(['label', 'season', 'type', 'region', 'count'], array_keys($row));
                $this->assertSame(0, $row['count']);
                $zero[$row['label']] = $row;
            }
            $this->assertSame('Winter', $zero['Empty Winter Camp']['season']);
            $this->assertSame('Vaud', $zero['Empty Winter Camp']['region']);
            $this->assertSame('Easter', $zero['Lakeside Spring Camp']['season']);
            $this->assertSame('Camp', $zero['Lakeside Spring Camp']['type']);
            $this->assertSame('Basel-Stadt', $zero['Lakeside Spring Camp']['region']);
            $this->assertSame('Spring', $zero['City Spring Course']['season']);
            $this->assertSame('Course', $zero['City Spring Course']['type']);

            $html = $service->renderHtml($digest);
            $lowHtml = $this->htmlSection($html, '<h3>Low bookings</h3>', '<h3>Zero bookings</h3>');
            $zeroHtml = $this->htmlSection($html, '<h3>Zero bookings</h3>', '<h2>Running total since campaign start</h2>');
            $this->assertStringContainsString('Quiet Winter Camp', $lowHtml);
            $this->assertStringContainsString('<th>Event</th><th>Season</th><th>Type</th><th>Region</th><th>Count</th>', $lowHtml);
            $this->assertStringNotContainsString('Busy Winter Camp', $lowHtml);
            $this->assertStringNotContainsString('Shared Winter Camp', $lowHtml);
            $this->assertStringContainsString('Empty Winter Camp', $zeroHtml);
            $this->assertStringContainsString('Lakeside Spring Camp', $zeroHtml);
            $this->assertStringContainsString('>Easter<', $zeroHtml);
            $this->assertStringContainsString('City Spring Course', $zeroHtml);
            foreach (['Summer Future Camp', 'Year 2026 Camp', 'Past Winter Camp', 'Draft Winter Camp', 'Camp Hiver Traduction', 'Held Empty Camp', 'Unpaid Empty Camp'] as $absent) {
                $this->assertStringNotContainsString($absent, $lowHtml . $zeroHtml);
            }
            foreach (['Hidden Booker', 'Hidden Player', 'booker@example.com', 'player@example.test', 'mailto:', '555 010 0199', '+1 555 010 2000'] as $private) {
                $this->assertStringNotContainsString($private, $html);
            }
            $this->assertDoesNotMatchRegularExpression('/\b\d{3}[-. ]\d{3}[-. ]\d{4}\b/', $html);

            $saved = $service->handleAdminPost([
                'bf_save' => '1',
                '_wpnonce' => 'test',
                'bf_recipients' => 'ops@example.com',
                'bf_send_time' => '08:00',
                'bf_coupon_code' => 'BF',
                'bf_campaign_start' => '2026-11-28',
                'bf_low_booking_threshold' => '4',
                'bf_enabled' => '1',
            ]);
            $this->assertTrue($saved['ok']);
            $this->assertSame(4, $service->settings()['low_booking_threshold']);
            $raised = $service->buildDigest($now);
            $this->assertSame(
                ['Busy Winter Camp', 'Quiet Winter Camp', 'Shared Winter Camp'],
                $this->bookingLabels($raised['low_bookings'])
            );
            $byLabel = [];
            foreach ($raised['low_bookings'] as $row) {
                $byLabel[$row['label']] = $row;
            }
            $this->assertSame(4, $byLabel['Busy Winter Camp']['count']);
            $this->assertSame('Geneva', $byLabel['Busy Winter Camp']['region']);
            $this->assertSame(4, $byLabel['Shared Winter Camp']['count']);
            $this->assertSame('Zug', $byLabel['Shared Winter Camp']['region']);
            $this->assertSame(1, count(array_filter($raised['low_bookings'], static function ($row) {
                return $row['label'] === 'Shared Winter Camp';
            })));
            $this->assertSame(
                ['City Spring Course', 'Empty Winter Camp', 'Lakeside Spring Camp'],
                $this->bookingLabels($raised['zero_bookings'])
            );

            $reset = $service->handleAdminPost([
                'bf_save' => '1',
                '_wpnonce' => 'test',
                'bf_recipients' => 'ops@example.com',
                'bf_send_time' => '08:00',
                'bf_coupon_code' => 'BF',
                'bf_campaign_start' => '2026-11-28',
                'bf_low_booking_threshold' => 'nope',
                'bf_enabled' => '1',
            ]);
            $this->assertTrue($reset['ok']);
            $this->assertSame(3, $service->settings()['low_booking_threshold']);
        } finally {
            unset($GLOBALS['intersoccer_test_wp_hooks']['filters'][$hook]);
            $GLOBALS['intersoccer_test_emit_wp_hooks'] = false;
            unset($GLOBALS['intersoccer_test_get_posts_callback'], $GLOBALS['intersoccer_test_post_titles']);
        }
    }

    public function test_bookings_before_the_campaign_window_are_not_flagged_low_or_zero(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $products = [8501, 8502];
        $GLOBALS['intersoccer_test_get_posts_callback'] = static function ($args) use ($products) {
            $type = isset($args['post_type']) ? (string) $args['post_type'] : '';
            if ($type === 'product') {
                return $products;
            }
            return [];
        };
        $GLOBALS['intersoccer_test_post_titles'] = [
            8501 => 'Early Winter Camp',
            8502 => 'Quiet Early Camp',
        ];
        $meta = [
            8501 => [
                '_intersoccer_product_type' => 'camp',
                'attribute_pa_program-season' => 'Winter',
                'attribute_pa_program-year' => '2027',
                '_camp_start_date' => '2027-01-04',
                'attribute_pa_canton-region' => 'Geneva',
            ],
            8502 => [
                '_intersoccer_product_type' => 'camp',
                'attribute_pa_program-season' => 'Winter',
                'attribute_pa_program-year' => '2027',
                '_camp_start_date' => '2027-01-11',
                'attribute_pa_canton-region' => 'Zurich',
            ],
        ];
        foreach ($meta as $postId => $pairs) {
            foreach ($pairs as $key => $value) {
                \InterSoccerRRTestMeta::$data[$postId][$key] = $value;
            }
        }
        $this->wpdb->orders = [
            [
                'id' => 951,
                'status' => 'wc-completed',
                'post_date' => '2026-10-02 10:00:00',
                'date_paid' => (string) $this->unix('2026-10-02 10:00:00'),
                'items' => [
                    $this->item(9511, 'Early Winter Camp', 8501, 0, 4, '40.00', '40.00', '3.08'),
                ],
            ],
            [
                'id' => 952,
                'status' => 'wc-processing',
                'post_date' => '2026-10-03 11:00:00',
                'date_paid' => (string) $this->unix('2026-10-03 11:00:00'),
                'items' => [
                    $this->item(9521, 'Quiet Early Camp', 8502, 0, 1, '10.00', '10.00', '0.77'),
                ],
            ],
            [
                'id' => 953,
                'status' => 'wc-on-hold',
                'post_date' => '2026-10-04 12:00:00',
                'date_paid' => (string) $this->unix('2026-10-04 12:00:00'),
                'items' => [
                    $this->item(9531, 'Held Early Camp', 8502, 0, 9, '90.00', '90.00', '6.93'),
                ],
            ],
        ];
        try {
            $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
            $low = $this->bookingLabels($digest['low_bookings']);
            $zero = $this->bookingLabels($digest['zero_bookings']);
            $this->assertNotContains('Early Winter Camp', $low);
            $this->assertNotContains('Early Winter Camp', $zero);
            $this->assertSame(['Quiet Early Camp'], $low);
            $this->assertSame(1, $digest['low_bookings'][0]['count']);
            $this->assertSame(['label', 'season', 'type', 'region', 'count'], array_keys($digest['low_bookings'][0]));
            $this->assertSame([], $zero);

            $sql = '';
            foreach ($this->wpdb->queries as $query) {
                if (strpos($query, "paid_meta.meta_value <> '0'") !== false
                    && strpos($query, 'CAST(paid_meta.meta_value AS UNSIGNED)') === false
                ) {
                    $sql = $query;
                }
            }
            $this->assertNotSame('', $sql);
            $this->assertStringContainsString("'wc-processing'", $sql);
            $this->assertStringContainsString("'wc-completed'", $sql);
            $this->assertStringNotContainsString("'wc-on-hold'", $sql);
        } finally {
            unset($GLOBALS['intersoccer_test_get_posts_callback'], $GLOBALS['intersoccer_test_post_titles']);
        }
    }

    public function test_order_admin_link_uses_post_edit_when_hpos_is_off(): void {
        $this->loadHposClassesWithUsageOff();
        $this->assertTrue(class_exists('Automattic\\WooCommerce\\Internal\\DataStores\\Orders\\OrdersTableDataStore', false));
        $this->assertFalse(\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled());

        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $this->wpdb->orders = [[
            'id' => 880,
            'status' => 'wc-failed',
            'post_date' => '2026-11-28 10:00:00',
            'date_paid' => '',
            'items' => [
                $this->item(8801, 'Failed Link Camp', 880, 0, 1, '10.00', '10.00', '0.77'),
            ],
        ]];
        $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        $this->assertCount(1, $digest['attention_orders']);
        $url = (string) $digest['attention_orders'][0]['admin_url'];
        $this->assertStringContainsString('post.php?post=880&action=edit', $url);
        $this->assertStringNotContainsString('page=wc-orders', $url);
        $html = $service->renderHtml($digest);
        $this->assertStringContainsString('post.php?post=880&action=edit', $html);
        $this->assertStringNotContainsString('page=wc-orders', $html);
    }

    public function test_order_list_columns_for_a_paid_order(): void {
        $service = $this->enabledService([
            'start' => $this->unix('2026-11-01 00:00:00'),
            'expires' => $this->unix('2026-11-30 23:59:59'),
        ], 'ops@example.com');
        $this->wpdb->orders = [
            [
                'id' => 9290,
                'post_date' => '2026-11-10 09:00:00',
                'date_paid' => (string) $this->unix('2026-11-10 09:00:00'),
                'items' => [
                    $this->item(92901, 'Earlier Camp', 9290, 0, 1, '15.00', '15.00', '0.00'),
                ],
            ],
            [
                'id' => 9301,
                'post_date' => '2026-11-28 08:00:00',
                'date_paid' => (string) $this->unix('2026-11-28 10:30:00'),
                'items' => [
                    $this->item(93011, 'North Camp', 9301, 0, 1, '100.00', '100.00', '7.70'),
                    $this->item(93012, 'South Course', 9302, 0, 1, '40.00', '40.00', '3.08'),
                ],
            ],
        ];
        $this->wpdb->itemMeta = [
            92901 => ['_intersoccer_canonical_activity_type' => 'camp'],
            93011 => [
                '_intersoccer_canonical_activity_type' => 'camp',
                'Sites InterSoccer' => 'Hall North',
            ],
            93012 => [
                '_intersoccer_canonical_activity_type' => 'course',
                'Sites InterSoccer' => 'Hall South',
            ],
        ];
        global $intersoccer_test_wc_get_order_callback;
        $intersoccer_test_wc_get_order_callback = static function ($orderId) {
            if ((int) $orderId !== 9301) {
                return false;
            }
            return new class(9301) {
                /** @var int */
                private $id;

                public function __construct($id) {
                    $this->id = (int) $id;
                }

                public function get_order_number() {
                    return (string) $this->id;
                }

                public function get_customer_id() {
                    return 77;
                }

                public function is_returning_customer() {
                    return true;
                }

                public function get_meta($key, $single = true) {
                    $meta = [
                        '_wc_order_attribution_source_type' => 'organic',
                        '_wc_order_attribution_utm_source' => 'google',
                        'wpml_language' => 'fr',
                    ];
                    return isset($meta[$key]) ? $meta[$key] : '';
                }
            };
        };

        $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        $this->assertSame(1, $digest['daily']['order_count']);
        $this->assertSame(2, $digest['campaign']['order_count']);
        $this->assertCount(1, $digest['daily_orders']);
        $order = $digest['daily_orders'][0];
        $this->assertSame('2026-11-28 10:30', $order['paid_at']);
        $this->assertSame('9301', $order['order_number']);
        $this->assertSame('North Camp; South Course', $order['products']);
        $this->assertSame('Hall North; Hall South', $order['venues']);
        $this->assertSame('140.00', $this->cents((float) $order['net_ex_vat']));
        $this->assertSame('150.78', $this->cents((float) $order['net_inc_vat']));
        $this->assertSame('Returning', $order['customer_type']);
        $this->assertSame('Organic: Google', $order['attribution']);
        $this->assertSame('fr', $order['language']);

        $html = $service->renderHtml($digest);
        $list = $this->htmlSection($html, '<h3>Paid orders</h3>', '<h3>Regions</h3>');
        $this->assertStringContainsString('Date and time (Europe/Zurich)', $list);
        $this->assertStringContainsString('>2026-11-28 10:30<', $list);
        $this->assertStringContainsString('>9301<', $list);
        $this->assertStringContainsString('North Camp; South Course', $list);
        $this->assertStringContainsString('Hall North; Hall South', $list);
        $this->assertStringNotContainsString('>140.00<', $list);
        $this->assertStringNotContainsString('Ex-VAT', $list);
        $this->assertStringContainsString('>150.78<', $list);
        $this->assertStringContainsString('>Returning<', $list);
        $this->assertStringContainsString('Organic: Google', $list);
        $this->assertStringContainsString('>fr<', $list);
        $this->assertStringNotContainsString('Earlier Camp', $list);
        $this->assertStringNotContainsString('secret-buyer@example.com', $html);

        $this->wpdb->orders = [];
        $empty = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        $this->assertSame([], $empty['daily_orders']);
        $this->assertStringContainsString(
            'No paid orders in this window.',
            $service->renderHtml($empty)
        );
    }

    public function test_order_list_attribution_is_unknown_when_meta_is_missing(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $this->wpdb->orders = [[
            'id' => 9401,
            'post_date' => '2026-11-28 10:00:00',
            'date_paid' => (string) $this->unix('2026-11-28 10:00:00'),
            'items' => [
                $this->item(94011, 'Plain Course', 9401, 0, 1, '20.00', '20.00', '0.00'),
            ],
        ]];
        $this->wpdb->itemMeta = [
            94011 => [
                '_intersoccer_canonical_activity_type' => 'course',
                'Sites InterSoccer' => 'Hall North',
            ],
        ];
        \InterSoccerRRTestMeta::$data[9401]['wpml_language'] = 'it';

        $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        $this->assertCount(1, $digest['daily_orders']);
        $this->assertSame('Unknown', $digest['daily_orders'][0]['attribution']);
        $this->assertSame('Unknown', $digest['daily_orders'][0]['language']);
        $this->assertSame('New', $digest['daily_orders'][0]['customer_type']);
        $html = $service->renderHtml($digest);
        $list = $this->htmlSection($html, '<h3>Paid orders</h3>', '<h3>Regions</h3>');
        $this->assertStringContainsString('>Unknown<', $list);
        $this->assertStringNotContainsString('Organic:', $list);
        $this->assertStringNotContainsString('>it<', $list);
    }

    public function test_customer_type_uses_woocommerce_then_earlier_paid_order(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $paid = (string) $this->unix('2026-11-28 10:00:00');
        $orders = [];
        $meta = [];
        foreach ([9201, 9202, 9203, 9204, 9205] as $id) {
            $orders[] = [
                'id' => $id,
                'post_date' => '2026-11-28 10:00:00',
                'date_paid' => $paid,
                'items' => [
                    $this->item($id * 10, 'Typed Camp ' . $id, $id, 0, 1, '10.00', '10.00', '0.00'),
                ],
            ];
            $meta[$id * 10] = ['_intersoccer_canonical_activity_type' => 'camp'];
        }
        $this->wpdb->orders = $orders;
        $this->wpdb->itemMeta = $meta;

        global $intersoccer_test_wc_get_order_callback, $intersoccer_test_wc_get_orders_callback;
        $queries = [];
        $intersoccer_test_wc_get_order_callback = static function ($orderId) {
            $orderId = (int) $orderId;
            $flagged = [9201 => true, 9202 => false];
            if (array_key_exists($orderId, $flagged)) {
                return new class($orderId, 99, $flagged[$orderId]) {
                    /** @var int */
                    private $id;
                    /** @var int */
                    private $customerId;
                    /** @var bool */
                    private $returning;

                    public function __construct($id, $customerId, $returning) {
                        $this->id = (int) $id;
                        $this->customerId = (int) $customerId;
                        $this->returning = (bool) $returning;
                    }

                    public function get_order_number() {
                        return (string) $this->id;
                    }

                    public function get_customer_id() {
                        return $this->customerId;
                    }

                    public function is_returning_customer() {
                        return $this->returning;
                    }

                    public function get_meta($key, $single = true) {
                        return '';
                    }
                };
            }
            $accounts = [9203 => 42, 9204 => 43, 9205 => 0];
            if (!array_key_exists($orderId, $accounts)) {
                return false;
            }
            return new class($orderId, $accounts[$orderId]) {
                /** @var int */
                private $id;
                /** @var int */
                private $customerId;

                public function __construct($id, $customerId) {
                    $this->id = (int) $id;
                    $this->customerId = (int) $customerId;
                }

                public function get_order_number() {
                    return (string) $this->id;
                }

                public function get_customer_id() {
                    return $this->customerId;
                }

                public function get_meta($key, $single = true) {
                    return '';
                }
            };
        };
        $intersoccer_test_wc_get_orders_callback = static function ($args) use (&$queries) {
            $queries[] = $args;
            $customer = (int) ($args['customer_id'] ?? 0);
            if ($customer === 42) {
                return [800];
            }
            return [];
        };

        $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        $byNumber = [];
        foreach ($digest['daily_orders'] as $row) {
            $byNumber[$row['order_number']] = $row['customer_type'];
        }
        $this->assertSame('Returning', $byNumber['9201']);
        $this->assertSame('New', $byNumber['9202']);
        $this->assertSame('Returning', $byNumber['9203']);
        $this->assertSame('New', $byNumber['9204']);
        $this->assertSame('New', $byNumber['9205']);

        $customers = [];
        foreach ($queries as $args) {
            $this->assertContains('processing', $args['status']);
            $this->assertContains('completed', $args['status']);
            $this->assertStringStartsWith('<', (string) $args['date_paid']);
            $customers[] = (int) ($args['customer_id'] ?? 0);
        }
        $this->assertContains(42, $customers);
        $this->assertContains(43, $customers);
        $this->assertNotContains(99, $customers);
        $this->assertNotContains(0, $customers);
    }

    public function test_region_display_buckets_include_named_labels_and_unknown(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $paid = (string) $this->unix('2026-11-28 10:00:00');
        $rows = [
            9501 => ['_intersoccer_canonical_canton' => 'zug'],
            9502 => ['Canton / Region' => 'Zoug'],
            9503 => ['pa_canton-region' => 'Cham'],
            9504 => ['Canton / Region' => 'Versoix'],
            9505 => ['Canton / Region' => 'Vaud'],
            9506 => ['Canton / Région' => 'Bâle'],
            9507 => ['Canton / Région' => 'Genève'],
            9508 => ['Kanton / Region' => 'Zürich'],
            9509 => [],
            9510 => ['Canton / Region' => 'Neuchatel'],
        ];
        $orders = [];
        $meta = [];
        foreach ($rows as $id => $itemMeta) {
            $orders[] = [
                'id' => $id,
                'post_date' => '2026-11-28 10:00:00',
                'date_paid' => $paid,
                'items' => [
                    $this->item($id * 10, 'Bucket Camp ' . $id, $id, 0, 1, '10.00', '10.00', '0.00'),
                ],
            ];
            $itemMeta['_intersoccer_canonical_activity_type'] = 'camp';
            $meta[$id * 10] = $itemMeta;
        }
        $this->wpdb->orders = $orders;
        $this->wpdb->itemMeta = $meta;

        $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        $daily = $digest['daily'];
        $this->assertSame(3, $this->regionByLabel($daily, 'Zug/Cham')['quantity']);
        $this->assertSame(2, $this->regionByLabel($daily, 'Geneva/Versoix')['quantity']);
        $this->assertSame(1, $this->regionByLabel($daily, 'Vaud')['quantity']);
        $this->assertSame(1, $this->regionByLabel($daily, 'Basel')['quantity']);
        $this->assertSame(1, $this->regionByLabel($daily, 'Zurich')['quantity']);
        $this->assertSame(2, $this->regionByLabel($daily, 'Unknown')['quantity']);

        $html = $service->renderHtml($digest);
        $regions = $this->htmlSection($html, '<h3>Regions</h3>', '<h3>Season and type</h3>');
        foreach (['Geneva/Versoix', 'Vaud', 'Basel', 'Zug/Cham', 'Zurich', 'Unknown'] as $label) {
            $this->assertStringContainsString($label, $regions, $label);
        }
        $this->assertStringNotContainsString('Basel-Stadt', $regions);
        $this->assertStringNotContainsString('>Cham<', $regions);
        $this->assertStringNotContainsString('>Versoix<', $regions);
        $this->assertStringNotContainsString('>Zug<', $regions);
        $this->assertStringNotContainsString('Neuchatel', $regions);
        $this->assertStringNotContainsString('unmapped:', $regions);
        $this->assertStringContainsString('<td>Total</td><td>10</td>', $regions);
    }

    public function test_champel_venue_buckets_as_geneva_not_zug(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $paid = (string) $this->unix('2026-11-28 10:00:00');
        $rows = [
            9521 => ['Canton / Region' => 'Stade de Vessy, Champel'],
            9522 => ['Canton / Region' => 'Cham'],
            9523 => ['Canton / Region' => 'Championnat'],
        ];
        $orders = [];
        $meta = [];
        foreach ($rows as $id => $itemMeta) {
            $orders[] = [
                'id' => $id,
                'post_date' => '2026-11-28 10:00:00',
                'date_paid' => $paid,
                'items' => [
                    $this->item($id * 10, 'Sample Camp A', $id, 0, 1, '10.00', '10.00', '0.00'),
                ],
            ];
            $itemMeta['_intersoccer_canonical_activity_type'] = 'camp';
            $meta[$id * 10] = $itemMeta;
        }
        $this->wpdb->orders = $orders;
        $this->wpdb->itemMeta = $meta;

        $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        $daily = $digest['daily'];
        $this->assertSame(1, $this->regionByLabel($daily, 'Geneva/Versoix')['quantity']);
        $this->assertSame(1, $this->regionByLabel($daily, 'Zug/Cham')['quantity']);
        $this->assertSame(1, $this->regionByLabel($daily, 'Unknown')['quantity']);

        $html = $service->renderHtml($digest);
        $regions = $this->htmlSection($html, '<h3>Regions</h3>', '<h3>Season and type</h3>');
        $this->assertStringContainsString('>Geneva/Versoix</td><td>1</td>', $regions);
        $this->assertStringContainsString('>Zug/Cham</td><td>1</td>', $regions);
        $this->assertStringNotContainsString('>Zug/Cham</td><td>2</td>', $regions);
        $this->assertStringNotContainsString('Champel', $regions);
    }

    public function test_programme_buckets_keep_primary_rows_and_remaining_types(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $paid = (string) $this->unix('2026-11-28 10:00:00');
        $lines = [
            9601 => ['course', 'Autumn Course', ['Season' => 'Autumn']],
            9602 => ['course', 'Winter Course', ['Season' => 'Winter']],
            9603 => ['course', 'Spring Course', ['Season' => 'Spring']],
            9604 => ['camp', 'Easter Field Camp', ['Season' => 'Easter', 'Camp Terms' => 'Week 1: March 22-25 (4 days)']],
            9605 => ['camp', 'Summer Camp', ['Season' => 'Summer']],
            9606 => ['camp', 'Spring Camp', ['Season' => 'Spring']],
            9607 => ['course', 'Easter Course', ['Season' => 'Easter']],
            9608 => ['birthday', 'Party Booking', ['Season' => 'Spring']],
            9609 => ['tournament', 'Cup Booking', ['Season' => 'Summer']],
            9610 => ['camp', 'Unspecified Camp', []],
        ];
        $orders = [];
        $meta = [];
        foreach ($lines as $id => $line) {
            $orders[] = [
                'id' => $id,
                'post_date' => '2026-11-28 10:00:00',
                'date_paid' => $paid,
                'items' => [
                    $this->item($id * 10, $line[1], $id, 0, 1, '10.00', '10.00', '0.00'),
                ],
            ];
            $itemMeta = $line[2];
            $itemMeta['_intersoccer_canonical_activity_type'] = $line[0];
            $meta[$id * 10] = $itemMeta;
        }
        $this->wpdb->orders = $orders;
        $this->wpdb->itemMeta = $meta;

        $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        $daily = $digest['daily'];
        $this->assertSame(1, $this->seasonTypeByLabel($daily, 'Autumn Courses')['quantity']);
        $this->assertSame(1, $this->seasonTypeByLabel($daily, 'Winter Courses')['quantity']);
        $this->assertSame(1, $this->seasonTypeByLabel($daily, 'Spring Courses')['quantity']);
        $this->assertSame(1, $this->seasonTypeByLabel($daily, 'Easter Camps')['quantity']);
        $this->assertSame(1, $this->seasonTypeByLabel($daily, 'Summer Camps')['quantity']);
        $this->assertSame(1, $this->seasonTypeByLabel($daily, 'Spring Camps')['quantity']);
        $this->assertSame(1, $this->seasonTypeByLabel($daily, 'Easter Courses')['quantity']);
        $this->assertSame(1, $this->seasonTypeByLabel($daily, 'Spring Birthdays')['quantity']);
        $this->assertSame(1, $this->seasonTypeByLabel($daily, 'Summer Tournaments')['quantity']);
        $this->assertSame(1, $this->seasonTypeByLabel($daily, 'Camps')['quantity']);

        $html = $service->renderHtml($digest);
        $section = $this->htmlSection($html, '<h3>Season and type</h3>', '<h3>Products</h3>');
        foreach (['Autumn Courses', 'Winter Courses', 'Spring Courses', 'Easter Camps', 'Summer Camps', 'Other'] as $label) {
            $this->assertStringContainsString($label, $section, $label);
        }
        $this->assertStringNotContainsString('Spring Camps', $section);
        $this->assertStringNotContainsString('Easter Courses', $section);
        $this->assertStringContainsString(
            '>Other</td><td>5</td><td>50.00</td><td>5</td><td>50.00</td><td>50.0%</td><td>50.0%</td>',
            $section
        );
        $this->assertStringContainsString(
            '<td>Total</td><td>10</td><td>100.00</td><td>10</td><td>100.00</td><td>100.0%</td><td>100.0%</td><td>100.0%</td><td>100.0%</td>',
            $section
        );
        $this->assertStringContainsString(
            '>Easter Camps</td><td>1</td><td>10.00</td><td>1</td><td>10.00</td><td>10.0%</td><td>10.0%</td>',
            $section
        );
    }

    public function test_primary_programme_rows_stay_visible_when_quantity_is_zero(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $paid = (string) $this->unix('2026-11-28 10:00:00');
        $lines = [
            9621 => ['course', 'Winter Course', ['Season' => 'Winter']],
            9622 => ['course', 'Spring Course', ['Season' => 'Spring']],
            9623 => ['camp', 'Summer Camp', ['Season' => 'Summer']],
        ];
        $orders = [];
        $meta = [];
        foreach ($lines as $id => $line) {
            $orders[] = [
                'id' => $id,
                'post_date' => '2026-11-28 10:00:00',
                'date_paid' => $paid,
                'items' => [
                    $this->item($id * 10, $line[1], $id, 0, 1, '10.00', '10.00', '0.00'),
                ],
            ];
            $itemMeta = $line[2];
            $itemMeta['_intersoccer_canonical_activity_type'] = $line[0];
            $meta[$id * 10] = $itemMeta;
        }
        $this->wpdb->orders = $orders;
        $this->wpdb->itemMeta = $meta;

        $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        $html = $service->renderHtml($digest);
        $section = $this->htmlSection($html, '<h3>Season and type</h3>', '<h3>Products</h3>');
        foreach (['Winter Courses', 'Spring Courses', 'Easter Camps', 'Summer Camps'] as $label) {
            $this->assertStringContainsString($label, $section, $label);
        }
        $this->assertStringNotContainsString('>Autumn Courses</td>', $section);
        $this->assertStringContainsString(
            '>Easter Camps</td><td>0</td><td>0.00</td><td>0</td><td>0.00</td><td>0.0%</td><td>0.0%</td><td>0.0%</td><td>0.0%</td>',
            $section
        );
        $this->assertStringContainsString(
            '>Winter Courses</td><td>1</td><td>10.00</td><td>1</td><td>10.00</td><td>33.4%</td><td>33.4%</td><td>33.4%</td><td>33.4%</td>',
            $section
        );
        $this->assertStringContainsString(
            '>Spring Courses</td><td>1</td><td>10.00</td><td>1</td><td>10.00</td><td>33.3%</td><td>33.3%</td><td>33.3%</td><td>33.3%</td>',
            $section
        );
        $this->assertStringContainsString(
            '>Summer Camps</td><td>1</td><td>10.00</td><td>1</td><td>10.00</td><td>33.3%</td><td>33.3%</td><td>33.3%</td><td>33.3%</td>',
            $section
        );
        $this->assertStringNotContainsString('>Other</td>', $section);
        $this->assertStringNotContainsString('>Unknown</td>', $section);
        $this->assertStringContainsString(
            '<td>Total</td><td>3</td><td>30.00</td><td>3</td><td>30.00</td><td>100.0%</td><td>100.0%</td><td>100.0%</td><td>100.0%</td>',
            $section
        );
    }

    public function test_region_percentages_and_totals_use_the_table_total(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $paid = (string) $this->unix('2026-11-28 10:00:00');
        $this->wpdb->orders = [
            [
                'id' => 9701,
                'post_date' => '2026-11-28 10:00:00',
                'date_paid' => $paid,
                'items' => [
                    $this->item(97011, 'Geneva Booking', 9701, 0, 1, '30.00', '30.00', '0.00'),
                ],
            ],
            [
                'id' => 9702,
                'post_date' => '2026-11-28 11:00:00',
                'date_paid' => $paid,
                'items' => [
                    $this->item(97021, 'Vaud Booking', 9702, 0, 3, '10.00', '10.00', '0.00'),
                ],
            ],
        ];
        $this->wpdb->itemMeta = [
            97011 => [
                '_intersoccer_canonical_activity_type' => 'camp',
                'Canton / Region' => 'Geneva',
            ],
            97021 => [
                '_intersoccer_canonical_activity_type' => 'camp',
                'Canton / Region' => 'Vaud',
            ],
        ];
        $html = $service->renderHtml($service->buildDigest($this->zurich('2026-11-29 08:00:00')));
        $regions = $this->htmlSection($html, '<h3>Regions</h3>', '<h3>Season and type</h3>');
        $this->assertStringContainsString(
            '>Geneva/Versoix</td><td>1</td><td>30.00</td><td>1</td><td>30.00</td><td>25.0%</td><td>75.0%</td><td>25.0%</td><td>75.0%</td>',
            $regions
        );
        $this->assertStringContainsString(
            '>Vaud</td><td>3</td><td>10.00</td><td>3</td><td>10.00</td><td>75.0%</td><td>25.0%</td><td>75.0%</td><td>25.0%</td>',
            $regions
        );
        $this->assertStringContainsString(
            '<td>Total</td><td>4</td><td>40.00</td><td>4</td><td>40.00</td><td>100.0%</td><td>100.0%</td><td>100.0%</td><td>100.0%</td>',
            $regions
        );

        $this->wpdb->orders = [
            [
                'id' => 9711,
                'post_date' => '2026-11-28 10:00:00',
                'date_paid' => $paid,
                'items' => [
                    $this->item(97111, 'Geneva Share', 9711, 0, 1, '10.00', '10.00', '0.00'),
                ],
            ],
            [
                'id' => 9712,
                'post_date' => '2026-11-28 11:00:00',
                'date_paid' => $paid,
                'items' => [
                    $this->item(97121, 'Vaud Share', 9712, 0, 1, '10.00', '10.00', '0.00'),
                ],
            ],
            [
                'id' => 9713,
                'post_date' => '2026-11-28 12:00:00',
                'date_paid' => $paid,
                'items' => [
                    $this->item(97131, 'Basel Share', 9713, 0, 1, '10.00', '10.00', '0.00'),
                ],
            ],
        ];
        $this->wpdb->itemMeta = [
            97111 => [
                '_intersoccer_canonical_activity_type' => 'camp',
                'Canton / Region' => 'Geneva',
            ],
            97121 => [
                '_intersoccer_canonical_activity_type' => 'camp',
                'Canton / Region' => 'Vaud',
            ],
            97131 => [
                '_intersoccer_canonical_activity_type' => 'camp',
                'Canton / Region' => 'Basel',
            ],
        ];
        $rounded = $service->renderHtml($service->buildDigest($this->zurich('2026-11-29 08:00:00')));
        $roundedRegions = $this->htmlSection($rounded, '<h3>Regions</h3>', '<h3>Season and type</h3>');
        $this->assertStringContainsString('>Geneva/Versoix</td><td>1</td><td>10.00</td><td>1</td><td>10.00</td><td>33.4%</td>', $roundedRegions);
        $this->assertStringContainsString('>Vaud</td><td>1</td><td>10.00</td><td>1</td><td>10.00</td><td>33.3%</td>', $roundedRegions);
        $this->assertStringContainsString('>Basel</td><td>1</td><td>10.00</td><td>1</td><td>10.00</td><td>33.3%</td>', $roundedRegions);
        $this->assertStringContainsString('<td>Total</td><td>3</td><td>30.00</td><td>3</td><td>30.00</td><td>100.0%</td><td>100.0%</td>', $roundedRegions);
    }

    public function test_sample_and_test_send_render_the_order_list_and_summary(): void {
        $sampleService = $this->wooService();
        $sample = $sampleService->sendSample('ops@example.com');
        $this->assertTrue($sample['ok']);
        $sampleMail = $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0];
        $this->assertStringStartsWith('[SAMPLE] ', $sampleMail['subject']);
        $this->assertStringContainsString(DailyBfSalesEmail::SAMPLE_BANNER, $sampleMail['message']);
        $this->assertStringContainsString('<h3>Paid orders</h3>', $sampleMail['message']);
        $this->assertStringContainsString('>900201<', $sampleMail['message']);
        $this->assertStringContainsString('Organic: Google', $sampleMail['message']);
        $this->assertStringContainsString('Geneva/Versoix', $sampleMail['message']);
        $this->assertStringContainsString('Autumn Courses', $sampleMail['message']);
        $this->assertStringContainsString('Daily % bookings', $sampleMail['message']);
        $this->assertStringNotContainsString('Should Not Load', $sampleMail['message']);

        $GLOBALS['intersoccer_rr_bf_wp_mail_log'] = [];
        $service = $this->enabledService($this->novemberCoupon(), 'list@example.test');
        $this->wpdb->orders = [[
            'id' => 9801,
            'post_date' => '2026-11-28 10:00:00',
            'date_paid' => (string) $this->unix('2026-11-28 10:00:00'),
            'items' => [
                $this->item(98011, 'North Camp', 9801, 0, 1, '10.00', '10.00', '0.00'),
            ],
        ]];
        $this->wpdb->itemMeta = [
            98011 => ['_intersoccer_canonical_activity_type' => 'camp'],
        ];
        $result = $service->sendTest('ops@example.com', $this->zurich('2026-11-29 08:00:00'));
        $this->assertTrue($result['ok']);
        $mail = $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0];
        $this->assertStringStartsWith('[TEST] ', $mail['subject']);
        $this->assertStringNotContainsString('[SAMPLE]', $mail['subject']);
        $this->assertStringNotContainsString(DailyBfSalesEmail::SAMPLE_BANNER, $mail['message']);
        $this->assertStringContainsString('<h3>Paid orders</h3>', $mail['message']);
        $this->assertStringContainsString('North Camp', $mail['message']);
        $this->assertStringContainsString('Daily % sales', $mail['message']);
        $this->assertStringNotContainsString('900201', $mail['message']);
    }

    public function test_rendered_email_is_vat_included_only(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $paid = (string) $this->unix('2026-11-28 10:00:00');
        $this->wpdb->orders = [[
            'id' => 7301,
            'post_date' => '2026-11-28 10:00:00',
            'date_paid' => $paid,
            'items' => [
                $this->item(73011, 'Sample Autumn Camp', 7301, 0, 1, '100.00', '100.00', '7.70'),
                $this->item(73012, 'Sample Spring Course', 7302, 0, 1, '40.00', '40.00', '3.08'),
            ],
        ]];
        $this->wpdb->itemMeta = [
            73011 => [
                '_intersoccer_canonical_activity_type' => 'camp',
                'Sites InterSoccer' => 'Example Park',
                'City' => 'Sampletown',
            ],
            73012 => [
                '_intersoccer_canonical_activity_type' => 'course',
                'Sites InterSoccer' => 'Example Hall',
                'City' => 'Sampletown',
            ],
        ];
        $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        $sum = 0.0;
        $this->assertNotEmpty($digest['booking_lines']);
        foreach ($digest['booking_lines'] as $line) {
            $sum += (float) $line['amount_inc_vat'];
        }
        $this->assertSame($this->cents($digest['daily']['net_inc_vat']), $this->cents($sum));
        $this->assertSame('150.78', $this->cents($sum));

        $html = $service->renderHtml($digest);
        $this->assertSame(0, preg_match('/ex[-\s]?vat|excl|net of vat/i', $html));
        $this->assertStringNotContainsString('>100.00<', $html);
        $this->assertStringNotContainsString('>40.00<', $html);
        $this->assertStringContainsString('<strong>150.78 CHF</strong> incl. VAT', $html);
        $bookings = $this->htmlSection($html, '<h3>Bookings</h3>', '<h3>Regions</h3>');
        $this->assertStringContainsString('>107.70<', $bookings);
        $this->assertStringContainsString('>43.08<', $bookings);
        $this->assertStringContainsString('Example Park', $bookings);
        $this->assertStringContainsString('Example Hall', $bookings);
        $this->assertStringContainsString('Sampletown', $bookings);
        $this->assertStringContainsString('Sample Autumn Camp', $bookings);
        $this->assertStringContainsString('Sample Spring Course', $bookings);

        $sample = $this->invokeSampleDigest($service);
        $sampleSum = 0.0;
        foreach ($sample['booking_lines'] as $line) {
            $sampleSum += (float) $line['amount_inc_vat'];
        }
        $this->assertSame($this->cents($sample['daily']['net_inc_vat']), $this->cents($sampleSum));
        $sampleHtml = $service->renderHtml($sample);
        $this->assertSame(0, preg_match('/ex[-\s]?vat|excl|net of vat/i', $sampleHtml));
        $this->assertStringNotContainsString('185.70', $sampleHtml);
        $this->assertStringNotContainsString('208.91', $sampleHtml);
    }

    public function test_booking_lines_flag_new_and_returning_without_identity(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $this->wpdb->orders = [
            [
                'id' => 8101,
                'post_date' => '2026-11-20 09:00:00',
                'date_paid' => (string) $this->unix('2026-11-20 09:00:00'),
                'items' => [
                    $this->item(81011, 'Earlier Sample Camp', 8101, 0, 1, '10.00', '10.00', '0.00'),
                ],
            ],
            [
                'id' => 8104,
                'post_date' => '2026-11-01 09:00:00',
                'date_paid' => (string) $this->unix('2026-11-01 09:00:00'),
                'items' => [
                    $this->item(81041, 'Earlier Guest Camp', 8104, 0, 1, '10.00', '10.00', '0.00'),
                ],
            ],
            [
                'id' => 8107,
                'status' => 'wc-failed',
                'post_date' => '2026-11-10 09:00:00',
                'date_paid' => (string) $this->unix('2026-11-10 09:00:00'),
                'items' => [
                    $this->item(81071, 'Failed Sample Camp', 8107, 0, 1, '10.00', '10.00', '0.00'),
                ],
            ],
            [
                'id' => 8109,
                'post_date' => '2026-11-29 09:00:00',
                'date_paid' => (string) $this->unix('2026-11-29 09:00:00'),
                'items' => [
                    $this->item(81091, 'Later Sample Camp', 8109, 0, 1, '10.00', '10.00', '0.00'),
                ],
            ],
            [
                'id' => 8110,
                'post_date' => '2026-11-28 09:00:00',
                'date_paid' => (string) $this->unix('2026-11-28 09:00:00'),
                'items' => [
                    $this->item(81101, 'Sample Autumn Camp', 8110, 0, 1, '10.00', '10.00', '0.00'),
                ],
            ],
            [
                'id' => 8102,
                'post_date' => '2026-11-28 10:00:00',
                'date_paid' => (string) $this->unix('2026-11-28 10:00:00'),
                'items' => [
                    $this->item(81021, 'Sample Autumn Camp', 8102, 0, 1, '10.00', '10.00', '0.00'),
                ],
            ],
            [
                'id' => 8103,
                'post_date' => '2026-11-28 11:00:00',
                'date_paid' => (string) $this->unix('2026-11-28 11:00:00'),
                'items' => [
                    $this->item(81031, 'Sample Spring Course', 8103, 0, 1, '10.00', '10.00', '0.00'),
                ],
            ],
            [
                'id' => 8105,
                'post_date' => '2026-11-28 12:00:00',
                'date_paid' => (string) $this->unix('2026-11-28 12:00:00'),
                'items' => [
                    $this->item(81051, 'Sample Guest Course', 8105, 0, 1, '10.00', '10.00', '0.00'),
                ],
            ],
            [
                'id' => 8106,
                'post_date' => '2026-11-28 13:00:00',
                'date_paid' => (string) $this->unix('2026-11-28 13:00:00'),
                'items' => [
                    $this->item(81061, 'Sample First Camp', 8106, 0, 1, '10.00', '10.00', '0.00'),
                ],
            ],
            [
                'id' => 8108,
                'post_date' => '2026-11-28 14:00:00',
                'date_paid' => (string) $this->unix('2026-11-28 14:00:00'),
                'items' => [
                    $this->item(81081, 'Sample Later Check Camp', 8108, 0, 1, '10.00', '10.00', '0.00'),
                ],
            ],
            [
                'id' => 8111,
                'post_date' => '2026-11-28 15:00:00',
                'date_paid' => (string) $this->unix('2026-11-28 15:00:00'),
                'items' => [
                    $this->item(81111, 'Sample Return Course', 8111, 0, 1, '10.00', '10.00', '0.00'),
                ],
            ],
        ];
        $this->wpdb->itemMeta = [
            81011 => ['_intersoccer_canonical_activity_type' => 'camp'],
            81041 => ['_intersoccer_canonical_activity_type' => 'camp'],
            81071 => ['_intersoccer_canonical_activity_type' => 'camp'],
            81091 => ['_intersoccer_canonical_activity_type' => 'camp'],
            81101 => [
                '_intersoccer_canonical_activity_type' => 'camp',
                'Sites InterSoccer' => 'Example Park',
                'City' => 'Sampletown',
                'Attendee Name' => 'Hidden Player',
            ],
            81021 => [
                '_intersoccer_canonical_activity_type' => 'camp',
                'Sites InterSoccer' => 'Example Park',
                'City' => 'Sampletown',
            ],
            81031 => ['_intersoccer_canonical_activity_type' => 'course'],
            81051 => ['_intersoccer_canonical_activity_type' => 'course'],
            81061 => ['_intersoccer_canonical_activity_type' => 'camp'],
            81081 => ['_intersoccer_canonical_activity_type' => 'camp'],
            81111 => ['_intersoccer_canonical_activity_type' => 'course'],
        ];
        \InterSoccerRRTestMeta::$data[8101]['_customer_user'] = '15';
        \InterSoccerRRTestMeta::$data[8101]['_billing_email'] = 'member@example.test';
        \InterSoccerRRTestMeta::$data[8102]['_customer_user'] = '15';
        \InterSoccerRRTestMeta::$data[8102]['_billing_email'] = 'member@example.test';
        \InterSoccerRRTestMeta::$data[8103]['_customer_user'] = '16';
        \InterSoccerRRTestMeta::$data[8103]['_billing_email'] = 'first@example.test';
        \InterSoccerRRTestMeta::$data[8104]['_customer_user'] = '0';
        \InterSoccerRRTestMeta::$data[8104]['_billing_email'] = 'Guest.Buyer@Example.Test';
        \InterSoccerRRTestMeta::$data[8105]['_customer_user'] = '0';
        \InterSoccerRRTestMeta::$data[8105]['_billing_email'] = 'guest.buyer@example.test';
        \InterSoccerRRTestMeta::$data[8106]['_customer_user'] = '17';
        \InterSoccerRRTestMeta::$data[8106]['_billing_email'] = 'failed-buyer@example.test';
        \InterSoccerRRTestMeta::$data[8107]['_customer_user'] = '17';
        \InterSoccerRRTestMeta::$data[8107]['_billing_email'] = 'failed-buyer@example.test';
        \InterSoccerRRTestMeta::$data[8108]['_customer_user'] = '18';
        \InterSoccerRRTestMeta::$data[8108]['_billing_email'] = 'later-buyer@example.test';
        \InterSoccerRRTestMeta::$data[8109]['_customer_user'] = '18';
        \InterSoccerRRTestMeta::$data[8109]['_billing_email'] = 'later-buyer@example.test';
        \InterSoccerRRTestMeta::$data[8110]['_customer_user'] = '19';
        \InterSoccerRRTestMeta::$data[8110]['_billing_email'] = 'same-day@example.test';
        \InterSoccerRRTestMeta::$data[8111]['_customer_user'] = '19';
        \InterSoccerRRTestMeta::$data[8111]['_billing_email'] = 'same-day@example.test';

        $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        $flags = [];
        foreach ($digest['booking_lines'] as $line) {
            $this->assertSame(
                ['product', 'paid_at', 'venue', 'city', 'amount_inc_vat', 'customer', 'permalink'],
                array_keys($line)
            );
            $flags[$line['paid_at'] . '|' . $line['product']] = $line['customer'];
        }
        $this->assertSame('New', $flags['2026-11-28 09:00|Sample Autumn Camp']);
        $this->assertSame('Returning', $flags['2026-11-28 10:00|Sample Autumn Camp']);
        $this->assertSame('New', $flags['2026-11-28 11:00|Sample Spring Course']);
        $this->assertSame('Returning', $flags['2026-11-28 12:00|Sample Guest Course']);
        $this->assertSame('New', $flags['2026-11-28 13:00|Sample First Camp']);
        $this->assertSame('New', $flags['2026-11-28 14:00|Sample Later Check Camp']);
        $this->assertSame('Returning', $flags['2026-11-28 15:00|Sample Return Course']);

        $customerQueries = [];
        $historyQueries = [];
        foreach ($this->wpdb->queries as $query) {
            if (strpos($query, '_customer_user') !== false && strpos($query, 'post_id IN') !== false && strpos($query, "post_type = 'shop_order'") === false) {
                $customerQueries[] = $query;
            }
            if (strpos($query, '_billing_email') !== false && strpos($query, "post_type = 'shop_order'") !== false) {
                $historyQueries[] = $query;
            }
        }
        $this->assertCount(1, $customerQueries);
        $this->assertCount(1, $historyQueries);
        $this->assertStringContainsString('8110', $customerQueries[0]);
        $this->assertStringContainsString('8105', $customerQueries[0]);
        $this->assertStringNotContainsString('post_id = ', $customerQueries[0]);
        $this->assertStringContainsString("'wc-processing'", $historyQueries[0]);
        $this->assertStringContainsString("'wc-completed'", $historyQueries[0]);
        $this->assertStringNotContainsString("'wc-failed'", $historyQueries[0]);
        $this->assertStringNotContainsString("'wc-on-hold'", $historyQueries[0]);
        $this->assertStringNotContainsString('LOWER(', $historyQueries[0]);
        $this->assertFalse(stripos($historyQueries[0], 'INSERT') !== false);
        $this->assertFalse(stripos($historyQueries[0], 'UPDATE') !== false);
        $this->assertFalse(stripos($historyQueries[0], 'DELETE') !== false);
        $this->assertStringNotContainsString('intersoccer_url_coupon_allowlist', $historyQueries[0]);

        $html = $service->renderHtml($digest);
        $bookings = $this->htmlSection($html, '<h3>Bookings</h3>', '<h3>Regions</h3>');
        foreach (['8101', '8102', '8103', '8104', '8105', '8106', '8107', '8108', '8109', '8110', '8111'] as $orderId) {
            $this->assertStringNotContainsString('>' . $orderId . '<', $bookings);
        }
        $this->assertStringNotContainsString('Hidden Player', $html);
        $this->assertStringNotContainsString('member@example.test', $html);
        $this->assertStringNotContainsString('guest.buyer@example.test', $html);
        $this->assertStringNotContainsString('Guest.Buyer@Example.Test', $html);
        $this->assertStringNotContainsString('first@example.test', $html);
        $this->assertStringNotContainsString('failed-buyer@example.test', $html);
        $this->assertStringNotContainsString('later-buyer@example.test', $html);
        $this->assertStringNotContainsString('same-day@example.test', $html);
        $this->assertNoAddressesLogged();
        $logged = (string) json_encode($this->logger->entries);
        $this->assertStringNotContainsString('15', $logged);
    }

    public function test_booking_line_coupon_links_follow_the_setting(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $rendered = $service->renderHtml([
            'report_date' => '2026-11-10',
            'daily' => ['order_count' => 2, 'net_inc_vat' => 30.0, 'regions' => [], 'products' => [], 'seasons' => [], 'season_types' => [], 'types' => []],
            'campaign' => ['order_count' => 2, 'net_inc_vat' => 30.0, 'regions' => [], 'products' => [], 'seasons' => [], 'season_types' => [], 'types' => []],
            'campaign_available' => true,
            'campaign_started' => true,
            'coupon_code' => 'SAMPLE-CODE',
            'booking_lines' => [
                [
                    'product' => 'Sample <Autumn> Camp',
                    'paid_at' => '2026-11-10 09:15',
                    'venue' => 'Example Park',
                    'city' => 'Sampletown',
                    'amount_inc_vat' => 10.0,
                    'customer' => 'New',
                    'permalink' => 'https://example.test/sample-autumn-camp/',
                ],
                [
                    'product' => 'Sample Spring Course',
                    'paid_at' => '2026-11-10 11:40',
                    'venue' => 'Example Hall',
                    'city' => 'Sampletown',
                    'amount_inc_vat' => 20.0,
                    'customer' => 'Returning',
                    'permalink' => 'https://example.test/sample-spring-course/?week=1&day=2',
                ],
            ],
        ]);
        $bookings = $this->htmlSection($rendered, '<h3>Bookings</h3>', '<h3>Regions</h3>');
        $this->assertStringContainsString(
            'href="https://example.test/sample-autumn-camp/?coupon=sample-code"',
            $bookings
        );
        $this->assertStringContainsString(
            'href="https://example.test/sample-spring-course/?week=1&day=2&coupon=sample-code"',
            $bookings
        );
        $this->assertStringContainsString('Sample &lt;Autumn&gt; Camp', $bookings);
        $this->assertStringNotContainsString('SAMPLE-CODE', $bookings);

        foreach (['', 'bad code', 'bad!code', str_repeat('a', 33)] as $invalid) {
            $plain = $service->renderHtml([
                'report_date' => '2026-11-10',
                'daily' => ['order_count' => 1, 'net_inc_vat' => 10.0],
                'campaign_available' => false,
                'coupon_code' => $invalid,
                'booking_lines' => [[
                    'product' => 'Sample Autumn Camp',
                    'paid_at' => '2026-11-10 09:15',
                    'venue' => 'Example Park',
                    'city' => 'Sampletown',
                    'amount_inc_vat' => 10.0,
                    'customer' => 'New',
                    'permalink' => 'https://example.test/sample-autumn-camp/',
                ]],
            ]);
            $section = $this->htmlSection($plain, '<h3>Bookings</h3>', '<h3>Regions</h3>');
            $this->assertStringNotContainsString('coupon=', $section);
            $this->assertStringContainsString('href="https://example.test/sample-autumn-camp/"', $section);
        }

        $settings = $GLOBALS['intersoccer_test_option_store'][DailyBfSalesEmail::OPTION_SETTINGS];
        $settings['coupon_code'] = 'SAMPLE-CODE';
        $GLOBALS['intersoccer_test_option_store'][DailyBfSalesEmail::OPTION_SETTINGS] = $settings;
        $GLOBALS['intersoccer_rr_bf_permalinks'] = [
            7401 => 'https://example.test/sample-autumn-camp/',
            7402 => 'https://example.test/sample-spring-course/?week=1',
        ];
        $this->wpdb->orders = [[
            'id' => 7400,
            'post_date' => '2026-11-28 10:00:00',
            'date_paid' => (string) $this->unix('2026-11-28 10:00:00'),
            'items' => [
                $this->item(74001, 'Sample Autumn Camp', 7401, 0, 1, '10.00', '10.00', '0.00'),
                $this->item(74002, 'Sample Spring Course', 7402, 0, 1, '20.00', '20.00', '0.00'),
            ],
        ]];
        $this->wpdb->itemMeta = [
            74001 => ['_intersoccer_canonical_activity_type' => 'camp'],
            74002 => ['_intersoccer_canonical_activity_type' => 'course'],
        ];
        $built = $service->renderHtml($service->buildDigest($this->zurich('2026-11-29 08:00:00')));
        $builtLines = $this->htmlSection($built, '<h3>Bookings</h3>', '<h3>Regions</h3>');
        $this->assertStringContainsString('https://example.test/sample-autumn-camp/?coupon=sample-code', $builtLines);
        $this->assertStringContainsString('https://example.test/sample-spring-course/?week=1&coupon=sample-code', $builtLines);
        $this->assertArrayNotHasKey('intersoccer_url_coupon_allowlist', $GLOBALS['intersoccer_test_option_store']);
        foreach ($this->wpdb->queries as $query) {
            $this->assertStringNotContainsString('intersoccer_url_coupon_allowlist', $query);
        }
    }

    public function test_sample_workbook_is_attached_and_removed_after_send(): void {
        $service = $this->wooService();
        $result = $service->sendSample('ops@example.com');
        $this->assertTrue($result['ok']);
        $this->assertCount(1, $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $mail = $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0];
        $this->assertCount(1, $mail['attachments']);
        $path = (string) $mail['attachments'][0];
        $this->assertSame('intersoccer-bf-sales-2026-11-10.xlsx', basename($path));
        $this->assertFileDoesNotExist($path);
        $this->assertDirectoryDoesNotExist(dirname($path));

        $spreadsheet = $this->loadWorkbookCopy($mail);
        $this->assertSame(['Booking Summary', '2026'], $spreadsheet->getSheetNames());
        $summary = $spreadsheet->getSheetByName('Booking Summary');
        $orders = $spreadsheet->getSheetByName('2026');
        $this->assertNotNull($summary);
        $this->assertNotNull($orders);
        $this->assertContains('A2:F2', array_values($summary->getMergeCells()));
        $this->assertSame('', (string) $summary->getCell('A1')->getValue());
        $this->assertSame('Black Friday Sales 2026', (string) $summary->getCell('A2')->getValue());
        $this->assertSame('Courses/Camps', (string) $summary->getCell('A3')->getValue());
        $this->assertSame('Number of bookings', (string) $summary->getCell('B3')->getValue());
        $this->assertSame('Sales Numbers', (string) $summary->getCell('C3')->getValue());
        $this->assertSame('SAMPLE-CODE Usage', (string) $summary->getCell('D3')->getValue());
        $this->assertSame('% of Bookings', (string) $summary->getCell('E3')->getValue());
        $this->assertSame('% of Sales', (string) $summary->getCell('F3')->getValue());
        $this->assertSame(42.0, $summary->getRowDimension(3)->getRowHeight());

        $money = '"CHF"\\ #,##0.00';
        $column = $this->columnA($summary);
        $this->assertNotContains('Unknown', $column);
        $this->assertNotContains('Summer Tournaments', $column);
        $geneva = $this->rowIndex($column, 'Geneva/Versoix');
        $genevaTotal = $this->rowIndex($column, 'Total', $geneva + 1);
        $vaud = $this->rowIndex($column, 'Vaud', $genevaTotal + 1);
        $vaudTotal = $this->rowIndex($column, 'Total', $vaud + 1);
        $this->assertGreaterThan($genevaTotal, $vaud);
        $autumn = $this->rowIndex($column, 'Autumn Courses', $geneva + 1);
        $winterCourses = $this->rowIndex($column, 'Winter Courses', $autumn + 1);
        $winter = $this->rowIndex($column, 'Winter Camps', $winterCourses + 1);
        $spring = $this->rowIndex($column, 'Spring Courses', $winter + 1);
        $easter = $this->rowIndex($column, 'Easter Camps', $spring + 1);
        $this->assertLessThan($genevaTotal, $easter);
        $genevaLabels = [];
        for ($cursor = $geneva + 1; $cursor < $genevaTotal; $cursor++) {
            $genevaLabels[] = $column[$cursor];
        }
        $this->assertNotContains('Summer Camps', $genevaLabels);
        $summer = $this->rowIndex($column, 'Summer Camps', $vaud + 1);
        $this->assertLessThan($vaudTotal, $summer);
        $this->assertNumericCell($summary, 'B' . $winterCourses, 0, '0');
        $this->assertNumericCell($summary, 'B' . $spring, 0, '0');
        $this->assertNumericCell($summary, 'B' . $easter, 0, '0');
        $this->assertNumericCell($summary, 'B' . $summer, 3, '0');
        $this->assertNumericCell($summary, 'B' . $winter, 5, '0');
        $this->assertNumericCell($summary, 'C' . $winter, 300, $money);
        $this->assertNumericCell($summary, 'D' . $winter, 5, '0');
        $this->assertSame('=IF(B$' . $genevaTotal . '=0,0,B' . $winter . '/B$' . $genevaTotal . ')', (string) $summary->getCell('E' . $winter)->getValue());
        $this->assertCalculated($summary, 'E' . $winter, 5 / 7, '0.00%');
        $this->assertCalculated($summary, 'F' . $winter, 300 / 380, '0.00%');
        $this->assertSame('=SUM(B' . ($geneva + 1) . ':B' . ($genevaTotal - 1) . ')', (string) $summary->getCell('B' . $genevaTotal)->getValue());
        $this->assertCalculated($summary, 'B' . $genevaTotal, 7, '0');
        $this->assertCalculated($summary, 'C' . $genevaTotal, 380, $money);
        $productsLabel = 'Total Products Sold (Courses/Camps/Tournaments)';
        $this->assertSame('=IF(B$' . $this->rowIndex($column, $productsLabel) . '=0,0,B' . $genevaTotal . '/B$' . $this->rowIndex($column, $productsLabel) . ')', (string) $summary->getCell('E' . $genevaTotal)->getValue());
        $products = $this->rowIndex($column, $productsLabel);
        $this->assertCalculated($summary, 'E' . $genevaTotal, 7 / 30, '0.00%');
        $this->assertCalculated($summary, 'F' . $genevaTotal, 380 / 1584, '0.00%');
        $vaudLabels = [];
        for ($cursor = $vaud + 1; $cursor < $vaudTotal; $cursor++) {
            $vaudLabels[] = $column[$cursor];
        }
        $this->assertNotContains('Winter Camps', $vaudLabels);
        $this->assertNotContains('Tournaments', $vaudLabels);

        $french = $this->rowIndex($column, 'French-speaking regions');
        $german = $this->rowIndex($column, 'German-speaking regions', $french + 1);
        $baselTotal = $this->rowIndex($column, 'Total', $this->rowIndex($column, 'Basel') + 1);
        $zugTotal = $this->rowIndex($column, 'Total', $this->rowIndex($column, 'Zug/Cham') + 1);
        $zurichTotal = $this->rowIndex($column, 'Total', $this->rowIndex($column, 'Zurich') + 1);
        $this->assertSame('=B' . $genevaTotal . '+B' . $vaudTotal, (string) $summary->getCell('B' . $french)->getValue());
        $this->assertSame('=B' . $baselTotal . '+B' . $zugTotal . '+B' . $zurichTotal, (string) $summary->getCell('B' . $german)->getValue());
        $this->assertCalculated($summary, 'B' . $french, 12, '0');
        $this->assertCalculated($summary, 'C' . $french, 730, $money);
        $this->assertCalculated($summary, 'B' . $german, 18, '0');
        $this->assertCalculated($summary, 'C' . $german, 854, $money);
        $this->assertCalculated($summary, 'E' . $french, 12 / 30, '0.00%');

        $this->assertCalculated($summary, 'B' . $products, 30, '0');
        $this->assertCalculated($summary, 'C' . $products, 1584, $money);
        $this->assertSame('-', (string) $summary->getCell('E' . $products)->getValue());
        $this->assertSame('-', (string) $summary->getCell('F' . $products)->getValue());
        $birthday = $this->rowIndex($column, 'Birthday Parties', $products + 1);
        $this->assertNumericCell($summary, 'B' . $birthday, 1, '0');
        $this->assertSame('s', $summary->getCell('C' . $birthday)->getDataType());
        $this->assertSame('-', (string) $summary->getCell('C' . $birthday)->getValue());
        $this->assertSame('s', $summary->getCell('E' . $birthday)->getDataType());
        $this->assertSame('-', (string) $summary->getCell('E' . $birthday)->getValue());
        $this->assertSame('s', $summary->getCell('F' . $birthday)->getDataType());
        $this->assertSame('-', (string) $summary->getCell('F' . $birthday)->getValue());
        $this->assertNotContains('TOTAL Summer Tournaments', $column);
        $tournaments = $this->rowIndex($column, 'TOTAL Tournaments');
        $zug = $this->rowIndex($column, 'Zug/Cham');
        $zugTournament = $this->rowIndex($column, 'Tournaments', $zug + 1);
        $this->assertLessThan($zugTotal, $zugTournament);
        $this->assertSame('Tournaments', $column[$zugTournament]);
        $this->assertSame('=SUM(B' . $zugTournament . ')', (string) $summary->getCell('B' . $tournaments)->getValue());
        $this->assertCalculated($summary, 'B' . $tournaments, 2, '0');
        $this->assertCalculated($summary, 'C' . $tournaments, 96, $money);
        $this->assertSame('=IF(B$' . $products . '=0,0,B' . $tournaments . '/B$' . $products . ')', (string) $summary->getCell('E' . $tournaments)->getValue());
        $this->assertNotContains('Total orders (Courses/Camps)', $column);
        $orderTotal = $this->rowIndex($column, 'Total orders (Courses/Camps/Tournaments)');
        $this->assertNumericCell($summary, 'B' . $orderTotal, 9, '0');
        $this->assertSame('=C' . $products, (string) $summary->getCell('C' . $orderTotal)->getValue());
        $this->assertCalculated($summary, 'C' . $orderTotal, 1584, $money);
        $this->assertNumericCell($summary, 'D' . $orderTotal, 1, '0');
        $this->assertSame('s', $summary->getCell('E' . $orderTotal)->getDataType());
        $this->assertSame('-', (string) $summary->getCell('E' . $orderTotal)->getValue());
        $this->assertSame('s', $summary->getCell('F' . $orderTotal)->getDataType());
        $this->assertSame('-', (string) $summary->getCell('F' . $orderTotal)->getValue());
        $returning = $this->rowIndex($column, 'RETURNING CUSTOMERS');
        $newCustomers = $this->rowIndex($column, 'NEW CUSTOMERS');
        $this->assertNumericCell($summary, 'B' . $returning, 4, '0');
        $this->assertNumericCell($summary, 'C' . $returning, 890, $money);
        $this->assertSame('-', (string) $summary->getCell('D' . $returning)->getValue());
        $this->assertSame('=IF(B$' . $orderTotal . '=0,0,B' . $returning . '/B$' . $orderTotal . ')', (string) $summary->getCell('E' . $returning)->getValue());
        $this->assertCalculated($summary, 'E' . $returning, 4 / 9, '0.00%');
        $this->assertCalculated($summary, 'F' . $returning, 890 / 1584, '0.00%');
        $this->assertNumericCell($summary, 'B' . $newCustomers, 5, '0');
        $this->assertNumericCell($summary, 'C' . $newCustomers, 694, $money);
        $this->assertCalculated($summary, 'E' . $newCustomers, 5 / 9, '0.00%');
        $this->assertCalculated($summary, 'F' . $newCustomers, 694 / 1584, '0.00%');
        $this->assertSame(27.75, $summary->getRowDimension($products)->getRowHeight());
        $this->assertSame(27.75, $summary->getRowDimension($orderTotal)->getRowHeight());
        $this->assertSame(27.75, $summary->getRowDimension($returning)->getRowHeight());
        $this->assertSame(13.5, $summary->getRowDimension($newCustomers)->getRowHeight());
        $this->assertSame(13.5, $summary->getDefaultRowDimension()->getRowHeight());
        $this->assertEqualsWithDelta(20.75, $summary->getColumnDimension('A')->getWidth(), 0.001);
        $this->assertEqualsWithDelta(13.38, $summary->getColumnDimension('B')->getWidth(), 0.001);
        $this->assertEqualsWithDelta(16.25, $summary->getColumnDimension('C')->getWidth(), 0.001);
        $this->assertEqualsWithDelta(17.63, $summary->getColumnDimension('D')->getWidth(), 0.001);
        $this->assertEqualsWithDelta(15.63, $summary->getColumnDimension('E')->getWidth(), 0.001);
        $this->assertEqualsWithDelta(11.88, $summary->getColumnDimension('F')->getWidth(), 0.001);
        $this->assertSummaryStyle($summary, 'A3', 'FFF4CCCC');
        $this->assertSummaryStyle($summary, 'A' . $geneva, 'FFF4CCCC');
        $this->assertSummaryStyle($summary, 'F' . $geneva, 'FFF4CCCC');
        $this->assertSummaryStyle($summary, 'A' . $autumn, 'FFB8CCE4');
        $this->assertSummaryStyle($summary, 'B' . $autumn, '');
        $this->assertSummaryStyle($summary, 'A' . $genevaTotal, 'FFB8CCE4');
        $this->assertSummaryStyle($summary, 'F' . $genevaTotal, 'FFB8CCE4');
        $this->assertSummaryStyle($summary, 'A' . $tournaments, 'FFB8CCE4');
        $this->assertSummaryStyle($summary, 'A' . $newCustomers, 'FFF4CCCC');
        $this->assertSummaryStyle($summary, 'A' . $french, 'FFB8CCE4');
        $this->assertSummaryStyle($summary, 'B' . $french, '');
        $this->assertSummaryStyle($summary, 'F' . $french, '');
        $this->assertSummaryStyle($summary, 'A' . $german, 'FFB8CCE4');
        $this->assertSummaryStyle($summary, 'B' . $german, '');
        $this->assertSame('FFD5A6BD', $summary->getStyle('A2')->getFill()->getStartColor()->getARGB());

        $this->assertSame(910001, (int) $orders->getCell('B2')->getValue());
        $this->assertSame('n', $orders->getCell('B2')->getDataType());
        $this->assertSame('CHF300.00', (string) $orders->getCell('C2')->getValue());
        $this->assertSame('s', $orders->getCell('C2')->getDataType());
        $this->assertNumericCell($orders, 'J2', 300, '#,##0.00');
        $this->assertSame('n', $orders->getCell('A2')->getDataType());
        $this->assertSame('dd/mm/yyyy hh:mm', $orders->getStyle('A2')->getNumberFormat()->getFormatCode());
        $this->assertSame('completed', (string) $orders->getCell('D2')->getValue());
        $this->assertSame('Sample Parent A', (string) $orders->getCell('E2')->getValue());
        $this->assertSame('returning', (string) $orders->getCell('F2')->getValue());
        $this->assertSame('5× Sample Camp A', (string) $orders->getCell('G2')->getValue());
        $this->assertNumericCell($orders, 'H2', 5, '0');
        $this->assertSame('sample-code', (string) $orders->getCell('I2')->getValue());
        $this->assertSame('Organic: Google', (string) $orders->getCell('K2')->getValue());
        $this->assertSame('fr', (string) $orders->getCell('L2')->getValue());
        $this->assertSame('CHF', (string) $orders->getCell('M2')->getValue());
        $this->assertSame('Sample Parent B', (string) $orders->getCell('E3')->getValue());
        $this->assertSame('new', (string) $orders->getCell('F3')->getValue());
        $this->assertSame('', (string) $orders->getCell('K3')->getValue());
        $this->assertSame('N. Revenue (formatted)', (string) $orders->getCell('C1')->getValue());
        $this->assertSame('Currency', (string) $orders->getCell('M1')->getValue());
        $this->assertSame('Town/Venue', (string) $orders->getCell('N1')->getValue());
        $this->assertSame('', (string) $orders->getCell('O1')->getValue());
        $this->assertSame('s', $orders->getCell('N2')->getDataType());
        $this->assertSame('Sampletown - Example Park', (string) $orders->getCell('N2')->getValue());
        $this->assertSame('Sampletown - Example Park', (string) $orders->getCell('N3')->getValue());
        $this->assertTrue($orders->getStyle('A1')->getFont()->getBold());
        $this->assertTrue($orders->getStyle('N1')->getFont()->getBold());
        $this->assertFalse($orders->getStyle('A2')->getFont()->getBold());
        $this->assertFalse($orders->getStyle('O1')->getFont()->getBold());
        $this->assertEqualsWithDelta(28, $orders->getColumnDimension('N')->getWidth(), 0.001);
        $orderWidths = [
            'A' => 20,
            'B' => 14,
            'C' => 14,
            'D' => 14,
            'E' => 20,
            'F' => 16,
            'G' => 36,
            'H' => 14,
            'I' => 18,
            'J' => 14,
            'K' => 22,
            'L' => 12,
            'M' => 12,
        ];
        foreach ($orderWidths as $column => $width) {
            $this->assertEqualsWithDelta($width, $orders->getColumnDimension($column)->getWidth(), 0.001);
        }

        $blob = $this->sheetTextBlob($summary) . $this->sheetTextBlob($orders);
        $this->assertStringNotContainsString('@', $blob);
        $this->assertStringNotContainsString('ex VAT', $blob);
        $this->assertStringNotContainsString('#DIV/0!', $blob);
        $spreadsheet->disconnectWorksheets();
    }

    public function test_workbook_year_is_derived_and_an_empty_digest_does_not_divide_by_zero(): void {
        $service = $this->wooService();
        $path = sys_get_temp_dir() . '/rr-bf-empty-' . uniqid('', true) . '.xlsx';
        $method = new \ReflectionMethod(DailyBfSalesEmail::class, 'writeWorkbook');
        $method->setAccessible(true);
        $method->invoke($service, [
            'report_date' => '2026-12-31',
            'campaign_start' => '2031-04-01',
            'coupon_code' => '',
        ], $path);
        $this->assertFileExists($path);
        $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
        $summary = $spreadsheet->getSheet(0);
        $this->assertSame('2031', $spreadsheet->getSheet(1)->getTitle());
        $this->assertSame('Black Friday Sales 2031', (string) $summary->getCell('A2')->getValue());
        $this->assertSame('Coupon Usage', (string) $summary->getCell('D3')->getValue());
        $column = $this->columnA($summary);
        $geneva = $this->rowIndex($column, 'Geneva/Versoix');
        $genevaTotal = $this->rowIndex($column, 'Total', $geneva + 1);
        $this->assertSame('Winter Courses', $column[$geneva + 1]);
        $this->assertSame('Spring Courses', $column[$geneva + 2]);
        $this->assertSame('Easter Camps', $column[$geneva + 3]);
        $this->assertSame($geneva + 4, $genevaTotal);
        $this->assertNotContains('Autumn Courses', $column);
        $this->assertNotContains('Summer Camps', $column);
        $this->assertNotContains('Winter Camps', $column);
        $this->assertNotContains('Tournaments', $column);
        $this->assertCalculated($summary, 'B' . $genevaTotal, 0, '0');
        $this->assertSame('=IF(B$' . $genevaTotal . '=0,0,B' . ($geneva + 1) . '/B$' . $genevaTotal . ')', (string) $summary->getCell('E' . ($geneva + 1))->getValue());
        $this->assertCalculated($summary, 'E' . ($geneva + 1), 0, '0.00%');
        $this->assertCalculated($summary, 'E' . $genevaTotal, 0, '0.00%');
        $this->assertCalculated($summary, 'F' . $genevaTotal, 0, '0.00%');
        $birthday = $this->rowIndex($column, 'Birthday Parties');
        $this->assertSame('-', (string) $summary->getCell('C' . $birthday)->getValue());
        $this->assertSame('s', $summary->getCell('E' . $birthday)->getDataType());
        $this->assertSame('-', (string) $summary->getCell('E' . $birthday)->getValue());
        $this->assertSame('s', $summary->getCell('F' . $birthday)->getDataType());
        $this->assertSame('-', (string) $summary->getCell('F' . $birthday)->getValue());
        $this->assertNumericCell($summary, 'B' . $this->rowIndex($column, 'NEW CUSTOMERS'), 0, '0');
        $this->assertCalculated($summary, 'E' . $this->rowIndex($column, 'RETURNING CUSTOMERS'), 0, '0.00%');
        $blob = $this->sheetTextBlob($summary) . $this->sheetTextBlob($spreadsheet->getSheet(1));
        $this->assertStringNotContainsString('#DIV/0!', $blob);
        $this->assertStringNotContainsString('2026', (string) $summary->getCell('A2')->getValue());
        $spreadsheet->disconnectWorksheets();
        unlink($path);

        $reportPath = sys_get_temp_dir() . '/rr-bf-year-' . uniqid('', true) . '.xlsx';
        $method->invoke($service, [
            'report_date' => '2024-02-03',
        ], $reportPath);
        $yearBook = \PhpOffice\PhpSpreadsheet\IOFactory::load($reportPath);
        $this->assertSame('Black Friday Sales 2024', (string) $yearBook->getSheet(0)->getCell('A2')->getValue());
        $this->assertSame('2024', $yearBook->getSheet(1)->getTitle());
        $yearBook->disconnectWorksheets();
        unlink($reportPath);
    }

    public function test_live_order_row_uses_billing_names_and_keeps_incl_vat_amounts_distinct(): void {
        $service = $this->wooService();
        global $intersoccer_test_wc_get_order_callback;
        $GLOBALS['intersoccer_test_wc_get_order_call_count'] = 0;
        $intersoccer_test_wc_get_order_callback = static function ($orderId) {
            $orderId = (int) $orderId;
            return new class($orderId) {
                /** @var int */
                private $id;

                public function __construct($id) {
                    $this->id = (int) $id;
                }

                public function get_order_number() {
                    return (string) $this->id;
                }

                public function get_status() {
                    return 'completed';
                }

                public function get_currency() {
                    return 'CHF';
                }

                public function is_returning_customer() {
                    return $this->id === 42;
                }

                public function get_billing_first_name() {
                    if ($this->id === 42) {
                        return '  Sample ';
                    }
                    return '   ';
                }

                public function get_billing_last_name() {
                    if ($this->id === 42) {
                        return ' Parent A  ';
                    }
                    return '  ';
                }

                public function get_meta($key, $single = true) {
                    return '';
                }
            };
        };
        $build = new \ReflectionMethod(DailyBfSalesEmail::class, 'workbookFromReport');
        $build->setAccessible(true);
        $book = $build->invoke($service, [
            'data' => [
                [
                    'order_id' => 42,
                    'line_quantity' => 2,
                    'product_type' => 'Camp',
                    'order_item_name' => 'Sample Camp',
                    'net_ex_vat' => 8,
                    'final_price_raw' => 10,
                    'line_tax_amount' => 0.77,
                    'reimbursement_raw' => 2,
                    'discount_codes' => 'sample-code',
                    'date_paid_gmt' => (string) $this->unix('2026-11-10 10:00:00'),
                    'order_date_local' => '2026-11-10 11:00:00',
                    'booker_email' => 'hidden@example.test',
                    'attendee_name' => 'Hidden Child',
                    'line_meta' => [
                        'Season' => 'Winter',
                        '_intersoccer_canonical_canton' => 'geneva',
                    ],
                ],
                [
                    'order_id' => 42,
                    'line_quantity' => 3,
                    'product_type' => 'Camp',
                    'order_item_name' => 'Sample Camp Extra',
                    'net_ex_vat' => 3,
                    'final_price_raw' => 3,
                    'line_tax_amount' => 0,
                    'reimbursement_raw' => 0,
                    'discount_codes' => 'sample-code',
                    'date_paid_gmt' => (string) $this->unix('2026-11-10 10:00:00'),
                    'order_date_local' => '2026-11-10 11:00:00',
                    'line_meta' => [
                        'Season' => 'Winter',
                        '_intersoccer_canonical_canton' => 'geneva',
                    ],
                ],
                [
                    'order_id' => 43,
                    'line_quantity' => 1,
                    'product_type' => 'Course',
                    'order_item_name' => 'Sample Course',
                    'net_ex_vat' => 4,
                    'final_price_raw' => 4,
                    'line_tax_amount' => 0,
                    'reimbursement_raw' => 0,
                    'discount_codes' => '',
                    'date_paid_gmt' => (string) $this->unix('2026-11-10 12:00:00'),
                    'order_date_local' => '2026-11-10 13:00:00',
                    'line_meta' => [
                        'Season' => 'Spring',
                        '_intersoccer_canonical_canton' => 'zurich',
                    ],
                ],
            ],
        ], '2026-11-10', '2030-01-01', 'sample-code');
        $this->assertSame(2, (int) $GLOBALS['intersoccer_test_wc_get_order_call_count']);
        $path = sys_get_temp_dir() . '/rr-bf-live-' . uniqid('', true) . '.xlsx';
        $write = new \ReflectionMethod(DailyBfSalesEmail::class, 'writeWorkbook');
        $write->setAccessible(true);
        $write->invoke($service, [
            'report_date' => '2026-11-10',
            'campaign_start' => '2030-01-01',
            'workbook' => $book,
        ], $path);
        $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
        $summary = $spreadsheet->getSheetByName('Booking Summary');
        $orders = $spreadsheet->getSheetByName('2030');
        $this->assertSame('Black Friday Sales 2030', (string) $summary->getCell('A2')->getValue());
        $this->assertSame(42, (int) $orders->getCell('B2')->getValue());
        $this->assertSame('n', $orders->getCell('B2')->getDataType());
        $this->assertSame('Sample Parent A', (string) $orders->getCell('E2')->getValue());
        $this->assertSame('completed', (string) $orders->getCell('D2')->getValue());
        $this->assertSame('returning', (string) $orders->getCell('F2')->getValue());
        $this->assertSame(43, (int) $orders->getCell('B3')->getValue());
        $this->assertSame('', (string) $orders->getCell('E3')->getValue());
        $this->assertSame('new', (string) $orders->getCell('F3')->getValue());
        $this->assertSame('2× Sample Camp, 3× Sample Camp Extra', (string) $orders->getCell('G2')->getValue());
        $this->assertNumericCell($orders, 'H2', 5, '0');
        $this->assertSame('CHF13.77', (string) $orders->getCell('C2')->getValue());
        $this->assertNumericCell($orders, 'J2', 11.62, '#,##0.00');
        $this->assertSame('n', $orders->getCell('A2')->getDataType());
        $liveHeaders = [
            'A' => 'Date',
            'B' => 'Order #',
            'C' => 'N. Revenue (formatted)',
            'D' => 'Status',
            'E' => 'Customer',
            'F' => 'Customer type',
            'G' => 'Product(s)',
            'H' => 'Items sold',
            'I' => 'Coupon(s)',
            'J' => 'Net Sales',
            'K' => 'Attribution',
            'L' => 'Language',
            'M' => 'Currency',
            'N' => 'Town/Venue',
        ];
        foreach ($liveHeaders as $column => $header) {
            $this->assertSame($header, (string) $orders->getCell($column . '1')->getValue());
        }
        $this->assertSame('', (string) $orders->getCell('O1')->getValue());
        $this->assertSame('Unknown', (string) $orders->getCell('N2')->getValue());
        $this->assertSame('Unknown', (string) $orders->getCell('N3')->getValue());
        $this->assertSame('s', $orders->getCell('N2')->getDataType());
        $this->assertTrue($orders->getStyle('N1')->getFont()->getBold());
        $this->assertEqualsWithDelta(28, $orders->getColumnDimension('N')->getWidth(), 0.001);
        $column = $this->columnA($summary);
        $winter = $this->rowIndex($column, 'Winter Camps');
        $this->assertNumericCell($summary, 'B' . $winter, 5, '0');
        $this->assertNumericCell($summary, 'D' . $winter, 5, '0');
        $this->assertSame('Total Products Sold (Courses/Camps)', $column[$this->rowIndex($column, 'Total Products Sold (Courses/Camps)')]);
        $orderTotal = $this->rowIndex($column, 'Total orders (Courses/Camps)');
        $this->assertNumericCell($summary, 'B' . $orderTotal, 2, '0');
        $this->assertCalculated($summary, 'C' . $orderTotal, 15.62, '"CHF"\\ #,##0.00');
        $this->assertNumericCell($summary, 'D' . $orderTotal, 1, '0');
        $this->assertSame('-', (string) $summary->getCell('E' . $orderTotal)->getValue());
        $this->assertSame('-', (string) $summary->getCell('F' . $orderTotal)->getValue());
        $blob = $this->sheetTextBlob($summary) . $this->sheetTextBlob($orders);
        $this->assertStringNotContainsString('hidden@example.test', $blob);
        $this->assertStringNotContainsString('Hidden Child', $blob);
        $this->assertStringNotContainsString('@', $blob);
        $logged = (string) json_encode($this->logger->entries);
        $this->assertStringNotContainsString('Sample Parent', $logged);
        $spreadsheet->disconnectWorksheets();
        unlink($path);
    }

    public function test_total_labels_and_order_counts_follow_tournament_rows(): void {
        $service = $this->wooService();
        $write = new \ReflectionMethod(DailyBfSalesEmail::class, 'writeWorkbook');
        $write->setAccessible(true);
        $money = '"CHF"\\ #,##0.00';

        $plainPath = sys_get_temp_dir() . '/rr-bf-plain-' . uniqid('', true) . '.xlsx';
        $write->invoke($service, [
            'report_date' => '2026-11-10',
            'campaign_start' => '2026-11-01',
            'workbook' => $this->summaryWorkbook([
                $this->summaryLine('1', 'Camp', 'Winter Camps', 'Geneva/Versoix', 2, 100, 2),
                $this->summaryLine('2', 'Course', 'Spring Courses', 'Zurich', 1, 50, 0),
                $this->summaryLine('3', 'Birthday', 'Spring Birthdays', 'Unknown', 1, 20, 1),
            ], [
                $this->summaryOrder('1', 'Returning'),
                $this->summaryOrder('2', 'New'),
                $this->summaryOrder('3', 'New'),
            ]),
        ], $plainPath);
        $plain = \PhpOffice\PhpSpreadsheet\IOFactory::load($plainPath);
        $plainSummary = $plain->getSheet(0);
        $plainColumn = $this->columnA($plainSummary);
        $this->assertNotContains('Tournaments', $plainColumn);
        $this->assertNotContains('TOTAL Tournaments', $plainColumn);
        $plainProducts = $this->rowIndex($plainColumn, 'Total Products Sold (Courses/Camps)');
        $plainOrders = $this->rowIndex($plainColumn, 'Total orders (Courses/Camps)');
        $this->assertCalculated($plainSummary, 'C' . $plainProducts, 150, $money);
        $this->assertNumericCell($plainSummary, 'B' . $plainOrders, 2, '0');
        $this->assertNumericCell($plainSummary, 'D' . $plainOrders, 1, '0');
        $plainNew = $this->rowIndex($plainColumn, 'NEW CUSTOMERS');
        $plainReturning = $this->rowIndex($plainColumn, 'RETURNING CUSTOMERS');
        $this->assertNumericCell($plainSummary, 'B' . $plainNew, 1, '0');
        $this->assertNumericCell($plainSummary, 'C' . $plainNew, 50, $money);
        $this->assertNumericCell($plainSummary, 'B' . $plainReturning, 1, '0');
        $this->assertNumericCell($plainSummary, 'C' . $plainReturning, 100, $money);
        $this->assertCalculated($plainSummary, 'E' . $plainNew, 0.5, '0.00%');
        $this->assertCalculated($plainSummary, 'F' . $plainNew, 50 / 150, '0.00%');
        $plain->disconnectWorksheets();
        unlink($plainPath);

        $tournamentPath = sys_get_temp_dir() . '/rr-bf-tournament-' . uniqid('', true) . '.xlsx';
        $write->invoke($service, [
            'report_date' => '2026-11-10',
            'campaign_start' => '2026-11-01',
            'workbook' => $this->summaryWorkbook([
                $this->summaryLine('1', 'Camp', 'Winter Camps', 'Geneva/Versoix', 2, 100, 0),
                $this->summaryLine('4', 'Tournament', 'Summer Tournaments', 'Zug/Cham', 1, 40, 1),
                $this->summaryLine('3', 'Birthday', 'Spring Birthdays', 'Unknown', 1, 20, 1),
            ], [
                $this->summaryOrder('1', 'Returning'),
                $this->summaryOrder('4', 'New'),
                $this->summaryOrder('3', 'Returning'),
            ]),
        ], $tournamentPath);
        $tournament = \PhpOffice\PhpSpreadsheet\IOFactory::load($tournamentPath);
        $tournamentSummary = $tournament->getSheet(0);
        $tournamentColumn = $this->columnA($tournamentSummary);
        $this->assertContains('TOTAL Tournaments', $tournamentColumn);
        $products = $this->rowIndex($tournamentColumn, 'Total Products Sold (Courses/Camps/Tournaments)');
        $orders = $this->rowIndex($tournamentColumn, 'Total orders (Courses/Camps/Tournaments)');
        $this->assertSame(27.75, $tournamentSummary->getRowDimension($products)->getRowHeight());
        $this->assertSame(27.75, $tournamentSummary->getRowDimension($orders)->getRowHeight());
        $this->assertCalculated($tournamentSummary, 'B' . $products, 3, '0');
        $this->assertCalculated($tournamentSummary, 'C' . $products, 140, $money);
        $this->assertNumericCell($tournamentSummary, 'B' . $orders, 2, '0');
        $this->assertNumericCell($tournamentSummary, 'D' . $orders, 1, '0');
        $newCustomers = $this->rowIndex($tournamentColumn, 'NEW CUSTOMERS');
        $returning = $this->rowIndex($tournamentColumn, 'RETURNING CUSTOMERS');
        $this->assertNumericCell($tournamentSummary, 'B' . $newCustomers, 1, '0');
        $this->assertNumericCell($tournamentSummary, 'C' . $newCustomers, 40, $money);
        $this->assertNumericCell($tournamentSummary, 'B' . $returning, 1, '0');
        $this->assertNumericCell($tournamentSummary, 'C' . $returning, 100, $money);
        $this->assertCalculated($tournamentSummary, 'E' . $newCustomers, 0.5, '0.00%');
        $this->assertCalculated($tournamentSummary, 'F' . $newCustomers, 40 / 140, '0.00%');
        $this->assertCalculated($tournamentSummary, 'E' . $returning, 0.5, '0.00%');
        $this->assertCalculated($tournamentSummary, 'F' . $returning, 100 / 140, '0.00%');
        $tournament->disconnectWorksheets();
        unlink($tournamentPath);
    }

    public function test_town_venue_change_does_not_move_the_final_campaign_morning(): void {
        $coupon = $this->novemberCoupon();
        $this->assertTrue(DailyBfSalesEmail::isFinalCampaignDay('2026-11-30', $coupon['start'], $coupon['expires']));
        $this->assertFalse(DailyBfSalesEmail::isFinalCampaignDay('2026-12-01', $coupon['start'], $coupon['expires']));
        $this->assertFalse(DailyBfSalesEmail::isFinalCampaignDay('2026-11-29', $coupon['start'], $coupon['expires']));
        $service = $this->enabledService($coupon, 'ops@example.com');
        // The Town/Venue column does not move the final email: it goes out on the morning
        // after the last campaign day, reports that day, and nothing follows it.
        $this->assertSame('sent', $service->runScheduled($this->zurich('2026-12-01 08:00:00')));
        $this->assertCount(1, $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $mail = $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0];
        $this->assertSame('Final Daily sales report 2026-11-30', $mail['subject']);
        $this->assertStringContainsString('2026-11-28 through 2026-11-30', $mail['message']);
        $this->assertStringContainsString(DailyBfSalesEmail::FINAL_CAMPAIGN_LINE, $mail['message']);
        $this->assertArrayHasKey('2026-11-30', $service->state()['sent_dates']);
        $this->assertSame('outside_window', $service->runScheduled($this->zurich('2026-12-02 08:00:00')));
        $this->assertCount(1, $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
    }

    public function test_line_city_uses_the_venue_town_and_not_the_parent_city(): void {
        $service = $this->wooService();
        $lineCity = new \ReflectionMethod(DailyBfSalesEmail::class, 'lineCity');
        $lineCity->setAccessible(true);
        $contribution = new \ReflectionMethod(DailyBfSalesEmail::class, 'townVenueContribution');
        $contribution->setAccessible(true);
        $full = 'Lausanne/Pully - Example Hall';
        $enDash = 'Lausanne/Pully ' . "\u{2013}" . ' Example Hall';
        $emDash = 'Lausanne/Pully ' . "\u{2014}" . ' Example Hall';
        $cases = [
            [
                'label' => 'line city wins over a site-only venue',
                'row' => $this->townReportRow(1, 'Example Park', ['City' => 'Sampletown']),
                'city' => 'Sampletown',
                'town' => 'Sampletown - Example Park',
            ],
            [
                'label' => 'ville wins and pa_city is ignored',
                'row' => $this->townReportRow(1, 'Example Park', ['Ville' => 'Sampletown', 'pa_city' => 'Nyon', 'attribute_pa_city' => 'Nyon']),
                'city' => 'Sampletown',
                'town' => 'Sampletown - Example Park',
            ],
            [
                'label' => 'stadt wins',
                'row' => $this->townReportRow(1, 'Example Park', ['Stadt' => 'Sampletown', 'pa_city' => 'Nyon']),
                'city' => 'Sampletown',
                'town' => 'Sampletown - Example Park',
            ],
            [
                'label' => 'n/a city falls through to ville',
                'row' => $this->townReportRow(1, 'Example Park', ['City' => 'N/A', 'Ville' => 'Sampletown']),
                'city' => 'Sampletown',
                'town' => 'Sampletown - Example Park',
            ],
            [
                'label' => 'separator-less venue is the town',
                'row' => $this->townReportRow(1, 'Chavannes des Bois', ['pa_city' => 'Nyon', 'attribute_pa_city' => 'Nyon']),
                'city' => 'Chavannes des Bois',
                'town' => 'Chavannes des Bois',
            ],
            [
                'label' => 'venue prefix is the city and the full venue is the column',
                'row' => $this->townReportRow(1, '  ' . $full . '  ', ['pa_city' => 'Nyon']),
                'city' => 'Lausanne/Pully',
                'town' => $full,
            ],
            [
                'label' => 'explicit city still wins when the venue has a separator',
                'row' => $this->townReportRow(1, $full, ['City' => 'Sampletown', 'pa_city' => 'Nyon']),
                'city' => 'Sampletown',
                'town' => $full,
            ],
            [
                'label' => 'same town and site are written once',
                'row' => $this->townReportRow(1, 'Sampletown', ['City' => 'sampletown']),
                'city' => 'sampletown',
                'town' => 'Sampletown',
            ],
            [
                'label' => 'city only',
                'row' => $this->townReportRow(1, 'N/A', ['City' => 'Sampletown', 'pa_city' => 'Nyon']),
                'city' => 'Sampletown',
                'town' => 'Sampletown',
            ],
            [
                'label' => 'empty venue and empty city',
                'row' => $this->townReportRow(1, '   ', ['City' => 'N/A', 'pa_city' => 'Nyon', 'attribute_pa_city' => 'Nyon']),
                'city' => '',
                'town' => '',
            ],
            [
                'label' => 'empty prefix is not a town',
                'row' => $this->townReportRow(1, ' - Example Hall', []),
                'city' => '',
                'town' => '- Example Hall',
            ],
            [
                'label' => 'en dash is not a separator',
                'row' => $this->townReportRow(1, $enDash, []),
                'city' => $enDash,
                'town' => $enDash,
            ],
            [
                'label' => 'em dash is not a separator',
                'row' => $this->townReportRow(1, $emDash, []),
                'city' => $emDash,
                'town' => $emDash,
            ],
            [
                'label' => 'hyphen without spaces on both sides is not a separator',
                'row' => $this->townReportRow(1, 'Lausanne/Pully- Example Hall', []),
                'city' => 'Lausanne/Pully- Example Hall',
                'town' => 'Lausanne/Pully- Example Hall',
            ],
        ];
        foreach ($cases as $case) {
            $this->assertSame($case['city'], $lineCity->invoke($service, $case['row']), $case['label']);
            $this->assertSame($case['town'], $contribution->invoke($service, $case['row']), $case['label']);
            $this->assertStringNotContainsString('Nyon', (string) $case['city'], $case['label']);
            $this->assertStringNotContainsString('Nyon', (string) $case['town'], $case['label']);
        }

        \InterSoccerRRTestMeta::$data[880074] = [
            'City' => 'Nyon',
            'pa_city' => 'Nyon',
            'attribute_pa_city' => 'Nyon',
        ];
        $build = new \ReflectionMethod(DailyBfSalesEmail::class, 'workbookFromReport');
        $build->setAccessible(true);
        $book = $build->invoke($service, [
            'data' => [
                $this->townReportRow(42, $full, ['pa_city' => 'Nyon'], '1000'),
                $this->townReportRow(42, 'Chavannes des Bois', ['attribute_pa_city' => 'Nyon'], '1000'),
                $this->townReportRow(42, 'Chavannes des Bois', [], '1000'),
                $this->townReportRow(43, '', ['pa_city' => 'Nyon'], '2000'),
            ],
        ], '2026-11-10', '2026-11-01', 'sample-code');
        $byNumber = [];
        foreach ($book['orders'] as $order) {
            $byNumber[(string) $order['order_number']] = $order;
        }
        $this->assertSame($full . '; Chavannes des Bois', $byNumber['42']['town_venue']);
        $this->assertSame('Unknown', $byNumber['43']['town_venue']);
        $this->assertStringNotContainsString('Nyon', $byNumber['42']['town_venue']);
        foreach ($book['lines'] as $line) {
            $this->assertSame('Vaud', $line['region']);
        }
    }

    public function test_multi_town_vaud_lines_keep_the_town_and_the_canton(): void {
        $parentId = 880074;
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        \InterSoccerRRTestMeta::$data[$parentId] = [
            'City' => 'Nyon',
            'pa_city' => 'Nyon',
            'attribute_pa_city' => 'Nyon',
        ];
        $GLOBALS['intersoccer_test_wc_get_product_callback'] = static function ($id) use ($parentId) {
            return new class((int) $id, $parentId) {
                /** @var int */
                private $id;
                /** @var int */
                private $parentId;

                public function __construct($id, $parentId) {
                    $this->id = (int) $id;
                    $this->parentId = (int) $parentId;
                }

                public function get_id() {
                    return $this->id;
                }

                public function get_parent_id() {
                    return $this->id === $this->parentId ? 0 : $this->parentId;
                }

                public function is_type($type) {
                    if ($this->id === $this->parentId) {
                        return $type === 'variable';
                    }
                    return $type === 'variation';
                }

                public function get_attribute($name) {
                    if ($name === 'pa_city') {
                        return 'Nyon';
                    }
                    return '';
                }

                public function get_name() {
                    return 'Sample Course';
                }
            };
        };
        $full = 'Lausanne/Pully - Example Hall';
        $orders = [];
        $meta = [];
        $add = function ($orderId, $hour, array $items) use (&$orders, &$meta, $parentId) {
            $lines = [];
            foreach ($items as $item) {
                $lines[] = $this->item(
                    $item['id'],
                    $item['name'],
                    $parentId,
                    $item['variation'],
                    1,
                    '10.00',
                    '10.00',
                    '0.00'
                );
                $meta[$item['id']] = $item['meta'];
            }
            $orders[] = [
                'id' => $orderId,
                'post_date' => '2026-11-28 09:00:00',
                'date_paid' => (string) $this->unix(sprintf('2026-11-28 %02d:00:00', $hour)),
                'items' => $lines,
            ];
        };
        $poison = [
            'pa_city' => 'Nyon',
            'attribute_pa_city' => 'Nyon',
        ];
        $add(88101, 9, [[
            'id' => 881011,
            'name' => 'Sample Course One',
            'variation' => 880081,
            'meta' => $this->townLineMeta($poison + ['Sites InterSoccer' => 'Chavannes des Bois']),
        ]]);
        $add(88102, 10, [[
            'id' => 881021,
            'name' => 'Sample Course Two',
            'variation' => 880082,
            'meta' => $this->townLineMeta($poison + ['pa_intersoccer-venues' => $full]),
        ]]);
        $add(88103, 11, [
            [
                'id' => 881031,
                'name' => 'Sample Course Three',
                'variation' => 880081,
                'meta' => $this->townLineMeta($poison + ['attribute_pa_intersoccer-venues' => $full]),
            ],
            [
                'id' => 881032,
                'name' => 'Sample Course Four',
                'variation' => 880082,
                'meta' => $this->townLineMeta($poison + ['InterSoccer Venues' => 'Chavannes des Bois']),
            ],
        ]);
        $add(88104, 12, [[
            'id' => 881041,
            'name' => 'Sample Course Five',
            'variation' => 880081,
            'meta' => $this->townLineMeta($poison + [
                'Sites InterSoccer' => 'Example Park',
                'City' => 'Sampletown',
            ]),
        ]]);
        $add(88105, 13, [[
            'id' => 881051,
            'name' => 'Sample Course Six',
            'variation' => 880082,
            'meta' => $this->townLineMeta($poison),
        ]]);
        $add(88106, 14, [[
            'id' => 881061,
            'name' => 'Sample Course Seven',
            'variation' => 880081,
            'meta' => $this->townLineMeta($poison + [
                'Sites InterSoccer' => 'Example Park',
                'Ville' => 'Sampletown',
            ]),
        ]]);
        $add(88107, 15, [[
            'id' => 881071,
            'name' => 'Sample Course Eight',
            'variation' => 880082,
            'meta' => $this->townLineMeta($poison + [
                'Sites InterSoccer' => 'Example Hall',
                'Stadt' => 'Sampletown',
            ]),
        ]]);
        $this->wpdb->orders = $orders;
        $this->wpdb->itemMeta = $meta;

        $path = sys_get_temp_dir() . '/rr-bf-town-' . uniqid('', true) . '.xlsx';
        try {
            $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
            $byProduct = [];
            foreach ($digest['booking_lines'] as $line) {
                $byProduct[$line['product']] = $line;
            }
            $this->assertSame('Chavannes des Bois', $byProduct['Sample Course One']['city']);
            $this->assertSame('Chavannes des Bois', $byProduct['Sample Course One']['venue']);
            $this->assertSame('Lausanne/Pully', $byProduct['Sample Course Two']['city']);
            $this->assertSame($full, $byProduct['Sample Course Two']['venue']);
            $this->assertSame($full, $byProduct['Sample Course Three']['venue']);
            $this->assertSame('Lausanne/Pully', $byProduct['Sample Course Three']['city']);
            $this->assertSame('Chavannes des Bois', $byProduct['Sample Course Four']['city']);
            $this->assertSame('Chavannes des Bois', $byProduct['Sample Course Four']['venue']);
            $this->assertSame('Sampletown', $byProduct['Sample Course Five']['city']);
            $this->assertSame('Example Park', $byProduct['Sample Course Five']['venue']);
            $this->assertNotSame('Example Park', $byProduct['Sample Course Five']['city']);
            $this->assertSame('Unknown', $byProduct['Sample Course Six']['city']);
            $this->assertSame('Unknown', $byProduct['Sample Course Six']['venue']);
            $this->assertSame('Sampletown', $byProduct['Sample Course Seven']['city']);
            $this->assertSame('Example Park', $byProduct['Sample Course Seven']['venue']);
            $this->assertSame('Sampletown', $byProduct['Sample Course Eight']['city']);
            $this->assertSame('Example Hall', $byProduct['Sample Course Eight']['venue']);

            $bookings = $this->htmlSection($service->renderHtml($digest), '<h3>Bookings</h3>', '<h3>Regions</h3>');
            $this->assertStringContainsString('>Chavannes des Bois<', $bookings);
            $this->assertStringContainsString('>Lausanne/Pully<', $bookings);
            $this->assertStringContainsString($full, $bookings);
            $this->assertStringContainsString('>Sampletown<', $bookings);
            $this->assertStringContainsString('>Example Park<', $bookings);
            $this->assertStringContainsString('>Unknown<', $bookings);
            $this->assertStringNotContainsString('Nyon', $bookings);
            $regions = $this->htmlSection($service->renderHtml($digest), '<h3>Regions</h3>', '<h3>Season and type</h3>');
            $this->assertStringContainsString('>Vaud<', $regions);
            $this->assertStringNotContainsString('Chavannes des Bois', $regions);
            $this->assertStringNotContainsString('Lausanne/Pully', $regions);
            $this->assertStringNotContainsString('Nyon', $regions);
            $this->assertSame(8, $this->regionByLabel($digest['daily'], 'Vaud')['quantity']);
            foreach ($digest['daily']['regions'] as $region) {
                $label = (string) ($region['label'] ?? '');
                $this->assertNotContains($label, ['Chavannes des Bois', 'Lausanne/Pully', 'Nyon', 'Example Park']);
            }

            $paid = [];
            foreach ($digest['daily_orders'] as $order) {
                $paid[(string) $order['order_number']] = $order;
            }
            $this->assertSame($full . '; Chavannes des Bois', $paid['88103']['venues']);

            $write = new \ReflectionMethod(DailyBfSalesEmail::class, 'writeWorkbook');
            $write->setAccessible(true);
            $write->invoke($service, $digest, $path);
            $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
            $this->assertSame(['Booking Summary', '2026'], $spreadsheet->getSheetNames());
            $summary = $spreadsheet->getSheetByName('Booking Summary');
            $sheet = $spreadsheet->getSheetByName('2026');
            $this->assertSame('Courses/Camps', (string) $summary->getCell('A3')->getValue());
            $this->assertSame('Number of bookings', (string) $summary->getCell('B3')->getValue());
            $this->assertSame('Sales Numbers', (string) $summary->getCell('C3')->getValue());
            $this->assertSame('% of Bookings', (string) $summary->getCell('E3')->getValue());
            $this->assertSame('% of Sales', (string) $summary->getCell('F3')->getValue());
            $this->assertSame('', (string) $summary->getCell('G3')->getValue());
            $column = $this->columnA($summary);
            $this->assertContains('Basel', $column);
            $vaud = $this->rowIndex($column, 'Vaud');
            $vaudTotal = $this->rowIndex($column, 'Total', $vaud + 1);
            $autumn = $this->rowIndex($column, 'Autumn Courses', $vaud + 1);
            $this->assertLessThan($vaudTotal, $autumn);
            $this->assertNumericCell($summary, 'B' . $autumn, 8, '0');
            $this->assertNotContains('Chavannes des Bois', $column);
            $this->assertNotContains('Lausanne/Pully', $column);
            $this->assertNotContains('Nyon', $column);
            $headers = [
                'A' => 'Date',
                'B' => 'Order #',
                'C' => 'N. Revenue (formatted)',
                'D' => 'Status',
                'E' => 'Customer',
                'F' => 'Customer type',
                'G' => 'Product(s)',
                'H' => 'Items sold',
                'I' => 'Coupon(s)',
                'J' => 'Net Sales',
                'K' => 'Attribution',
                'L' => 'Language',
                'M' => 'Currency',
                'N' => 'Town/Venue',
            ];
            foreach ($headers as $letter => $header) {
                $this->assertSame($header, (string) $sheet->getCell($letter . '1')->getValue());
            }
            $this->assertSame('', (string) $sheet->getCell('O1')->getValue());
            $this->assertTrue($sheet->getStyle('N1')->getFont()->getBold());
            $this->assertEqualsWithDelta(28, $sheet->getColumnDimension('N')->getWidth(), 0.001);
            $one = $this->ordersSheetRow($sheet, 88101);
            $this->assertSame('CHF10.00', (string) $sheet->getCell('C' . $one)->getValue());
            $this->assertSame('s', $sheet->getCell('C' . $one)->getDataType());
            $this->assertSame('1× Sample Course One', (string) $sheet->getCell('G' . $one)->getValue());
            $this->assertNumericCell($sheet, 'J' . $one, 10, '#,##0.00');
            $this->assertSame('', (string) $sheet->getCell('M' . $one)->getValue());
            $this->assertSame('Chavannes des Bois', (string) $sheet->getCell('N' . $one)->getValue());
            $this->assertSame('s', $sheet->getCell('N' . $one)->getDataType());
            $this->assertSame($full, (string) $sheet->getCell('N' . $this->ordersSheetRow($sheet, 88102))->getValue());
            $joined = $this->ordersSheetRow($sheet, 88103);
            $this->assertSame('1× Sample Course Three, 1× Sample Course Four', (string) $sheet->getCell('G' . $joined)->getValue());
            $this->assertSame($full . '; Chavannes des Bois', (string) $sheet->getCell('N' . $joined)->getValue());
            $this->assertSame('Sampletown - Example Park', (string) $sheet->getCell('N' . $this->ordersSheetRow($sheet, 88104))->getValue());
            $this->assertSame('Unknown', (string) $sheet->getCell('N' . $this->ordersSheetRow($sheet, 88105))->getValue());
            $this->assertSame('Sampletown - Example Park', (string) $sheet->getCell('N' . $this->ordersSheetRow($sheet, 88106))->getValue());
            $this->assertSame('Sampletown - Example Hall', (string) $sheet->getCell('N' . $this->ordersSheetRow($sheet, 88107))->getValue());
            $blob = $this->sheetTextBlob($sheet);
            $this->assertStringNotContainsString('Nyon', $blob);
            $spreadsheet->disconnectWorksheets();
        } finally {
            unset($GLOBALS['intersoccer_test_wc_get_product_callback']);
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function test_empty_line_venue_uses_the_variation_venue_and_not_the_parent_city(): void {
        $parentId = 770210;
        $variationId = 770211;
        $parentCity = 'Parent City';
        $venue = '  Alpha Town - Room One  ';
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $this->useTownVariationProducts($parentId, [$variationId => $venue], $parentCity);
        $this->wpdb->orders = [[
            'id' => 770301,
            'post_date' => '2026-11-28 09:00:00',
            'date_paid' => (string) $this->unix('2026-11-28 09:00:00'),
            'items' => [
                $this->item(770311, 'Sample Course Alpha', $parentId, $variationId, 1, '10.00', '10.00', '0.00'),
            ],
        ]];
        $this->wpdb->itemMeta = [
            770311 => $this->emptyVenueLineMeta('   '),
        ];
        $path = sys_get_temp_dir() . '/rr-bf-variation-venue-' . uniqid('', true) . '.xlsx';
        try {
            $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
            $byProduct = [];
            foreach ($digest['booking_lines'] as $line) {
                $byProduct[$line['product']] = $line;
            }
            $this->assertSame('Alpha Town', $byProduct['Sample Course Alpha']['city']);
            $this->assertSame('Unknown', $byProduct['Sample Course Alpha']['venue']);
            $this->assertNotSame($parentCity, $byProduct['Sample Course Alpha']['city']);

            $bookings = $this->htmlSection($service->renderHtml($digest), '<h3>Bookings</h3>', '<h3>Regions</h3>');
            $this->assertStringContainsString('>Alpha Town<', $bookings);
            $this->assertStringNotContainsString($parentCity, $bookings);
            $this->assertStringNotContainsString('Unused Parent Site', $bookings);

            $write = new \ReflectionMethod(DailyBfSalesEmail::class, 'writeWorkbook');
            $write->setAccessible(true);
            $write->invoke($service, $digest, $path);
            $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
            $sheet = $spreadsheet->getSheetByName('2026');
            $row = $this->ordersSheetRow($sheet, 770301);
            $this->assertSame('Alpha Town - Room One', (string) $sheet->getCell('N' . $row)->getValue());
            $blob = $this->sheetTextBlob($sheet);
            $this->assertStringNotContainsString($parentCity, $blob);
            $this->assertStringNotContainsString('Unused Parent Site', $blob);
            $spreadsheet->disconnectWorksheets();
        } finally {
            unset($GLOBALS['intersoccer_test_wc_get_product_callback']);
            unset(\InterSoccerRRTestMeta::$data[$parentId]);
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function test_empty_line_venue_without_a_variation_venue_stays_unknown(): void {
        $parentId = 770210;
        $parentCity = 'Parent City';
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $this->useTownVariationProducts($parentId, [770212 => 'N/A'], $parentCity);
        $this->wpdb->orders = [
            [
                'id' => 770302,
                'post_date' => '2026-11-28 10:00:00',
                'date_paid' => (string) $this->unix('2026-11-28 10:00:00'),
                'items' => [
                    $this->item(770321, 'Sample Course Beta', $parentId, 0, 1, '10.00', '10.00', '0.00'),
                ],
            ],
            [
                'id' => 770303,
                'post_date' => '2026-11-28 11:00:00',
                'date_paid' => (string) $this->unix('2026-11-28 11:00:00'),
                'items' => [
                    $this->item(770331, 'Sample Course Gamma', $parentId, 770212, 1, '10.00', '10.00', '0.00'),
                ],
            ],
        ];
        $this->wpdb->itemMeta = [
            770321 => $this->emptyVenueLineMeta('N/A'),
            770331 => $this->emptyVenueLineMeta(''),
        ];
        $path = sys_get_temp_dir() . '/rr-bf-no-variation-venue-' . uniqid('', true) . '.xlsx';
        try {
            $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
            $byProduct = [];
            foreach ($digest['booking_lines'] as $line) {
                $byProduct[$line['product']] = $line;
            }
            $this->assertSame('Unknown', $byProduct['Sample Course Beta']['city']);
            $this->assertSame('Unknown', $byProduct['Sample Course Gamma']['city']);
            $bookings = $this->htmlSection($service->renderHtml($digest), '<h3>Bookings</h3>', '<h3>Regions</h3>');
            $this->assertStringContainsString('>Unknown<', $bookings);
            $this->assertStringNotContainsString($parentCity, $bookings);
            $this->assertStringNotContainsString('Unused Parent Site', $bookings);

            $write = new \ReflectionMethod(DailyBfSalesEmail::class, 'writeWorkbook');
            $write->setAccessible(true);
            $write->invoke($service, $digest, $path);
            $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
            $sheet = $spreadsheet->getSheetByName('2026');
            $this->assertSame('Unknown', (string) $sheet->getCell('N' . $this->ordersSheetRow($sheet, 770302))->getValue());
            $this->assertSame('Unknown', (string) $sheet->getCell('N' . $this->ordersSheetRow($sheet, 770303))->getValue());
            $blob = $this->sheetTextBlob($sheet);
            $this->assertStringNotContainsString($parentCity, $blob);
            $this->assertStringNotContainsString('Unused Parent Site', $blob);
            $spreadsheet->disconnectWorksheets();
        } finally {
            unset($GLOBALS['intersoccer_test_wc_get_product_callback']);
            unset(\InterSoccerRRTestMeta::$data[$parentId]);
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    /**
     * @param string $lineVenue
     * @return array<string,string>
     */
    private function emptyVenueLineMeta(string $lineVenue): array {
        return [
            '_intersoccer_canonical_activity_type' => 'course',
            'Season' => 'Autumn',
            'Sites InterSoccer' => $lineVenue,
            'pa_city' => 'Parent City',
            'attribute_pa_city' => 'Parent City',
        ];
    }

    /**
     * @param array<int,string> $venues
     */
    private function useTownVariationProducts(int $parentId, array $venues, string $parentCity): void {
        \InterSoccerRRTestMeta::$data[$parentId] = [
            'City' => $parentCity,
            'pa_city' => $parentCity,
            'attribute_pa_city' => $parentCity,
        ];
        $GLOBALS['intersoccer_test_wc_get_product_callback'] = static function ($id) use ($parentId, $venues, $parentCity) {
            return new class((int) $id, $parentId, $venues, $parentCity) {
                /** @var int */
                private $id;
                /** @var int */
                private $parentId;
                /** @var array<int,string> */
                private $venues;
                /** @var string */
                private $parentCity;

                /**
                 * @param array<int,string> $venues
                 */
                public function __construct($id, $parentId, array $venues, $parentCity) {
                    $this->id = (int) $id;
                    $this->parentId = (int) $parentId;
                    $this->venues = $venues;
                    $this->parentCity = (string) $parentCity;
                }

                public function get_id() {
                    return $this->id;
                }

                public function get_parent_id() {
                    return isset($this->venues[$this->id]) ? $this->parentId : 0;
                }

                public function is_type($type) {
                    if ($this->id === $this->parentId) {
                        return $type === 'variable';
                    }
                    if (isset($this->venues[$this->id])) {
                        return $type === 'variation';
                    }
                    return false;
                }

                public function get_attribute($name) {
                    if ($name === 'pa_intersoccer-venues') {
                        if (isset($this->venues[$this->id])) {
                            return $this->venues[$this->id];
                        }
                        if ($this->id === $this->parentId) {
                            return 'Unused Parent Site';
                        }
                    }
                    if ($name === 'pa_city' || $name === 'attribute_pa_city') {
                        return $this->parentCity;
                    }
                    return '';
                }

                public function get_name() {
                    return 'Sample Course';
                }
            };
        };
    }

    /**
     * @param array<string,string> $extra
     * @return array<string,string>
     */
    private function townLineMeta(array $extra): array {
        return array_merge([
            '_intersoccer_canonical_activity_type' => 'course',
            '_intersoccer_canonical_canton' => 'vaud',
            'Season' => 'Autumn',
        ], $extra);
    }

    /**
     * @param array<string,string> $meta
     * @return array<string,mixed>
     */
    private function townReportRow(int $orderId, string $venue, array $meta, string $paid = '1000'): array {
        $meta['_intersoccer_canonical_canton'] = 'vaud';
        return [
            'order_id' => $orderId,
            'line_quantity' => 1,
            'product_type' => 'Course',
            'order_item_name' => 'Sample Course',
            'net_ex_vat' => 10,
            'final_price_raw' => 10,
            'line_tax_amount' => 0,
            'reimbursement_raw' => 0,
            'discount_codes' => '',
            'date_paid_gmt' => $paid,
            'order_date_local' => '2026-11-10 11:00:00',
            'venue' => $venue,
            'line_meta' => $meta,
            'product_id' => 880074,
            'variation_id' => 880081,
        ];
    }

    private function ordersSheetRow(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, int $orderId): int {
        for ($row = 2; $row <= 40; $row++) {
            if ((int) $sheet->getCell('B' . $row)->getValue() === $orderId) {
                return $row;
            }
        }
        $this->fail('Missing order row');
        return 0;
    }

    /**
     * @param array<int,array<string,mixed>> $lines
     * @param array<int,array<string,mixed>> $orders
     * @return array<string,mixed>
     */
    private function summaryWorkbook(array $lines, array $orders): array {
        return [
            'year' => '2026',
            'coupon_code' => 'sample-code',
            'lines' => $lines,
            'orders' => $orders,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function summaryLine(string $order, string $type, string $seasonType, string $region, int $qty, float $sales, int $couponQty): array {
        return [
            'order_number' => $order,
            'product_type' => $type,
            'season_type' => $seasonType,
            'region' => $region,
            'quantity' => $qty,
            'sales' => $sales,
            'coupon_qty' => $couponQty,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function summaryOrder(string $order, string $customerType): array {
        return [
            'paid_at' => '2026-11-10 09:15',
            'order_number' => $order,
            'revenue' => 0,
            'net_sales' => 0,
            'status' => 'Completed',
            'customer' => 'Sample Parent',
            'customer_type' => $customerType,
            'products' => 'Sample',
            'items_sold' => 1,
            'coupons' => '',
            'attribution' => '',
            'language' => 'en',
            'currency' => 'CHF',
        ];
    }

    public function test_workbook_failure_still_sends_html_and_logs_no_customer_data(): void {
        $logger = new DailyBfSalesEmailCapturingLogger();
        $service = new DailyBfSalesEmail($logger, null, null, new \DateTimeZone('Europe/Zurich'), static function () {
            throw new \RuntimeException('Workbook build failed');
        });
        $result = $service->sendSample('ops@example.com');
        $this->assertTrue($result['ok']);
        $this->assertSame('sample_sent', $result['code']);
        $mail = $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0];
        $this->assertSame([], $mail['attachments']);
        $this->assertStringContainsString('Sample Camp A', $mail['message']);
        $this->assertStringContainsString('ops@example.com', (string) $mail['to']);
        $blob = (string) json_encode($logger->entries);
        $this->assertStringContainsString('RuntimeException', $blob);
        $this->assertStringContainsString('Workbook build failed', $blob);
        $this->assertStringContainsString('2026-11-10', $blob);
        $this->assertStringNotContainsString('Sample Parent', $blob);
        $this->assertStringNotContainsString('Sample Camp', $blob);
        $this->assertStringNotContainsString('@', $blob);
        $this->assertStringNotContainsString('example.com', $blob);
        $this->assertStringNotContainsString('example.test', $blob);
    }

    public function test_attachment_is_removed_after_a_failed_send_and_when_mail_throws(): void {
        $service = $this->wooService();
        $GLOBALS['intersoccer_rr_bf_wp_mail_fail'] = true;
        $failed = $service->sendSample('ops@example.com');
        $this->assertFalse($failed['ok']);
        $failedMail = $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0];
        $this->assertFileDoesNotExist($failedMail['attachments'][0]);
        $this->assertDirectoryDoesNotExist(dirname($failedMail['attachments'][0]));
        $this->assertFileExists($failedMail['attachment_copies'][0]);

        $GLOBALS['intersoccer_rr_bf_wp_mail_log'] = [];
        $GLOBALS['intersoccer_rr_bf_wp_mail_fail'] = false;
        $GLOBALS['intersoccer_rr_bf_wp_mail_throw'] = true;
        try {
            $service->sendSample('ops@example.com');
            $this->fail('The mailer exception should leave deliver.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Mailer threw', $e->getMessage());
        }
        $thrown = $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0];
        $this->assertFileDoesNotExist($thrown['attachments'][0]);
        $this->assertDirectoryDoesNotExist(dirname($thrown['attachments'][0]));
    }

    public function test_test_send_attaches_the_workbook(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'list@example.test');
        $this->seedCatalogue();
        $result = $service->sendTest('ops@example.com', $this->zurich('2026-11-29 08:00:00'));
        $this->assertTrue($result['ok']);
        $this->assertSame('test_sent', $result['code']);
        $mail = $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0];
        $this->assertStringStartsWith('[TEST] ', $mail['subject']);
        $this->assertCount(1, $mail['attachments']);
        $this->assertSame('intersoccer-bf-sales-2026-11-28.xlsx', basename((string) $mail['attachments'][0]));
        $this->assertFileDoesNotExist($mail['attachments'][0]);
        $spreadsheet = $this->loadWorkbookCopy($mail);
        $this->assertSame(['Booking Summary', '2026'], $spreadsheet->getSheetNames());
        $spreadsheet->disconnectWorksheets();
    }

    public function test_sender_headers_are_shared_by_scheduled_test_and_sample_sends(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $saved = $service->handleAdminPost($this->senderPost('Sample Office', 'desk@example.com', 'reply@example.test'));
        $this->assertTrue($saved['ok']);
        $this->assertSame('Sample Office', $service->settings()['from_name']);
        $this->assertSame('desk@example.com', $service->settings()['from_email']);
        $this->assertSame('reply@example.test', $service->settings()['reply_to']);
        ob_start();
        $service->renderPage();
        $page = (string) ob_get_clean();
        $sendTo = strpos($page, 'for="bf_recipients"');
        $fromName = strpos($page, 'for="bf_from_name"');
        $fromEmail = strpos($page, 'for="bf_from_email"');
        $replyTo = strpos($page, 'for="bf_reply_to"');
        $this->assertNotFalse($sendTo);
        $this->assertGreaterThan($sendTo, $fromName);
        $this->assertGreaterThan($fromName, $fromEmail);
        $this->assertGreaterThan($fromEmail, $replyTo);
        $this->assertStringContainsString('>From name<', $page);
        $this->assertStringContainsString('>From email<', $page);
        $this->assertStringContainsString('>Reply-To email<', $page);

        $expected = [
            'Content-Type: text/html; charset=UTF-8',
            'From: "Sample Office" <desk@example.com>',
            'Reply-To: <reply@example.test>',
        ];
        $this->assertSame('sent', $service->runScheduled($this->zurich('2026-11-29 08:00:00')));
        $this->assertSame($expected, $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['headers']);
        $test = $service->sendTest('ops@example.com', $this->zurich('2026-11-29 08:00:00'));
        $this->assertTrue($test['ok']);
        $this->assertSame($expected, $GLOBALS['intersoccer_rr_bf_wp_mail_log'][1]['headers']);
        $sample = $service->sendSample('ops@example.com');
        $this->assertTrue($sample['ok']);
        $this->assertSame($expected, $GLOBALS['intersoccer_rr_bf_wp_mail_log'][2]['headers']);
    }

    public function test_blank_sender_fields_leave_only_the_content_type_header(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $this->assertSame('sent', $service->runScheduled($this->zurich('2026-11-29 08:00:00')));
        $this->assertSame(
            ['Content-Type: text/html; charset=UTF-8'],
            $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['headers']
        );
    }

    public function test_blank_from_name_uses_the_filtered_site_name_then_the_address(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $saved = $service->handleAdminPost($this->senderPost('', 'desk@example.com', ''));
        $this->assertTrue($saved['ok']);
        $GLOBALS['intersoccer_test_apply_filters_callback'] = static function ($hook, $value) {
            if ($hook === 'wp_mail_from_name') {
                return 'Filtered Office';
            }
            return $value;
        };
        try {
            $named = $service->sendTest('ops@example.com', $this->zurich('2026-11-29 08:00:00'));
            $this->assertTrue($named['ok']);
            $this->assertSame(
                [
                    'Content-Type: text/html; charset=UTF-8',
                    'From: "Filtered Office" <desk@example.com>',
                ],
                $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['headers']
            );
            $GLOBALS['intersoccer_test_apply_filters_callback'] = static function ($hook, $value) {
                if ($hook === 'wp_mail_from_name') {
                    return '';
                }
                return $value;
            };
            $plain = $service->sendTest('ops@example.com', $this->zurich('2026-11-29 08:00:00'));
            $this->assertTrue($plain['ok']);
            $this->assertSame(
                [
                    'Content-Type: text/html; charset=UTF-8',
                    'From: desk@example.com',
                ],
                $GLOBALS['intersoccer_rr_bf_wp_mail_log'][1]['headers']
            );
        } finally {
            unset($GLOBALS['intersoccer_test_apply_filters_callback']);
        }
    }

    public function test_from_display_name_drops_quotes_and_backslashes(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $quoted = $service->handleAdminPost($this->senderPost('Sample "Desk" Team', 'sender@example.test', ''));
        $this->assertTrue($quoted['ok']);
        $sent = $service->sendTest('ops@example.com', $this->zurich('2026-11-29 08:00:00'));
        $this->assertTrue($sent['ok']);
        $this->assertSame(
            [
                'Content-Type: text/html; charset=UTF-8',
                'From: "Sample Desk Team" <sender@example.test>',
            ],
            $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['headers']
        );
        $slashed = $service->handleAdminPost($this->senderPost('Sample \\ Desk', 'sender@example.test', ''));
        $this->assertTrue($slashed['ok']);
        $again = $service->sendTest('ops@example.com', $this->zurich('2026-11-29 08:00:00'));
        $this->assertTrue($again['ok']);
        $this->assertSame(
            [
                'Content-Type: text/html; charset=UTF-8',
                'From: "Sample Desk" <sender@example.test>',
            ],
            $GLOBALS['intersoccer_rr_bf_wp_mail_log'][1]['headers']
        );

        $GLOBALS['intersoccer_test_apply_filters_callback'] = static function ($hook, $value) {
            if ($hook === 'wp_mail_from_name') {
                return '';
            }
            return $value;
        };
        try {
            $blank = $service->handleAdminPost($this->senderPost('""', 'sender@example.test', ''));
            $this->assertTrue($blank['ok']);
            $plain = $service->sendTest('ops@example.com', $this->zurich('2026-11-29 08:00:00'));
            $this->assertTrue($plain['ok']);
            $this->assertSame(
                [
                    'Content-Type: text/html; charset=UTF-8',
                    'From: sender@example.test',
                ],
                $GLOBALS['intersoccer_rr_bf_wp_mail_log'][2]['headers']
            );
            $spaces = $service->handleAdminPost($this->senderPost('" "', 'sender@example.test', ''));
            $this->assertTrue($spaces['ok']);
            $spaced = $service->sendTest('ops@example.com', $this->zurich('2026-11-29 08:00:00'));
            $this->assertTrue($spaced['ok']);
            $this->assertSame(
                [
                    'Content-Type: text/html; charset=UTF-8',
                    'From: sender@example.test',
                ],
                $GLOBALS['intersoccer_rr_bf_wp_mail_log'][3]['headers']
            );
            $GLOBALS['intersoccer_test_apply_filters_callback'] = static function ($hook, $value) {
                if ($hook === 'wp_mail_from_name') {
                    return 'Filtered "Office"';
                }
                return $value;
            };
            $fallback = $service->sendTest('ops@example.com', $this->zurich('2026-11-29 08:00:00'));
            $this->assertTrue($fallback['ok']);
            $this->assertSame(
                [
                    'Content-Type: text/html; charset=UTF-8',
                    'From: "Filtered Office" <sender@example.test>',
                ],
                $GLOBALS['intersoccer_rr_bf_wp_mail_log'][4]['headers']
            );
        } finally {
            unset($GLOBALS['intersoccer_test_apply_filters_callback']);
        }
    }

    public function test_invalid_sender_emails_are_not_saved_and_raise_a_notice(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $first = $service->handleAdminPost($this->senderPost('Sample Office', 'desk@example.com', 'reply@example.test'));
        $this->assertTrue($first['ok']);
        $rejected = $service->handleAdminPost($this->senderPost('Sample Office', 'not-an-email', 'also bad'));
        $this->assertFalse($rejected['ok']);
        $this->assertSame('invalid_sender', $rejected['code']);
        $this->assertStringContainsString('From email', $rejected['message']);
        $this->assertStringContainsString('Reply-To email', $rejected['message']);
        $this->assertStringNotContainsString('not-an-email', $rejected['message']);
        $this->assertStringNotContainsString('also bad', $rejected['message']);
        $this->assertSame('desk@example.com', $service->settings()['from_email']);
        $this->assertSame('reply@example.test', $service->settings()['reply_to']);

        $_GET['bf_notice'] = $rejected['code'];
        $_GET['bf_detail'] = $rejected['message'];
        ob_start();
        $service->renderPage();
        $html = (string) ob_get_clean();
        unset($_GET['bf_notice'], $_GET['bf_detail']);
        $this->assertStringContainsString('notice-error', $html);
        $this->assertStringContainsString('From email', $html);
        $this->assertStringContainsString('Reply-To email', $html);
        $this->assertStringNotContainsString('not-an-email', $html);
        $this->assertStringNotContainsString('also bad', $html);

        $cleared = $service->handleAdminPost($this->senderPost('Sample Office', '', ''));
        $this->assertTrue($cleared['ok']);
        $this->assertSame('', $service->settings()['from_email']);
        $this->assertSame('', $service->settings()['reply_to']);
        $emptyPrevious = $service->handleAdminPost($this->senderPost('Sample Office', 'not-an-email', 'also bad'));
        $this->assertSame('invalid_sender', $emptyPrevious['code']);
        $this->assertSame('', $service->settings()['from_email']);
        $this->assertSame('', $service->settings()['reply_to']);

        $stored = $GLOBALS['intersoccer_test_option_store'][DailyBfSalesEmail::OPTION_SETTINGS];
        $stored['from_email'] = 'not-an-email';
        $stored['reply_to'] = 'reply@example.test';
        $GLOBALS['intersoccer_test_option_store'][DailyBfSalesEmail::OPTION_SETTINGS] = $stored;
        $ignored = $service->sendTest('ops@example.com', $this->zurich('2026-11-29 08:00:00'));
        $this->assertTrue($ignored['ok']);
        $this->assertSame(
            [
                'Content-Type: text/html; charset=UTF-8',
                'Reply-To: <reply@example.test>',
            ],
            $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['headers']
        );
    }

    public function test_sender_control_characters_do_not_add_header_lines(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $saved = $service->handleAdminPost($this->senderPost(
            "Sample Office\r\nBcc: injected@example.com",
            "desk@example.com\r\nBcc: injected@example.com",
            'reply@example.test'
        ));
        $this->assertFalse($saved['ok']);
        $this->assertStringContainsString('From email', $saved['message']);
        $this->assertStringNotContainsString('injected@example.com', $saved['message']);
        $this->assertStringNotContainsString("\r", $service->settings()['from_name']);
        $this->assertStringNotContainsString("\n", $service->settings()['from_name']);
        $this->assertSame('', $service->settings()['from_email']);

        $stored = $GLOBALS['intersoccer_test_option_store'][DailyBfSalesEmail::OPTION_SETTINGS];
        $stored['from_name'] = "Sample Office\r\nBcc: injected@example.com";
        $stored['from_email'] = 'desk@example.com';
        $stored['reply_to'] = "reply@example.test\r\nBcc: injected@example.com";
        $GLOBALS['intersoccer_test_option_store'][DailyBfSalesEmail::OPTION_SETTINGS] = $stored;
        $sent = $service->sendTest('ops@example.com', $this->zurich('2026-11-29 08:00:00'));
        $this->assertTrue($sent['ok']);
        $headers = $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['headers'];
        $this->assertSame(
            [
                'Content-Type: text/html; charset=UTF-8',
                'From: "Sample OfficeBcc: injected@example.com" <desk@example.com>',
            ],
            $headers
        );
        foreach ($headers as $header) {
            $this->assertStringNotContainsString("\r", $header);
            $this->assertStringNotContainsString("\n", $header);
            $this->assertStringNotContainsString("\0", $header);
        }
    }

    /**
     * @return array<string,string>
     */
    private function senderPost(string $name, string $from, string $reply): array {
        return [
            'bf_save' => '1',
            '_wpnonce' => 'test',
            'bf_enabled' => '1',
            'bf_recipients' => 'ops@example.com',
            'bf_send_time' => '08:00',
            'bf_coupon_code' => 'BF',
            'bf_campaign_start' => '2026-11-28',
            'bf_from_name' => $name,
            'bf_from_email' => $from,
            'bf_reply_to' => $reply,
        ];
    }

    private function loadWorkbookCopy(array $mail): \PhpOffice\PhpSpreadsheet\Spreadsheet {
        $this->assertNotEmpty($mail['attachment_copies']);
        $copy = (string) $mail['attachment_copies'][0];
        $this->assertFileExists($copy);
        return \PhpOffice\PhpSpreadsheet\IOFactory::load($copy);
    }

    /**
     * @return array<int,string>
     */
    public function test_basel_codes_match_only_as_whole_tokens(): void {
        $normalizer = new \InterSoccer\ReportsRosters\Campaign\FacetNormalizer();
        $this->assertSame('Basel-Stadt', $normalizer->normalize_region('BL'));
        $this->assertSame('Basel-Stadt', $normalizer->normalize_region('BS'));
        $this->assertSame('Basel-Stadt', $normalizer->normalize_region('BÂLE-CAMPAGNE'));
        $this->assertSame('Basel-Stadt', $normalizer->normalize_region('Basel-Landschaft'));
        $this->assertSame('Basel-Stadt', $normalizer->normalize_region('Basel BL'));
        $this->assertStringStartsWith('unmapped:', $normalizer->normalize_region('Ablex'));
        $this->assertStringStartsWith('unmapped:', $normalizer->normalize_region('Absolute'));
        $this->assertStringStartsWith('unmapped:', $normalizer->normalize_region('Neuchatel'));

        $service = $this->wooService();
        $bucket = new \ReflectionMethod(DailyBfSalesEmail::class, 'regionDisplayBucket');
        $bucket->setAccessible(true);
        $this->assertSame('Basel', $bucket->invoke($service, 'BL'));
        $this->assertSame('Basel', $bucket->invoke($service, 'BS'));
        $this->assertSame('Basel', $bucket->invoke($service, 'BÂLE-CAMPAGNE'));
        $this->assertSame('Basel', $bucket->invoke($service, 'Basel-Landschaft'));
        $this->assertSame('Basel', $bucket->invoke($service, 'Basel BL'));
        $this->assertSame('Unknown', $bucket->invoke($service, 'Ablex'));
        $this->assertSame('Unknown', $bucket->invoke($service, 'Absolute'));
        $this->assertSame('Unknown', $bucket->invoke($service, 'Neuchatel'));
    }

    public function test_mixed_cart_counts_only_coupon_eligible_lines(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $GLOBALS['intersoccer_rr_bf_coupon_ids'] = ['BF' => 8801];
        $GLOBALS['intersoccer_rr_bf_coupon_limits'] = [
            8801 => [
                'product_ids' => [8101, 8202],
                'excluded_product_ids' => [],
                'product_categories' => [],
                'excluded_product_categories' => [],
            ],
        ];
        $GLOBALS['intersoccer_rr_bf_coupon_product_checks'] = 0;
        $this->stubCouponProducts([
            8101 => new DailyBfCouponProductStub(8101, 0),
            8109 => new DailyBfCouponProductStub(8109, 0),
            8202 => new DailyBfCouponProductStub(8202, 8300),
            8300 => new DailyBfCouponProductStub(8300, 0),
        ]);
        $GLOBALS['intersoccer_test_post_parents'] = [9202 => 9300];
        $this->stubWpmlProductIds(
            [9101 => 8101, 9300 => 8300],
            [9202 => 8202]
        );
        $paid = (string) $this->unix('2026-11-28 10:00:00');
        $this->wpdb->orders = [
            [
                'id' => 77101,
                'post_date' => '2026-11-28 10:00:00',
                'date_paid' => $paid,
                'coupons' => ['BF'],
                'items' => [
                    $this->item(771011, 'Eligible Course', 8101, 0, 2, '20.00', '20.00', '0.00'),
                    $this->item(771012, 'Ineligible Camp', 8109, 0, 5, '50.00', '50.00', '0.00'),
                ],
            ],
            [
                'id' => 77102,
                'post_date' => '2026-11-28 11:00:00',
                'date_paid' => $paid,
                'items' => [
                    $this->item(771021, 'Paid Course', 8101, 0, 1, '10.00', '10.00', '0.00'),
                ],
            ],
            [
                'id' => 77103,
                'post_date' => '2026-11-28 12:00:00',
                'date_paid' => $paid,
                'coupons' => ['PLAY25'],
                'items' => [
                    $this->item(771031, 'Play Course', 8101, 0, 3, '30.00', '30.00', '0.00'),
                ],
            ],
            [
                'id' => 77104,
                'post_date' => '2026-11-28 13:00:00',
                'date_paid' => $paid,
                'items' => [
                    $this->item(771041, 'Translated Course', 9101, 0, 4, '40.00', '40.00', '0.00'),
                ],
            ],
            [
                'id' => 77105,
                'post_date' => '2026-11-28 14:00:00',
                'date_paid' => $paid,
                'coupons' => ['BF'],
                'items' => [
                    $this->item(771051, 'Variation Course', 9300, 9202, 2, '16.00', '16.00', '0.00'),
                ],
            ],
            [
                'id' => 77106,
                'post_date' => '2026-11-28 15:00:00',
                'date_paid' => $paid,
                'coupons' => ['BF'],
                'items' => [
                    $this->item(771061, 'Dropped Camp', 8109, 0, 7, '70.00', '70.00', '0.00'),
                ],
            ],
        ];
        $this->wpdb->itemMeta = [
            771011 => ['Season' => 'Winter', '_intersoccer_canonical_activity_type' => 'course'],
            771012 => ['Season' => 'Summer', '_intersoccer_canonical_activity_type' => 'camp'],
            771021 => ['Season' => 'Winter', '_intersoccer_canonical_activity_type' => 'course'],
            771031 => ['Season' => 'Winter', '_intersoccer_canonical_activity_type' => 'course'],
            771041 => ['Season' => 'Winter', '_intersoccer_canonical_activity_type' => 'course'],
            771051 => ['Season' => 'Winter', '_intersoccer_canonical_activity_type' => 'course'],
            771061 => ['Season' => 'Summer', '_intersoccer_canonical_activity_type' => 'camp'],
        ];

        $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        $this->assertSame(12, $this->summaryQuantity($digest['daily']));
        $this->assertSame(12, $this->summaryQuantity($digest['campaign']));
        $this->assertEqualsWithDelta(116.0, (float) $digest['daily']['net_inc_vat'], 0.001);
        $this->assertEqualsWithDelta(116.0, (float) $digest['campaign']['net_inc_vat'], 0.001);
        $this->assertSame(5, (int) $digest['daily']['order_count']);
        $this->assertGreaterThan(0, (int) $GLOBALS['intersoccer_rr_bf_coupon_product_checks']);

        $booked = [];
        foreach ($digest['booking_lines'] as $line) {
            $booked[] = (string) $line['product'];
        }
        sort($booked);
        $this->assertSame(
            ['Eligible Course', 'Paid Course', 'Play Course', 'Translated Course', 'Variation Course'],
            $booked
        );

        $orderNets = [];
        foreach ($digest['daily_orders'] as $order) {
            $orderNets[(string) $order['order_number']] = (float) $order['net_inc_vat'];
        }
        $this->assertEqualsWithDelta(20.0, $orderNets['77101'], 0.001);
        $this->assertArrayNotHasKey('77106', $orderNets);

        $couponQty = [];
        $workbookQty = 0;
        foreach ($digest['workbook']['lines'] as $line) {
            $number = (string) $line['order_number'];
            $couponQty[$number] = (int) ($couponQty[$number] ?? 0) + (int) $line['coupon_qty'];
            $workbookQty += (int) $line['quantity'];
        }
        $this->assertSame(12, $workbookQty);
        $this->assertSame(2, $couponQty['77101']);
        $this->assertSame(0, $couponQty['77102']);
        $this->assertSame(0, $couponQty['77103']);
        $this->assertSame(0, $couponQty['77104']);
        $this->assertSame(2, $couponQty['77105']);
        $this->assertArrayNotHasKey('77106', $couponQty);

        $workbookProducts = [];
        foreach ($digest['workbook']['orders'] as $order) {
            $workbookProducts[(string) $order['order_number']] = (string) $order['products'];
        }
        $this->assertSame('2× Eligible Course', $workbookProducts['77101']);
        $this->assertStringNotContainsString('Ineligible Camp', $workbookProducts['77101']);
        $this->assertSame('2× Variation Course', $workbookProducts['77105']);

        $html = $service->renderHtml($digest);
        $bookings = $this->htmlSection($html, '<h3>Bookings</h3>', '<h3>Regions</h3>');
        $this->assertStringContainsString('Eligible Course', $bookings);
        $this->assertStringContainsString('Translated Course', $bookings);
        $this->assertStringContainsString('Variation Course', $bookings);
        $this->assertStringNotContainsString('Ineligible Camp', $bookings);
        $this->assertStringNotContainsString('Dropped Camp', $bookings);
        $season = $this->htmlSection($html, '<h3>Season and type</h3>', '<h3>Products</h3>');
        $this->assertStringContainsString('Spring Courses', $season);
        $this->assertStringNotContainsString('Spring/Summer Courses', $html);
    }

    public function test_excluded_variation_is_not_kept_through_its_parent(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $GLOBALS['intersoccer_rr_bf_coupon_ids'] = ['BF' => 8802];
        $GLOBALS['intersoccer_rr_bf_coupon_limits'] = [
            8802 => [
                'product_ids' => [],
                'excluded_product_ids' => [8203],
                'product_categories' => [],
                'excluded_product_categories' => [],
            ],
        ];
        $this->stubCouponProducts([
            8101 => new DailyBfCouponProductStub(8101, 0),
            8203 => new DailyBfCouponProductStub(8203, 8301),
            8301 => new DailyBfCouponProductStub(8301, 0),
        ]);
        $GLOBALS['intersoccer_test_post_parents'] = [9203 => 9301];
        $this->stubWpmlProductIds(
            [9301 => 8301],
            [9203 => 8203]
        );
        $paid = (string) $this->unix('2026-11-28 10:00:00');
        $this->wpdb->orders = [[
            'id' => 77201,
            'post_date' => '2026-11-28 10:00:00',
            'date_paid' => $paid,
            'coupons' => ['BF'],
            'items' => [
                $this->item(772011, 'Kept Course', 8101, 0, 1, '10.00', '10.00', '0.00'),
                $this->item(772012, 'Excluded Variation', 9301, 9203, 4, '40.00', '40.00', '0.00'),
            ],
        ]];
        $this->wpdb->itemMeta = [
            772011 => ['Season' => 'Winter', '_intersoccer_canonical_activity_type' => 'course'],
            772012 => ['Season' => 'Winter', '_intersoccer_canonical_activity_type' => 'course'],
        ];

        $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        $this->assertSame(1, $this->summaryQuantity($digest['daily']));
        $this->assertEqualsWithDelta(10.0, (float) $digest['daily']['net_inc_vat'], 0.001);
        $names = [];
        foreach ($digest['booking_lines'] as $line) {
            $names[] = (string) $line['product'];
        }
        $this->assertSame(['Kept Course'], $names);
        $couponQty = 0;
        foreach ($digest['workbook']['lines'] as $line) {
            $couponQty += (int) $line['coupon_qty'];
        }
        $this->assertSame(1, $couponQty);
        $products = (string) $digest['workbook']['orders'][0]['products'];
        $this->assertSame('1× Kept Course', $products);
        $this->assertStringNotContainsString('Excluded Variation', $products);
    }

    public function test_excluded_variation_of_listed_parent_is_kept_when_order_used_coupon(): void {
        $service = $this->installParentListedCoupon();
        $this->seedParentListedOrder(77511, 'bf', 9401, 9402, 'Excluded Variation', 3, '24.00', '30.00');

        $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        $this->assertSame(['Excluded Variation'], $this->bookingProductNames($digest));
        $this->assertSame(3, $this->summaryQuantity($digest['daily']));
        $this->assertSame(3, $this->workbookCouponQuantity($digest));
    }

    public function test_excluded_variation_of_listed_parent_is_dropped_when_line_was_not_discounted(): void {
        $service = $this->installParentListedCoupon();
        $this->seedParentListedOrder(77514, 'bf', 9401, 9402, 'Excluded Variation', 3, '30.00', '30.00');

        $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        $this->assertSame([], $this->bookingProductNames($digest));
        $this->assertSame(0, $this->summaryQuantity($digest['daily']));
        $this->assertSame(0, $this->workbookCouponQuantity($digest));
    }

    public function test_excluded_variation_of_listed_parent_is_kept_when_line_was_discounted(): void {
        $service = $this->installParentListedCoupon();
        $this->seedParentListedOrder(77515, 'BF', 9401, 9402, 'Excluded Variation', 2, '16.00', '20.00');

        $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        $this->assertSame(['Excluded Variation'], $this->bookingProductNames($digest));
        $this->assertSame(2, $this->summaryQuantity($digest['daily']));
        $this->assertSame(2, $this->workbookCouponQuantity($digest));
    }

    public function test_excluded_variation_of_listed_parent_is_dropped_without_coupon(): void {
        $service = $this->installParentListedCoupon();
        $this->seedParentListedOrder(77512, '', 9401, 9402, 'Excluded Variation', 3, '30.00');

        $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        $this->assertSame([], $this->bookingProductNames($digest));
        $this->assertSame(0, $this->summaryQuantity($digest['daily']));
        $this->assertSame(0, $this->workbookCouponQuantity($digest));
    }

    public function test_uncovered_product_is_dropped_when_order_used_coupon(): void {
        $service = $this->installParentListedCoupon();
        $this->seedParentListedOrder(77513, 'BF', 8409, 0, 'Uncovered Product', 4, '40.00');

        $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        $this->assertSame([], $this->bookingProductNames($digest));
        $this->assertSame(0, $this->summaryQuantity($digest['daily']));
        $this->assertSame(0, $this->workbookCouponQuantity($digest));
    }

    public function test_unrestricted_coupon_counts_every_line_and_logs_once(): void {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $GLOBALS['intersoccer_rr_bf_coupon_ids'] = ['BF' => 8803];
        $GLOBALS['intersoccer_rr_bf_coupon_limits'] = [
            8803 => [
                'product_ids' => [],
                'excluded_product_ids' => [],
                'product_categories' => [],
                'excluded_product_categories' => [],
            ],
        ];
        $GLOBALS['intersoccer_rr_bf_coupon_product_checks'] = 0;
        $this->stubCouponProducts([
            8101 => new DailyBfCouponProductStub(8101, 0),
            8109 => new DailyBfCouponProductStub(8109, 0),
        ]);
        $paid = (string) $this->unix('2026-11-28 10:00:00');
        $this->wpdb->orders = [[
            'id' => 77301,
            'post_date' => '2026-11-28 10:00:00',
            'date_paid' => $paid,
            'coupons' => ['BF'],
            'items' => [
                $this->item(773011, 'Open Course', 8101, 0, 2, '20.00', '20.00', '0.00'),
                $this->item(773012, 'Open Camp', 8109, 0, 5, '50.00', '50.00', '0.00'),
            ],
        ]];
        $this->wpdb->itemMeta = [
            773011 => ['Season' => 'Winter', '_intersoccer_canonical_activity_type' => 'course'],
            773012 => ['Season' => 'Summer', '_intersoccer_canonical_activity_type' => 'camp'],
        ];

        $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        $this->assertSame(7, $this->summaryQuantity($digest['daily']));
        $this->assertSame(7, $this->summaryQuantity($digest['campaign']));
        $this->assertEqualsWithDelta(70.0, (float) $digest['daily']['net_inc_vat'], 0.001);
        $this->assertSame(0, (int) $GLOBALS['intersoccer_rr_bf_coupon_product_checks']);
        $names = [];
        foreach ($digest['booking_lines'] as $line) {
            $names[] = (string) $line['product'];
        }
        sort($names);
        $this->assertSame(['Open Camp', 'Open Course'], $names);
        $couponQty = 0;
        foreach ($digest['workbook']['lines'] as $line) {
            $couponQty += (int) $line['coupon_qty'];
        }
        $this->assertSame(7, $couponQty);
        $notes = 0;
        foreach ($this->logger->entries as $entry) {
            $reason = (isset($entry['context']['reason'])) ? (string) $entry['context']['reason'] : '';
            if ($reason === 'coupon_unrestricted') {
                $notes++;
            }
        }
        $this->assertSame(1, $notes);
    }

    public function test_translated_line_maps_through_the_translation_table_when_wpml_is_not_loaded(): void {
        $this->assertFalse(function_exists('wpml_object_id'));
        $this->assertFalse((bool) has_filter('wpml_object_id'));
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $GLOBALS['intersoccer_rr_bf_coupon_ids'] = ['BF' => 8804];
        $GLOBALS['intersoccer_rr_bf_coupon_limits'] = [
            8804 => [
                'product_ids' => [8101, 8300],
                'excluded_product_ids' => [],
                'product_categories' => [],
                'excluded_product_categories' => [],
            ],
        ];
        $this->stubCouponProducts([
            8101 => new DailyBfCouponProductStub(8101, 0),
            8202 => new DailyBfCouponProductStub(8202, 8300),
            8300 => new DailyBfCouponProductStub(8300, 0),
            9202 => new DailyBfCouponProductStub(9202, 9300),
            9300 => new DailyBfCouponProductStub(9300, 0),
        ]);
        $GLOBALS['intersoccer_test_post_parents'] = [9202 => 9300];
        $this->wpdb->translationRows = [
            [
                'element_id' => 9101,
                'element_type' => 'post_product',
                'trid' => 610,
                'source_language_code' => 'fr',
            ],
            [
                'element_id' => 8101,
                'element_type' => 'post_product',
                'trid' => 610,
                'source_language_code' => null,
            ],
            [
                'element_id' => 9101,
                'element_type' => 'post_product_variation',
                'trid' => 699,
                'source_language_code' => 'de',
            ],
            [
                'element_id' => 6666,
                'element_type' => 'post_product_variation',
                'trid' => 699,
                'source_language_code' => null,
            ],
            [
                'element_id' => 9300,
                'element_type' => 'post_product',
                'trid' => 611,
                'source_language_code' => 'fr',
            ],
            [
                'element_id' => 8300,
                'element_type' => 'post_product',
                'trid' => 611,
                'source_language_code' => null,
            ],
            [
                'element_id' => 9202,
                'element_type' => 'post_product_variation',
                'trid' => 612,
                'source_language_code' => 'de',
            ],
            [
                'element_id' => 8202,
                'element_type' => 'post_product_variation',
                'trid' => 612,
                'source_language_code' => null,
            ],
        ];
        $paid = (string) $this->unix('2026-11-28 10:00:00');
        $this->wpdb->orders = [
            [
                'id' => 77401,
                'post_date' => '2026-11-28 10:00:00',
                'date_paid' => $paid,
                'coupons' => ['BF'],
                'items' => [
                    $this->item(774011, 'Translated Course', 9101, 0, 3, '30.00', '30.00', '0.00'),
                ],
            ],
            [
                'id' => 77402,
                'post_date' => '2026-11-28 11:00:00',
                'date_paid' => $paid,
                'coupons' => ['BF'],
                'items' => [
                    $this->item(774021, 'Translated Variation', 9300, 9202, 2, '16.00', '16.00', '0.00'),
                ],
            ],
        ];
        $this->wpdb->itemMeta = [
            774011 => ['Season' => 'Winter', '_intersoccer_canonical_activity_type' => 'course'],
            774021 => ['Season' => 'Winter', '_intersoccer_canonical_activity_type' => 'course'],
        ];

        $digest = $service->buildDigest($this->zurich('2026-11-29 08:00:00'));
        $this->assertSame(5, $this->summaryQuantity($digest['daily']));
        $this->assertSame(5, $this->summaryQuantity($digest['campaign']));
        $booked = [];
        foreach ($digest['booking_lines'] as $line) {
            $booked[] = (string) $line['product'];
        }
        sort($booked);
        $this->assertSame(['Translated Course', 'Translated Variation'], $booked);
        $couponQty = [];
        foreach ($digest['workbook']['lines'] as $line) {
            $number = (string) $line['order_number'];
            $couponQty[$number] = (int) ($couponQty[$number] ?? 0) + (int) $line['coupon_qty'];
        }
        $this->assertSame(3, $couponQty['77401']);
        $this->assertSame(2, $couponQty['77402']);

        $sawTrid = false;
        $sawOriginal = false;
        foreach ($this->wpdb->queries as $query) {
            if (strpos($query, 'icl_translations') === false) {
                continue;
            }
            if (strpos($query, 'SELECT trid') !== false && strpos($query, 'post_product') !== false) {
                $sawTrid = true;
            }
            if (strpos($query, 'source_language_code IS NULL') !== false) {
                $sawOriginal = true;
            }
        }
        $this->assertTrue($sawTrid);
        $this->assertTrue($sawOriginal);
    }

    /**
     * Product list holds the default-language parent. The variation of that
     * parent is excluded. Translated line ids map back through the translation
     * table; the list does not contain those translated ids.
     */
    private function installParentListedCoupon(): DailyBfSalesEmail {
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $GLOBALS['intersoccer_rr_bf_coupon_ids'] = ['BF' => 8811];
        $GLOBALS['intersoccer_rr_bf_coupon_limits'] = [
            8811 => [
                'product_ids' => [8401],
                'excluded_product_ids' => [8402],
                'product_categories' => [],
                'excluded_product_categories' => [],
            ],
        ];
        $this->stubCouponProducts([
            8401 => new DailyBfCouponProductStub(8401, 0),
            8402 => new DailyBfCouponProductStub(8402, 8401),
            8409 => new DailyBfCouponProductStub(8409, 0),
        ]);
        $GLOBALS['intersoccer_test_post_parents'] = [9402 => 9401];
        $this->wpdb->translationRows = [
            [
                'element_id' => 9401,
                'element_type' => 'post_product',
                'trid' => 701,
                'source_language_code' => 'fr',
            ],
            [
                'element_id' => 8401,
                'element_type' => 'post_product',
                'trid' => 701,
                'source_language_code' => null,
            ],
            [
                'element_id' => 9402,
                'element_type' => 'post_product_variation',
                'trid' => 702,
                'source_language_code' => 'fr',
            ],
            [
                'element_id' => 8402,
                'element_type' => 'post_product_variation',
                'trid' => 702,
                'source_language_code' => null,
            ],
        ];
        return $service;
    }

    /**
     * @param int         $orderId
     * @param string      $couponCode Empty when the order applied no coupon.
     * @param int         $productId
     * @param int         $variationId
     * @param string      $name
     * @param int         $qty
     * @param string      $amount    Order-item total.
     * @param string|null $subtotal  Order-item subtotal. Same as the total when omitted.
     */
    private function seedParentListedOrder($orderId, $couponCode, $productId, $variationId, $name, $qty, $amount, $subtotal = null): void {
        $orderId = (int) $orderId;
        $itemId = $orderId * 10 + 1;
        if ($subtotal === null || $subtotal === '') {
            $subtotal = $amount;
        }
        $paid = (string) $this->unix('2026-11-28 10:00:00');
        $order = [
            'id' => $orderId,
            'post_date' => '2026-11-28 10:00:00',
            'date_paid' => $paid,
            'items' => [
                $this->item($itemId, $name, $productId, $variationId, $qty, $subtotal, $amount, '0.00'),
            ],
        ];
        $couponCode = trim((string) $couponCode);
        if ($couponCode !== '') {
            $order['coupons'] = [$couponCode];
        }
        $this->wpdb->orders = [$order];
        $this->wpdb->itemMeta = [
            $itemId => ['Season' => 'Winter', '_intersoccer_canonical_activity_type' => 'course'],
        ];
        $this->stubWooLineTotalsFromOrders();
    }

    /**
     * Expose each fixture line through WooCommerce get_subtotal() and get_total().
     */
    private function stubWooLineTotalsFromOrders(): void {
        $byOrder = [];
        foreach ($this->wpdb->orders as $order) {
            $orderId = (int) ($order['id'] ?? 0);
            if ($orderId <= 0) {
                continue;
            }
            $lines = [];
            $items = (isset($order['items']) && is_array($order['items'])) ? $order['items'] : [];
            foreach ($items as $item) {
                $itemId = (int) ($item['id'] ?? 0);
                if ($itemId <= 0) {
                    continue;
                }
                $line = new \WC_Order_Item_Product($itemId);
                $line->set_subtotal($item['subtotal'] ?? 0);
                $line->set_total($item['total'] ?? 0);
                $lines[$itemId] = $line;
            }
            $byOrder[$orderId] = $lines;
        }
        $GLOBALS['intersoccer_test_wc_get_order_callback'] = static function ($orderId) use ($byOrder) {
            $orderId = (int) $orderId;
            if (!isset($byOrder[$orderId])) {
                return false;
            }
            return new class($orderId, $byOrder[$orderId]) {
                /** @var int */
                private $id;

                /** @var array<int,object> */
                private $items;

                /**
                 * @param int                $id
                 * @param array<int,object>  $items
                 */
                public function __construct($id, array $items) {
                    $this->id = (int) $id;
                    $this->items = $items;
                }

                /**
                 * @param int $itemId
                 * @return object|null
                 */
                public function get_item($itemId) {
                    $itemId = (int) $itemId;
                    return isset($this->items[$itemId]) ? $this->items[$itemId] : null;
                }

                /**
                 * @return string
                 */
                public function get_order_number() {
                    return (string) $this->id;
                }

                /**
                 * @param string $key
                 * @param bool   $single
                 * @return string
                 */
                public function get_meta($key, $single = true) {
                    return '';
                }
            };
        };
    }

    /**
     * @param array<string,mixed> $digest
     * @return array<int,string>
     */
    private function bookingProductNames(array $digest): array {
        $names = [];
        $lines = (isset($digest['booking_lines']) && is_array($digest['booking_lines'])) ? $digest['booking_lines'] : [];
        foreach ($lines as $line) {
            if (is_array($line)) {
                $names[] = (string) ($line['product'] ?? '');
            }
        }
        sort($names);
        return $names;
    }

    /**
     * @param array<string,mixed> $digest
     */
    private function workbookCouponQuantity(array $digest): int {
        $qty = 0;
        $lines = (isset($digest['workbook']['lines']) && is_array($digest['workbook']['lines']))
            ? $digest['workbook']['lines']
            : [];
        foreach ($lines as $line) {
            if (is_array($line)) {
                $qty += (int) ($line['coupon_qty'] ?? 0);
            }
        }
        return $qty;
    }

    /**
     * @param array<int,DailyBfCouponProductStub> $products
     */
    private function stubCouponProducts(array $products): void {
        $GLOBALS['intersoccer_test_wc_get_product_callback'] = static function ($id) use ($products) {
            $id = (int) $id;
            return isset($products[$id]) ? $products[$id] : false;
        };
    }

    /**
     * @param array<int,int> $products
     * @param array<int,int> $variations
     */
    private function stubWpmlProductIds(array $products, array $variations): void {
        $GLOBALS['intersoccer_test_apply_filters_callback'] = static function ($hook, $value, ...$args) use ($products, $variations) {
            if ($hook !== 'wpml_object_id') {
                return $value;
            }
            $type = isset($args[0]) ? (string) $args[0] : '';
            $id = (int) $value;
            if ($type === 'product' && isset($products[$id])) {
                return $products[$id];
            }
            if ($type === 'product_variation' && isset($variations[$id])) {
                return $variations[$id];
            }
            return $value;
        };
    }

    /**
     * @param array<string,mixed> $summary
     */
    private function summaryQuantity(array $summary): int {
        $qty = 0;
        $types = (isset($summary['types']) && is_array($summary['types'])) ? $summary['types'] : [];
        foreach ($types as $type) {
            if (is_array($type)) {
                $qty += (int) ($type['quantity'] ?? 0);
            }
        }
        return $qty;
    }

    private function columnA(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet): array {
        $values = [];
        $highest = (int) $sheet->getHighestDataRow();
        for ($row = 1; $row <= $highest; $row++) {
            $values[$row] = (string) $sheet->getCell('A' . $row)->getValue();
        }
        return $values;
    }

    /**
     * @param array<int,string> $column
     */
    private function rowIndex(array $column, string $label, int $start = 1): int {
        foreach ($column as $row => $value) {
            if ((int) $row < $start) {
                continue;
            }
            if ($value === $label) {
                return (int) $row;
            }
        }
        $this->fail('Missing row ' . $label);
    }

    private function assertNumericCell(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, string $cell, float $expected, string $format): void {
        $value = $sheet->getCell($cell);
        $this->assertSame('n', $value->getDataType(), $cell);
        $this->assertEqualsWithDelta($expected, (float) $value->getValue(), 0.000001, $cell);
        $this->assertSame($format, $sheet->getStyle($cell)->getNumberFormat()->getFormatCode(), $cell);
    }

    private function assertCalculated(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, string $cell, float $expected, string $format): void {
        $value = $sheet->getCell($cell);
        $this->assertSame('f', $value->getDataType(), $cell);
        $this->assertEqualsWithDelta($expected, (float) $value->getCalculatedValue(), 0.000001, $cell);
        $this->assertSame($format, $sheet->getStyle($cell)->getNumberFormat()->getFormatCode(), $cell);
    }

    private function assertSummaryStyle(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, string $cell, string $fill): void {
        $style = $sheet->getStyle($cell);
        $font = $style->getFont();
        $this->assertSame('Arial', $font->getName(), $cell);
        $this->assertSame(11.0, $font->getSize(), $cell);
        $this->assertTrue($font->getBold(), $cell);
        $this->assertSame('FF000000', $font->getColor()->getARGB(), $cell);
        $alignment = $style->getAlignment();
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER, $alignment->getHorizontal(), $cell);
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER, $alignment->getVertical(), $cell);
        $this->assertTrue($alignment->getWrapText(), $cell);
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, $style->getBorders()->getLeft()->getBorderStyle(), $cell);
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, $style->getBorders()->getRight()->getBorderStyle(), $cell);
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, $style->getBorders()->getTop()->getBorderStyle(), $cell);
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, $style->getBorders()->getBottom()->getBorderStyle(), $cell);
        if ($fill === '') {
            $this->assertSame(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_NONE, $style->getFill()->getFillType(), $cell);
            return;
        }
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, $style->getFill()->getFillType(), $cell);
        $this->assertSame($fill, $style->getFill()->getStartColor()->getARGB(), $cell);
    }

    private function sheetTextBlob(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet): string {
        $blob = '';
        $highestRow = (int) $sheet->getHighestDataRow();
        $highestColumn = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sheet->getHighestDataColumn());
        for ($row = 1; $row <= $highestRow; $row++) {
            for ($column = 1; $column <= $highestColumn; $column++) {
                $letter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($column);
                $blob .= '|' . (string) $sheet->getCell($letter . $row)->getFormattedValue();
            }
        }
        return $blob;
    }

    private function loadHposClassesWithUsageOff(): void {
        $GLOBALS['intersoccer_rr_bf_hpos_enabled'] = false;
        if (!class_exists('Automattic\\WooCommerce\\Internal\\DataStores\\Orders\\OrdersTableDataStore', false)) {
            eval('namespace Automattic\WooCommerce\Internal\DataStores\Orders; class OrdersTableDataStore {}');
        }
        if (!class_exists('Automattic\\WooCommerce\\Utilities\\OrderUtil', false)) {
            eval('namespace Automattic\WooCommerce\Utilities; class OrderUtil { public static function custom_orders_table_usage_is_enabled() { return !empty($GLOBALS["intersoccer_rr_bf_hpos_enabled"]); } }');
        }
    }

    private function bookingLabels(array $rows): array {
        $labels = [];
        foreach ($rows as $row) {
            $labels[] = (string) ($row['label'] ?? '');
        }
        sort($labels);
        return $labels;
    }

    private function htmlSection(string $html, string $start, string $end): string {
        $from = strpos($html, $start);
        $to = strpos($html, $end);
        $this->assertNotFalse($from, $start);
        $this->assertNotFalse($to, $end);
        $this->assertGreaterThan($from, $to);
        return substr($html, $from, $to - $from);
    }

    private function assertExpiryMorning(array $coupon, string $nowLocal, string $expected, bool $final, string $reportDate): void {
        $GLOBALS['intersoccer_rr_bf_wp_mail_log'] = [];
        $GLOBALS['intersoccer_test_option_store'] = [];
        $service = $this->enabledService($coupon, 'ops@example.com');
        $reason = $service->runScheduled($this->zurich($nowLocal));
        $this->assertSame($expected, $reason, $nowLocal);
        if ($expected !== 'sent') {
            $this->assertSame([], $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
            $this->assertSame([], $service->state()['sent_dates']);
            return;
        }
        $this->assertCount(1, $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        $subject = (string) $GLOBALS['intersoccer_rr_bf_wp_mail_log'][0]['subject'];
        $this->assertStringContainsString($reportDate, $subject);
        if ($final) {
            $this->assertStringStartsWith('Final ', $subject);
        } else {
            $this->assertStringNotContainsString('Final', $subject);
        }
        $this->assertArrayHasKey($reportDate, $service->state()['sent_dates']);
    }

    private function assertWindow(string $nowLocal, string $expected, bool $sends): void {
        $GLOBALS['intersoccer_rr_bf_wp_mail_log'] = [];
        $GLOBALS['intersoccer_test_option_store'] = [];
        $service = $this->enabledService($this->novemberCoupon(), 'ops@example.com');
        $reason = $service->runScheduled($this->zurich($nowLocal));
        $this->assertSame($expected, $reason, $nowLocal);
        if ($sends) {
            $this->assertCount(1, $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
        } else {
            $this->assertSame([], $GLOBALS['intersoccer_rr_bf_wp_mail_log']);
            $this->assertSame([], $service->state()['sent_dates']);
        }
    }

    private function assertProductLinesMatchTypes(array $summary): void {
        $byType = [];
        foreach ($summary['products'] as $product) {
            $key = $product['type'];
            if (!isset($byType[$key])) {
                $byType[$key] = ['net_ex_vat' => 0.0, 'net_inc_vat' => 0.0, 'quantity' => 0];
            }
            $byType[$key]['net_ex_vat'] += $product['net_ex_vat'];
            $byType[$key]['net_inc_vat'] += $product['net_inc_vat'];
            $byType[$key]['quantity'] += $product['quantity'];
        }
        foreach ($summary['types'] as $type) {
            $fromProducts = isset($byType[$type['key']]) ? $byType[$type['key']] : ['net_ex_vat' => 0.0, 'net_inc_vat' => 0.0, 'quantity' => 0];
            $this->assertSame($this->cents($type['net_ex_vat']), $this->cents($fromProducts['net_ex_vat']), $type['label']);
            $this->assertSame($this->cents($type['net_inc_vat']), $this->cents($fromProducts['net_inc_vat']), $type['label']);
            $this->assertSame((int) $type['quantity'], (int) $fromProducts['quantity'], $type['label']);
        }
    }

    private function installDisabledSampleSettings(): void {
        $GLOBALS['intersoccer_test_option_store'] = [
            DailyBfSalesEmail::OPTION_SETTINGS => [
                'enabled' => false,
                'recipients' => 'list@example.test',
                'send_time' => '08:00',
                'coupon_code' => 'BF',
                'campaign_start' => '2026-11-01',
            ],
            DailyBfSalesEmail::OPTION_STATE => [
                'sent_dates' => ['2026-10-01' => 1],
                'last_sent_at' => '2026-10-02 08:00',
                'last_result' => 'sent',
            ],
        ];
        $GLOBALS['intersoccer_rr_bf_coupon_ids'] = ['BF' => 4242];
        $GLOBALS['intersoccer_rr_bf_coupon_expiries'] = [
            4242 => new \DateTimeImmutable('2026-12-01 00:00:00', new \DateTimeZone('UTC')),
        ];
    }

    private function beginShopReadCounting(): void {
        $GLOBALS['intersoccer_rr_test_api_counting_enabled'] = true;
        $GLOBALS['intersoccer_rr_test_api_call_counts'] = [];
        $GLOBALS['intersoccer_rr_bf_db_counting'] = true;
        $GLOBALS['intersoccer_rr_bf_db_calls'] = 0;
        $GLOBALS['intersoccer_rr_bf_shop_counting'] = true;
        $GLOBALS['intersoccer_rr_bf_shop_calls'] = [];
        $GLOBALS['intersoccer_rr_bf_wc_coupon_calls'] = 0;
        $GLOBALS['intersoccer_rr_bf_coupon_lookup_calls'] = 0;
    }

    private function endShopReadCounting(): void {
        $GLOBALS['intersoccer_rr_bf_db_counting'] = false;
        $GLOBALS['intersoccer_rr_bf_shop_counting'] = false;
        unset($GLOBALS['intersoccer_rr_test_api_counting_enabled']);
    }

    /**
     * @return array<string,mixed>
     */
    private function invokeSampleDigest(DailyBfSalesEmail $service): array {
        $method = new \ReflectionMethod(DailyBfSalesEmail::class, 'sampleDigest');
        $method->setAccessible(true);
        $digest = $method->invoke($service);
        $this->assertIsArray($digest);
        return $digest;
    }

    private function assertNoAddressesLogged(): void {
        $blob = (string) json_encode($this->logger->entries);
        $this->assertFalse(strpos($blob, '@') !== false, $blob);
        $this->assertFalse(strpos($blob, 'example.com') !== false, $blob);
        $this->assertFalse(strpos($blob, 'example.test') !== false, $blob);
    }

    private function settingsOption(bool $enabled): array {
        return [
            'enabled' => $enabled,
            'recipients' => 'ops@example.com',
            'send_time' => '08:00',
            'coupon_code' => 'BF',
        ];
    }

    private function salesCronEvents(): array {
        $log = isset($GLOBALS['intersoccer_test_wp_schedule_event_log']) && is_array($GLOBALS['intersoccer_test_wp_schedule_event_log'])
            ? $GLOBALS['intersoccer_test_wp_schedule_event_log']
            : [];
        $events = [];
        foreach ($log as $entry) {
            if (is_array($entry) && ($entry['hook'] ?? '') === DailyBfSalesEmail::CRON_HOOK) {
                $events[] = $entry;
            }
        }
        return $events;
    }

    private function salesCronClears(): array {
        $log = isset($GLOBALS['intersoccer_test_wp_clear_scheduled_hook_log']) && is_array($GLOBALS['intersoccer_test_wp_clear_scheduled_hook_log'])
            ? $GLOBALS['intersoccer_test_wp_clear_scheduled_hook_log']
            : [];
        $clears = [];
        foreach ($log as $entry) {
            if (is_array($entry) && ($entry['hook'] ?? '') === DailyBfSalesEmail::CRON_HOOK) {
                $clears[] = $entry;
            }
        }
        return $clears;
    }

    private function assertActionRegistered(string $hook, string $method, int $acceptedArgs): void {
        $byPriority = $GLOBALS['intersoccer_test_wp_hooks']['actions'][$hook] ?? [];
        foreach ($byPriority as $callbacks) {
            if (!is_array($callbacks)) {
                continue;
            }
            foreach ($callbacks as $entry) {
                $callback = $entry['callback'] ?? null;
                if (!is_array($callback) || ($callback[1] ?? '') !== $method) {
                    continue;
                }
                $this->assertGreaterThanOrEqual($acceptedArgs, (int) ($entry['accepted_args'] ?? 0), $hook);
                return;
            }
        }
        $this->fail('Missing action ' . $hook . ' ' . $method);
    }

    private function pluginForDeactivation(): \InterSoccer\ReportsRosters\Core\Plugin {
        $class = new \ReflectionClass(\InterSoccer\ReportsRosters\Core\Plugin::class);
        $plugin = $class->newInstanceWithoutConstructor();
        $logger = new \InterSoccer\ReportsRosters\Core\Logger([
            'level' => 'emergency',
            'log_to_file' => false,
            'log_to_db' => false,
        ]);
        $this->setPluginProperty($plugin, 'logger', $logger);
        $this->setPluginProperty($plugin, 'database', new \InterSoccer\ReportsRosters\Core\Database($logger));
        $this->setPluginProperty($plugin, 'cache', new \InterSoccer\ReportsRosters\Services\CacheManager($logger));
        $this->setPluginProperty($plugin, 'plugin_path', dirname(__DIR__, 2) . DIRECTORY_SEPARATOR);
        return $plugin;
    }

    private function setPluginProperty($plugin, string $name, $value): void {
        $property = new \ReflectionProperty($plugin, $name);
        $property->setAccessible(true);
        $property->setValue($plugin, $value);
    }

    /**
     * A coupon row the publish-only lookup cannot see.
     *
     * @param string              $code
     * @param int                 $id
     * @param string              $status
     * @param string              $expiresLocal
     * @param array<string,array<int,int>>|null $limits
     */
    private function installCouponPost($code, $id, $status, $expiresLocal, $limits = null): void {
        if (!isset($GLOBALS['intersoccer_rr_bf_coupon_posts']) || !is_array($GLOBALS['intersoccer_rr_bf_coupon_posts'])) {
            $GLOBALS['intersoccer_rr_bf_coupon_posts'] = [];
        }
        $GLOBALS['intersoccer_rr_bf_coupon_posts'][] = [
            'code' => (string) $code,
            'id' => (int) $id,
            'status' => (string) $status,
        ];
        if (!isset($GLOBALS['intersoccer_rr_bf_coupon_expiries']) || !is_array($GLOBALS['intersoccer_rr_bf_coupon_expiries'])) {
            $GLOBALS['intersoccer_rr_bf_coupon_expiries'] = [];
        }
        $GLOBALS['intersoccer_rr_bf_coupon_expiries'][(int) $id] = new \DateTimeImmutable(
            $expiresLocal,
            new \DateTimeZone('Europe/Zurich')
        );
        if ($limits === null) {
            return;
        }
        if (!isset($GLOBALS['intersoccer_rr_bf_coupon_limits']) || !is_array($GLOBALS['intersoccer_rr_bf_coupon_limits'])) {
            $GLOBALS['intersoccer_rr_bf_coupon_limits'] = [];
        }
        $GLOBALS['intersoccer_rr_bf_coupon_limits'][(int) $id] = $limits;
    }

    private function installWooWindowSettings(string $code, string $campaignStart): void {
        $GLOBALS['intersoccer_test_option_store'][DailyBfSalesEmail::OPTION_SETTINGS] = [
            'enabled' => true,
            'recipients' => 'ops@example.com',
            'send_time' => '08:00',
            'coupon_code' => $code,
            'campaign_start' => $campaignStart,
        ];
    }

    private function seedSimplePaidOrder(): void {
        $this->wpdb->orders = [[
            'id' => 88001,
            'post_date' => '2026-11-28 10:00:00',
            'date_paid' => (string) $this->unix('2026-11-28 10:00:00'),
            'coupons' => ['BFTEST'],
            'items' => [
                $this->item(880011, 'Eligible Course', 8101, 0, 2, '20.00', '20.00', '0.00'),
            ],
        ]];
        $this->wpdb->itemMeta = [
            880011 => ['_intersoccer_canonical_activity_type' => 'course'],
        ];
    }

    private function enabledService(array $coupon, string $recipients): DailyBfSalesEmail {
        $GLOBALS['intersoccer_test_option_store'][DailyBfSalesEmail::OPTION_SETTINGS] = [
            'enabled' => true,
            'recipients' => $recipients,
            'send_time' => '08:00',
            'coupon_code' => 'BF',
            'campaign_start' => $this->campaignStartYmd($coupon),
        ];
        return $this->makeService($coupon);
    }

    private function makeService(array $coupon): DailyBfSalesEmail {
        $this->wpdb = new DailyBfSalesEmailFixtureWpdb();
        $database = $this->createMock(Database::class);
        $database->method('get_wpdb')->willReturn($this->wpdb);
        $this->reports = new FinancialReportService($this->logger, $database);
        $service = new DailyBfSalesEmail(
            $this->logger,
            $this->reports,
            function ($code) use ($coupon) {
                return $coupon;
            },
            new \DateTimeZone('Europe/Zurich')
        );
        $this->writeCampaignStart($coupon);
        return $service;
    }

    private function wooService(): DailyBfSalesEmail {
        $this->wpdb = new DailyBfSalesEmailFixtureWpdb();
        $database = $this->createMock(Database::class);
        $database->method('get_wpdb')->willReturn($this->wpdb);
        $this->reports = new FinancialReportService($this->logger, $database);
        return new DailyBfSalesEmail(
            $this->logger,
            $this->reports,
            null,
            new \DateTimeZone('Europe/Zurich')
        );
    }

    private function campaignStartYmd(array $coupon): string {
        if (!array_key_exists('start', $coupon)) {
            return '';
        }
        $start = $coupon['start'];
        if ($start instanceof \DateTimeInterface) {
            return DailyBfSalesEmail::zurichYmdFromTimestamp($start->getTimestamp());
        }
        if (is_int($start) || (is_string($start) && preg_match('/^\d+$/', (string) $start) === 1)) {
            $unix = (int) $start;
            if ($unix <= 0) {
                return '';
            }
            return DailyBfSalesEmail::zurichYmdFromTimestamp($unix);
        }
        return '';
    }

    private function writeCampaignStart(array $coupon): void {
        $ymd = $this->campaignStartYmd($coupon);
        if ($ymd === '') {
            return;
        }
        $key = DailyBfSalesEmail::OPTION_SETTINGS;
        $stored = (isset($GLOBALS['intersoccer_test_option_store'][$key]) && is_array($GLOBALS['intersoccer_test_option_store'][$key]))
            ? $GLOBALS['intersoccer_test_option_store'][$key]
            : [];
        $stored['campaign_start'] = $ymd;
        $GLOBALS['intersoccer_test_option_store'][$key] = $stored;
    }

    private function seedCatalogue(): void {
        $paid = function ($local) {
            return (string) $this->unix($local);
        };
        $this->wpdb->orders = [
            [
                'id' => 501,
                'post_date' => '2026-11-28 10:00:00',
                'date_paid' => $paid('2026-11-28 10:00:00'),
                'items' => [
                    $this->item(5011, 'Alpine Camp Week', 100, 1001, 2, '200.00', '200.00', '15.40'),
                    $this->item(5012, 'Lake Course', 200, 2001, 1, '80.00', '50.00', '4.05'),
                ],
            ],
            [
                'id' => 502,
                'post_date' => '2026-11-28 11:00:00',
                'date_paid' => $paid('2026-11-28 11:00:00'),
                'items' => [
                    $this->item(5021, 'Alpine Camp Week', 100, 1001, 1, '100.00', '100.00', '7.70'),
                    $this->item(5022, 'Extra Session', 300, 0, 1, '10.00', '10.00', '0.77'),
                ],
            ],
            [
                'id' => 503,
                'post_date' => '2026-11-28 12:00:00',
                'date_paid' => '',
                'items' => [
                    $this->item(5031, 'City Birthday', 400, 4001, 1, '60.00', '60.00', '4.86'),
                ],
            ],
            [
                'id' => 504,
                'post_date' => '2026-10-01 09:00:00',
                'date_paid' => $paid('2026-11-28 15:00:00'),
                'items' => [
                    $this->item(5041, 'Regional Tournament', 500, 5001, 1, '25.00', '25.00', '2.03'),
                ],
            ],
            [
                'id' => 505,
                'post_date' => '2026-11-28 10:00:00',
                'date_paid' => $paid('2026-11-27 10:00:00'),
                'items' => [
                    $this->item(5051, 'Excluded Camp', 600, 6001, 1, '999.00', '999.00', '0.00'),
                ],
            ],
            [
                'id' => 506,
                'post_date' => '2026-11-29 09:00:00',
                'date_paid' => $paid('2026-11-29 09:00:00'),
                'items' => [
                    $this->item(5061, 'Alpine Camp Day', 100, 1002, 1, '40.00', '40.00', '3.08'),
                ],
            ],
        ];
        $this->wpdb->itemMeta = [
            5011 => [
                '_intersoccer_canonical_activity_type' => 'camp',
                'Attendee Name' => 'Secret Child',
            ],
            5012 => ['_intersoccer_canonical_activity_type' => 'course'],
            5021 => ['_intersoccer_canonical_activity_type' => 'camp'],
            5022 => ['_intersoccer_canonical_activity_type' => 'other'],
            5031 => ['_intersoccer_canonical_activity_type' => 'birthday'],
            5041 => ['_intersoccer_canonical_activity_type' => 'tournament'],
            5051 => ['_intersoccer_canonical_activity_type' => 'camp'],
            5061 => ['_intersoccer_canonical_activity_type' => 'camp'],
        ];
        \InterSoccerRRTestMeta::$data[501]['_billing_email'] = 'secret-buyer@example.com';
    }

    private function seedExpiryDayOrder(): void {
        $this->wpdb->orders[] = [
            'id' => 507,
            'post_date' => '2026-11-30 09:00:00',
            'date_paid' => (string) $this->unix('2026-11-30 09:00:00'),
            'items' => [
                $this->item(5071, 'Closing Camp', 100, 1003, 1, '55.00', '55.00', '4.24'),
            ],
        ];
        $this->wpdb->itemMeta[5071] = [
            '_intersoccer_canonical_activity_type' => 'camp',
        ];
    }

    private function item($id, $name, $productId, $variationId, $qty, $subtotal, $total, $tax): array {
        return [
            'id' => $id,
            'name' => $name,
            'product_id' => $productId,
            'variation_id' => $variationId,
            'qty' => $qty,
            'subtotal' => $subtotal,
            'total' => $total,
            'tax' => $tax,
        ];
    }

    private function novemberCoupon(): array {
        return [
            'start' => $this->unix('2026-11-28 00:00:00'),
            'expires' => $this->unix('2026-11-30 23:59:59'),
        ];
    }

    private function unix(string $local): int {
        return $this->zurich($local)->getTimestamp();
    }

    private function zurich(string $local): \DateTimeImmutable {
        return new \DateTimeImmutable($local, new \DateTimeZone('Europe/Zurich'));
    }

    private function ymdFromUtc(string $local): string {
        $stamp = (new \DateTimeImmutable($local, new \DateTimeZone('UTC')))->getTimestamp();
        return DailyBfSalesEmail::zurichYmdFromTimestamp($stamp);
    }

    private function seasonByLabel(array $summary, string $label): array {
        return $this->rowByLabel(isset($summary['seasons']) ? $summary['seasons'] : [], $label, 'season');
    }

    private function seasonTypeByLabel(array $summary, string $label): array {
        return $this->rowByLabel(isset($summary['season_types']) ? $summary['season_types'] : [], $label, 'season and type');
    }

    private function rowByLabel(array $rows, string $label, string $kind): array {
        foreach ($rows as $row) {
            if (is_array($row) && ($row['label'] ?? '') === $label) {
                return $row;
            }
        }
        $this->fail('Missing ' . $kind . ' ' . $label);
    }

    private function regionByLabel(array $summary, string $label): array {
        $regions = isset($summary['regions']) && is_array($summary['regions']) ? $summary['regions'] : [];
        foreach ($regions as $region) {
            if (is_array($region) && ($region['label'] ?? '') === $label) {
                return $region;
            }
        }
        $this->fail('Missing region ' . $label);
    }

    private function typeByLabel(array $summary, string $label): array {
        foreach ($summary['types'] as $type) {
            if ($type['label'] === $label) {
                return $type;
            }
        }
        $this->fail('Missing product type ' . $label);
    }

    private function productByLabel(array $summary, string $label): array {
        foreach ($summary['products'] as $product) {
            if ($product['label'] === $label) {
                return $product;
            }
        }
        $this->fail('Missing product ' . $label);
    }

    private function cents(float $amount): string {
        return number_format($amount, 2, '.', '');
    }

    private function bookingSql(): string {
        foreach ($this->wpdb->queries as $query) {
            if (strpos($query, "post_type = 'shop_order'") !== false) {
                return $query;
            }
        }
        $this->fail('Booking query was not recorded');
    }
}
}
