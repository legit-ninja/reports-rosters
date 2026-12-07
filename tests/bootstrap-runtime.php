<?php
// ============================================================================
// WordPress Function Stubs - Defined BEFORE loading classes that use them
// ============================================================================

if (!function_exists('intersoccer_rr_test_api_call_count')) {
    function intersoccer_rr_test_api_call_count($name) {
        if (empty($GLOBALS['intersoccer_rr_test_api_counting_enabled'])) {
            return;
        }
        if (!isset($GLOBALS['intersoccer_rr_test_api_call_counts']) || !is_array($GLOBALS['intersoccer_rr_test_api_call_counts'])) {
            $GLOBALS['intersoccer_rr_test_api_call_counts'] = [];
        }
        $name = (string) $name;
        $GLOBALS['intersoccer_rr_test_api_call_counts'][$name] = (int) ($GLOBALS['intersoccer_rr_test_api_call_counts'][$name] ?? 0) + 1;
    }
}

if (!function_exists('intersoccer_rr_test_log_order_item_meta_write')) {
    /**
     * Test-only audit trail for order item meta writes (PHPUnit stubs).
     *
     * @param mixed $value
     */
    function intersoccer_rr_test_log_order_item_meta_write(int $item_id, string $meta_key, $value): void {
        if (!isset($GLOBALS['intersoccer_rr_test_log_order_item_meta_writes'])
            || !is_array($GLOBALS['intersoccer_rr_test_log_order_item_meta_writes'])) {
            $GLOBALS['intersoccer_rr_test_log_order_item_meta_writes'] = [];
        }
        $GLOBALS['intersoccer_rr_test_log_order_item_meta_writes'][] = [
            'item_id' => $item_id,
            'key' => $meta_key,
            'value' => $value,
        ];
    }
}

// Core WordPress functions
if (!function_exists('current_time')) {
    function current_time($type, $gmt = 0) {
        return ($type === 'mysql') ? date('Y-m-d H:i:s') : time();
    }
}

if (!function_exists('is_admin')) {
    function is_admin() {
        if (array_key_exists('intersoccer_test_is_admin', $GLOBALS)) {
            return (bool) $GLOBALS['intersoccer_test_is_admin'];
        }
        return false;
    }
}

if (!function_exists('intersoccer_test_store_wp_hook_callback')) {
    function intersoccer_test_store_wp_hook_callback($type, $hook, $callback, $priority, $accepted_args) {
        if (!isset($GLOBALS['intersoccer_test_wp_hooks'])) {
            $GLOBALS['intersoccer_test_wp_hooks'] = ['actions' => [], 'filters' => []];
        }
        $bucket = &$GLOBALS['intersoccer_test_wp_hooks'][$type][$hook][(int) $priority];
        $bucket[] = ['callback' => $callback, 'accepted_args' => (int) $accepted_args];
    }
}

if (!function_exists('intersoccer_test_wp_hook_should_run')) {
    function intersoccer_test_wp_hook_should_run($hook) {
        if (!empty($GLOBALS['intersoccer_test_emit_wp_hooks'])) {
            return true;
        }

        return is_string($hook) && str_starts_with($hook, 'intersoccer_pre_');
    }
}

if (!function_exists('intersoccer_test_run_wp_hooks')) {
    function intersoccer_test_run_wp_hooks($type, $hook, $initial_value, array $args) {
        if (!intersoccer_test_wp_hook_should_run($hook)
            || empty($GLOBALS['intersoccer_test_wp_hooks'][$type][$hook])) {
            return $initial_value;
        }
        $value = $initial_value;
        $by_priority = $GLOBALS['intersoccer_test_wp_hooks'][$type][$hook];
        ksort($by_priority);
        foreach ($by_priority as $callbacks) {
            foreach ($callbacks as $entry) {
                $callback = $entry['callback'];
                $accepted = max(1, (int) $entry['accepted_args']);
                if ($type === 'filters') {
                    if ($accepted <= 1) {
                        $value = call_user_func($callback, $value);
                    } else {
                        $call_args = array_merge([$value], array_slice($args, 0, $accepted - 1));
                        $value = call_user_func_array($callback, $call_args);
                    }
                } elseif ($accepted <= 0) {
                    call_user_func($callback);
                } else {
                    call_user_func_array($callback, array_slice($args, 0, $accepted));
                }
            }
        }
        return $value;
    }
}

if (!function_exists('add_action')) {
    function add_action($hook, $callback, $priority = 10, $accepted_args = 1) {
        if (!empty($GLOBALS['intersoccer_test_capture_action_registrations'])) {
            $GLOBALS['intersoccer_test_action_registrations'][] = [
                'hook' => $hook,
                'priority' => $priority,
                'accepted_args' => (int) $accepted_args,
            ];
        }
        intersoccer_test_store_wp_hook_callback('actions', $hook, $callback, $priority, $accepted_args);
        return true;
    }
}

if (!function_exists('add_filter')) {
    function add_filter($hook, $callback, $priority = 10, $accepted_args = 1) {
        intersoccer_test_store_wp_hook_callback('filters', $hook, $callback, $priority, $accepted_args);
        return true;
    }
}

if (!function_exists('remove_action')) {
    function remove_action($hook, $callback, $priority = 10) {
        if (empty($GLOBALS['intersoccer_test_wp_hooks']['actions'][$hook][(int) $priority])) {
            return false;
        }
        $bucket = &$GLOBALS['intersoccer_test_wp_hooks']['actions'][$hook][(int) $priority];
        foreach ($bucket as $i => $entry) {
            if (($entry['callback'] ?? null) === $callback) {
                unset($bucket[$i]);
                $bucket = array_values($bucket);
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('remove_filter')) {
    function remove_filter($hook, $callback, $priority = 10) {
        if (empty($GLOBALS['intersoccer_test_wp_hooks']['filters'][$hook][(int) $priority])) {
            return false;
        }
        $bucket = &$GLOBALS['intersoccer_test_wp_hooks']['filters'][$hook][(int) $priority];
        foreach ($bucket as $i => $entry) {
            if (($entry['callback'] ?? null) === $callback) {
                unset($bucket[$i]);
                $bucket = array_values($bucket);
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('do_action')) {
    function do_action($hook, ...$args) {
        if (!isset($GLOBALS['intersoccer_test_did_action_counts'])
            || !is_array($GLOBALS['intersoccer_test_did_action_counts'])) {
            $GLOBALS['intersoccer_test_did_action_counts'] = [];
        }
        $GLOBALS['intersoccer_test_did_action_counts'][$hook] =
            (int) ($GLOBALS['intersoccer_test_did_action_counts'][$hook] ?? 0) + 1;
        intersoccer_test_run_wp_hooks('actions', $hook, null, $args);
    }
}

if (!function_exists('did_action')) {
    function did_action($hook, $callback = null) {
        if ($callback !== null) {
            return false;
        }
        return (int) ($GLOBALS['intersoccer_test_did_action_counts'][$hook] ?? 0);
    }
}

if (!function_exists('apply_filters')) {
    function apply_filters($hook, $value, ...$args) {
        if ($hook === 'intersoccer_can_view_medical' || $hook === 'intersoccer_can_view_dob') {
            $hook_callbacks = [];
            if (!empty($GLOBALS['intersoccer_rr_hook_test_filters'][$hook])
                && is_array($GLOBALS['intersoccer_rr_hook_test_filters'][$hook])) {
                $hook_callbacks = $GLOBALS['intersoccer_rr_hook_test_filters'][$hook];
            } elseif (!empty($GLOBALS['intersoccer_medical_access_test_filters'])
                && is_array($GLOBALS['intersoccer_medical_access_test_filters'])) {
                $hook_callbacks = $GLOBALS['intersoccer_medical_access_test_filters'];
            }
            foreach ($hook_callbacks as $callback) {
                if (is_callable($callback)) {
                    $value = $callback($value, ...$args);
                }
            }
        }
        if (!empty($GLOBALS['intersoccer_test_apply_filters_callback'])
            && is_callable($GLOBALS['intersoccer_test_apply_filters_callback'])) {
            $value = $GLOBALS['intersoccer_test_apply_filters_callback']($hook, $value, ...$args);
        }
        return intersoccer_test_run_wp_hooks('filters', $hook, $value, $args);
    }
}

if (!function_exists('has_action')) {
    function has_action($hook, $callback = false) { return false; }
}

if (!function_exists('has_filter')) {
    function has_filter($hook, $callback = false) { return false; }
}

if (!function_exists('get_bloginfo')) {
    function get_bloginfo($show = '', $filter = 'raw') { return '6.0'; }
}

if (!function_exists('wpml_get_default_language')) {
    function wpml_get_default_language() {
        return apply_filters('wpml_default_language', 'en');
    }
}

if (!function_exists('wpml_get_current_language')) {
    function wpml_get_current_language() {
        $filtered = apply_filters('wpml_current_language', null);
        if (is_string($filtered) && $filtered !== '') {
            return $filtered;
        }

        return (string) ($GLOBALS['intersoccer_test_wpml_current_language'] ?? 'en');
    }
}

if (!function_exists('intersoccer_rr_test_wpml_language_for_term_lookup')) {
    function intersoccer_rr_test_wpml_language_for_term_lookup(): string {
        $filtered = apply_filters('wpml_current_language', null);
        if (is_string($filtered) && $filtered !== '') {
            return strtolower($filtered);
        }

        return strtolower((string) ($GLOBALS['intersoccer_test_wpml_current_language'] ?? 'en'));
    }
}

if (!function_exists('intersoccer_rr_test_term_matches_wpml_language')) {
    /**
     * @param object|array<string,mixed> $term
     */
    function intersoccer_rr_test_term_matches_wpml_language($term): bool {
        $current = intersoccer_rr_test_wpml_language_for_term_lookup();
        if ($current === '' || $current === 'all') {
            return true;
        }
        $row = is_object($term) ? $term : (object) $term;
        $term_lang = '';
        if (isset($row->wpml_lang) && is_string($row->wpml_lang) && $row->wpml_lang !== '') {
            $term_lang = strtolower($row->wpml_lang);
        } else {
            $term_id = (int) ($row->term_id ?? 0);
            $lang_map = $GLOBALS['intersoccer_test_term_languages'] ?? [];
            if ($term_id > 0 && isset($lang_map[$term_id])) {
                $term_lang = strtolower((string) $lang_map[$term_id]);
            }
        }
        if ($term_lang === '') {
            return true;
        }

        return substr($term_lang, 0, 2) === substr($current, 0, 2);
    }
}

if (function_exists('add_action')) {
    add_action(
        'wpml_switch_language',
        static function ($language_code) {
            $GLOBALS['intersoccer_test_wpml_current_language'] = (string) $language_code;
        },
        0,
        1
    );
}

// URL functions
if (!function_exists('admin_url')) {
    function admin_url($path = '', $scheme = 'admin') {
        return 'https://example.test/wp-admin/' . ltrim((string) $path, '/');
    }
}

if (!function_exists('home_url')) {
    function home_url($path = '', $scheme = null) {
        return 'https://example.test/' . ltrim((string) $path, '/');
    }
}

if (!function_exists('site_url')) {
    function site_url($path = '', $scheme = null) {
        return 'https://example.test/' . ltrim((string) $path, '/');
    }
}

if (!function_exists('content_url')) {
    function content_url($path = '') {
        return 'https://example.test/wp-content/' . ltrim((string) $path, '/');
    }
}

if (!function_exists('plugins_url')) {
    function plugins_url($path = '', $plugin = '') {
        return 'https://example.test/wp-content/plugins/' . ltrim((string) $path, '/');
    }
}

if (!function_exists('add_query_arg')) {
    function add_query_arg(...$args) {
        if (count($args) === 3) {
            $key = $args[0];
            $value = $args[1];
            $url = $args[2];
            $separator = (strpos($url, '?') === false) ? '?' : '&';
            return $url . $separator . urlencode($key) . '=' . urlencode($value);
        } elseif (count($args) === 2 && is_array($args[0])) {
            $url = $args[1];
            $params = $args[0];
            $separator = (strpos($url, '?') === false) ? '?' : '&';
            $query = http_build_query($params);
            return $url . $separator . $query;
        }
        return $args[0] ?? '';
    }
}

if (!function_exists('wp_nonce_url')) {
    function wp_nonce_url($actionurl, $action = -1, $name = '_wpnonce') {
        $nonce = wp_create_nonce($action);

        return add_query_arg($name, $nonce, $actionurl);
    }
}

// Plugin functions
if (!function_exists('plugin_dir_path')) {
    function plugin_dir_path($file) { return dirname($file) . '/'; }
}

if (!function_exists('plugin_dir_url')) {
    function plugin_dir_url($file) { return 'https://example.com/wp-content/plugins/'; }
}

if (!function_exists('plugin_basename')) {
    function plugin_basename($file) { return 'plugin/plugin.php'; }
}

if (!function_exists('is_plugin_active')) {
    function is_plugin_active($plugin) { return false; }
}

if (!function_exists('get_plugin_data')) {
    function get_plugin_data($plugin_file, $markup = true, $translate = true) {
        return ['Version' => '1.0.0', 'Name' => 'Test Plugin'];
    }
}

if (!function_exists('deactivate_plugins')) {
    function deactivate_plugins($plugins, $silent = false, $network_wide = null) { return null; }
}

if (!function_exists('register_activation_hook')) {
    function register_activation_hook($file, $function) { return true; }
}

if (!function_exists('register_deactivation_hook')) {
    function register_deactivation_hook($file, $function) { return true; }
}

// Options API
if (!function_exists('get_option')) {
    function get_option($option, $default = false) {
        if (function_exists('intersoccer_rr_bf_note_shop_call')) {
            intersoccer_rr_bf_note_shop_call('get_option');
        }
        if (isset($GLOBALS['intersoccer_test_option_store'])
            && is_array($GLOBALS['intersoccer_test_option_store'])
            && array_key_exists($option, $GLOBALS['intersoccer_test_option_store'])) {
            return $GLOBALS['intersoccer_test_option_store'][$option];
        }
        return $default;
    }
}

if (!function_exists('add_option')) {
    function add_option($option, $value, $deprecated = '', $autoload = 'yes') {
        do_action('add_option', $option, $value, $autoload);
        return true;
    }
}

if (!function_exists('update_option')) {
    function update_option($option, $value, $autoload = null) {
        if (isset($GLOBALS['intersoccer_test_option_store']) && is_array($GLOBALS['intersoccer_test_option_store'])) {
            $GLOBALS['intersoccer_test_option_store'][$option] = $value;
        }
        $old = get_option($option, null);
        do_action('update_option', $option, $old, $value);
        return true;
    }
}

if (!function_exists('delete_option')) {
    function delete_option($option) {
        intersoccer_rr_test_api_call_count('delete_option');
        return true;
    }
}

// Transients API
if (!function_exists('get_transient')) {
    function get_transient($transient) {
        intersoccer_rr_test_api_call_count('get_transient');
        return false;
    }
}

if (!function_exists('wp_using_ext_object_cache')) {
    function wp_using_ext_object_cache($using = null) {
        if ($using !== null) {
            $GLOBALS['intersoccer_test_using_ext_object_cache'] = (bool) $using;
        }
        return !empty($GLOBALS['intersoccer_test_using_ext_object_cache']);
    }
}

if (!function_exists('set_transient')) {
    function set_transient($transient, $value, $expiration = 0) {
        do_action('setted_transient', $transient, $value, $expiration);
        return true;
    }
}

if (!function_exists('delete_transient')) {
    function delete_transient($transient) {
        intersoccer_rr_test_api_call_count('delete_transient');
        return true;
    }
}

// Post meta functions
if (!class_exists('InterSoccerRRTestMeta')) {
    class InterSoccerRRTestMeta {
        public static $data = [];
        public static function reset() { self::$data = []; }
    }
}

if (!function_exists('taxonomy_exists')) {
    function taxonomy_exists($taxonomy) {
        if ($taxonomy === '') {
            return false;
        }
        $by_slug = $GLOBALS['intersoccer_test_terms_by_slug'] ?? [];
        if (!is_array($by_slug) || !isset($by_slug[$taxonomy]) || !is_array($by_slug[$taxonomy])) {
            return false;
        }

        return $by_slug[$taxonomy] !== [];
    }
}

if (!function_exists('get_term_by')) {
    function get_term_by($field, $value, $taxonomy = '') {
        if (isset($GLOBALS['intersoccer_test_get_term_by_call_count'])) {
            $GLOBALS['intersoccer_test_get_term_by_call_count']++;
        }
        if ($field === 'slug' && $taxonomy !== '') {
            $by_slug = $GLOBALS['intersoccer_test_terms_by_slug'] ?? [];
            if (isset($by_slug[$taxonomy])) {
                $slug_key = strtolower((string) $value);
                if (isset($by_slug[$taxonomy][$slug_key])) {
                    $row = $by_slug[$taxonomy][$slug_key];
                    $row_obj = is_object($row) ? $row : (object) $row;
                    if (!intersoccer_rr_test_term_matches_wpml_language($row_obj)) {
                        return false;
                    }
                    return $row_obj;
                }
            }
        }
        if ($field === 'name' && $taxonomy !== '') {
            $by_name = $GLOBALS['intersoccer_test_terms_by_name'] ?? [];
            if (isset($by_name[$taxonomy])) {
                $name_key = function_exists('mb_strtolower') ? mb_strtolower((string) $value) : strtolower((string) $value);
                if (isset($by_name[$taxonomy][$name_key])) {
                    $row = $by_name[$taxonomy][$name_key];
                    $row_obj = is_object($row) ? $row : (object) $row;
                    if (!intersoccer_rr_test_term_matches_wpml_language($row_obj)) {
                        return false;
                    }
                    return $row_obj;
                }
            }
        }
        return false;
    }
}

if (!function_exists('get_posts')) {
    function get_posts($args = []) {
        if (function_exists('intersoccer_rr_bf_note_shop_call')) {
            intersoccer_rr_bf_note_shop_call('get_posts');
        }
        if (isset($GLOBALS['intersoccer_test_get_posts_callback']) && is_callable($GLOBALS['intersoccer_test_get_posts_callback'])) {
            return $GLOBALS['intersoccer_test_get_posts_callback']($args);
        }
        if (isset($GLOBALS['intersoccer_test_get_posts_return']) && is_array($GLOBALS['intersoccer_test_get_posts_return'])) {
            return $GLOBALS['intersoccer_test_get_posts_return'];
        }
        return [];
    }
}

if (!function_exists('get_post_status')) {
    function get_post_status($post_id) {
        if (isset($GLOBALS['intersoccer_test_post_status'][(int) $post_id])) {
            return (string) $GLOBALS['intersoccer_test_post_status'][(int) $post_id];
        }
        return 'wc-completed';
    }
}

if (!function_exists('get_the_title')) {
    function get_the_title($post_id = 0) {
        intersoccer_rr_test_api_call_count('get_the_title');
        if (isset($GLOBALS['intersoccer_test_post_titles'][(int) $post_id])) {
            return (string) $GLOBALS['intersoccer_test_post_titles'][(int) $post_id];
        }
        return '';
    }
}

if (!function_exists('wp_get_post_parent_id')) {
    function wp_get_post_parent_id($post_id) {
        if (isset($GLOBALS['intersoccer_test_post_parents'][(int) $post_id])) {
            return (int) $GLOBALS['intersoccer_test_post_parents'][(int) $post_id];
        }
        return 0;
    }
}

if (!function_exists('get_edit_post_link')) {
    function get_edit_post_link($id = 0, $context = 'display') {
        $id = (int) $id;
        if (!isset($GLOBALS['intersoccer_test_edit_post_links'][$id])) {
            return '';
        }
        $url = $GLOBALS['intersoccer_test_edit_post_links'][$id];
        if (!is_string($url) || $url === '') {
            return '';
        }
        return $url;
    }
}

if (!function_exists('update_meta_cache')) {
    function update_meta_cache($object_type, $object_ids) {
        intersoccer_rr_test_api_call_count('update_meta_cache');
        return true;
    }
}

if (!function_exists('_prime_post_caches')) {
    function _prime_post_caches($ids, $update_term_cache = false, $update_meta_cache = false) {
        intersoccer_rr_test_api_call_count('_prime_post_caches');
        return true;
    }
}

if (!function_exists('update_object_term_cache')) {
    function update_object_term_cache($object_ids, $object_type) {
        return true;
    }
}

if (!function_exists('get_post_meta')) {
    function get_post_meta($post_id, $key = '', $single = false) {
        intersoccer_rr_test_api_call_count('get_post_meta');
        global $intersoccer_test_get_post_meta_call_count;
        if (isset($GLOBALS['intersoccer_test_get_post_meta_call_count'])) {
            $intersoccer_test_get_post_meta_call_count++;
        }
        if ($key !== '' && isset(InterSoccerRRTestMeta::$data[$post_id][$key])) {
            return $single ? InterSoccerRRTestMeta::$data[$post_id][$key] : [InterSoccerRRTestMeta::$data[$post_id][$key]];
        }
        return $single ? '' : [];
    }
}

if (!function_exists('wp_get_post_terms')) {
    function wp_get_post_terms($post_id, $taxonomy, $args = []) {
        $map = $GLOBALS['intersoccer_test_product_terms'][(int) $post_id][$taxonomy] ?? null;
        if (!is_array($map)) {
            return [];
        }
        $terms = [];
        foreach ($map as $row) {
            $terms[] = is_object($row) ? $row : (object) $row;
        }
        return $terms;
    }
}

if (!function_exists('get_the_terms')) {
    function get_the_terms($post_id, $taxonomy) {
        $terms = wp_get_post_terms($post_id, $taxonomy);
        return $terms === [] ? false : $terms;
    }
}

if (!function_exists('wc_get_product_terms')) {
    function wc_get_product_terms($product_id, $taxonomy, $args = []) {
        return wp_get_post_terms($product_id, $taxonomy, $args);
    }
}

if (!function_exists('update_post_meta')) {
    function update_post_meta($post_id, $key, $value, $prev_value = '') {
        if (!isset(InterSoccerRRTestMeta::$data[$post_id])) {
            InterSoccerRRTestMeta::$data[$post_id] = [];
        }
        InterSoccerRRTestMeta::$data[$post_id][$key] = $value;
        return true;
    }
}

if (!function_exists('delete_post_meta')) {
    function delete_post_meta($post_id, $key, $value = '') {
        unset(InterSoccerRRTestMeta::$data[$post_id][$key]);
        return true;
    }
}

if (!function_exists('add_post_meta')) {
    function add_post_meta($post_id, $meta_key, $meta_value, $unique = false) {
        return update_post_meta($post_id, $meta_key, $meta_value);
    }
}

// User meta functions
if (!function_exists('get_user_meta')) {
    function get_user_meta($user_id, $key = '', $single = false) {
        if (isset($GLOBALS['intersoccer_test_get_user_meta_call_count'])) {
            $GLOBALS['intersoccer_test_get_user_meta_call_count']++;
        }
        // Tests may seed synthetic user meta: $GLOBALS['intersoccer_test_user_meta'][$user_id][$key] = value.
        $seeded = $GLOBALS['intersoccer_test_user_meta'][(int) $user_id] ?? null;
        if (is_array($seeded) && $key !== '' && array_key_exists($key, $seeded)) {
            return $single ? $seeded[$key] : [$seeded[$key]];
        }
        return $single ? '' : [];
    }
}

if (!function_exists('cache_users')) {
    /**
     * WordPress core primes users + usermeta in batched queries; no-op stub for PHPUnit.
     *
     * @param int[] $user_ids
     */
    function cache_users($user_ids) {
        if (!isset($GLOBALS['intersoccer_test_cache_users_calls'])) {
            $GLOBALS['intersoccer_test_cache_users_calls'] = [];
        }
        $GLOBALS['intersoccer_test_cache_users_calls'][] = array_map('intval', (array) $user_ids);
    }
}

if (!function_exists('update_user_meta')) {
    function update_user_meta($user_id, $meta_key, $meta_value, $prev_value = '') {
        return true;
    }
}

if (!function_exists('get_user_by')) {
    function get_user_by($field, $value) {
        if (is_string($field) && strcasecmp($field, 'id') === 0 && is_numeric($value) && $value > 0) {
            $user = new stdClass();
            $user->ID = (int) $value;
            $user->user_email = 'test@example.com';
            $user->display_name = 'Test User';
            return $user;
        }
        return false;
    }
}

// Capabilities
if (!function_exists('current_user_can')) {
    function current_user_can($capability, ...$args) {
        if (array_key_exists('intersoccer_test_current_user_caps', $GLOBALS)
            && is_array($GLOBALS['intersoccer_test_current_user_caps'])) {
            return !empty($GLOBALS['intersoccer_test_current_user_caps'][$capability]);
        }
        return true;
    }
}

if (!function_exists('wp_get_current_user')) {
    function wp_get_current_user() {
        if (isset($GLOBALS['intersoccer_test_current_user']) && is_object($GLOBALS['intersoccer_test_current_user'])) {
            return $GLOBALS['intersoccer_test_current_user'];
        }
        $user = new stdClass();
        $user->ID = 1;
        $user->roles = [];
        return $user;
    }
}

if (!function_exists('get_current_user_id')) {
    function get_current_user_id() {
        $user = wp_get_current_user();
        return isset($user->ID) ? (int) $user->ID : 0;
    }
}

if (!function_exists('intersoccer_test_set_user_caps')) {
    /**
     * Shared test helper for medical / roster permission tests.
     *
     * @param array<string,bool> $caps
     */
    function intersoccer_test_set_user_caps(array $caps): void {
        $GLOBALS['intersoccer_test_current_user_caps'] = $caps;
        $user = new stdClass();
        $user->ID = 42;
        $user->roles = !empty($caps['coach']) ? ['coach'] : [];
        $GLOBALS['intersoccer_test_current_user'] = $user;
    }
}

if (!function_exists('intersoccer_test_ensure_pm_filter_stub')) {
    /**
     * Stand in for PM's intersoccer_filter_can_view_medical when privacy-settings.php is not loaded.
     */
    function intersoccer_test_ensure_pm_filter_stub(): void {
        if (!function_exists('intersoccer_user_can_view_medical')) {
            function intersoccer_user_can_view_medical($user_id): bool {
                $user_id = (int) $user_id;
                if ($user_id <= 0) {
                    return false;
                }
                $allowed = current_user_can('manage_options') || current_user_can('manage_woocommerce');
                $filtered = apply_filters('intersoccer_can_view_medical', $allowed, $user_id);

                return $filtered === true;
            }
        }

        if (!function_exists('intersoccer_user_can_view_dob')) {
            function intersoccer_user_can_view_dob($user_id): bool {
                $user_id = (int) $user_id;
                if ($user_id <= 0) {
                    return false;
                }
                $allowed = current_user_can('manage_options') || current_user_can('manage_woocommerce');
                $filtered = apply_filters('intersoccer_can_view_dob', $allowed, $user_id);

                return $filtered === true;
            }
        }
    }
}

if (!function_exists('maybe_serialize')) {
    function maybe_serialize($data) {
        if (is_scalar($data)) {
            return $data;
        }

        return serialize($data);
    }
}

if (!function_exists('maybe_unserialize')) {
    function maybe_unserialize($data) {
        if (is_array($data)) {
            return $data;
        }
        if (!is_string($data)) {
            return $data;
        }
        $unserialized = @unserialize($data);
        if ($unserialized !== false || $data === 'b:0;') {
            return $unserialized;
        }

        return $data;
    }
}

if (!function_exists('sanitize_textarea_field')) {
    function sanitize_textarea_field($str) {
        return trim((string) $str);
    }
}

if (!function_exists('get_userdata')) {
    function get_userdata($user_id) {
        $user_id = (int) $user_id;
        if (isset($GLOBALS['intersoccer_test_get_userdata'][ $user_id ])) {
            return $GLOBALS['intersoccer_test_get_userdata'][ $user_id ];
        }
        global $intersoccer_test_userdata_map;
        if (is_array($intersoccer_test_userdata_map) && isset($intersoccer_test_userdata_map[$user_id])) {
            return $intersoccer_test_userdata_map[$user_id];
        }

        return false;
    }
}

if (!function_exists('get_role')) {
    function get_role($role) {
        if (!isset($GLOBALS['intersoccer_test_roles']) || !is_array($GLOBALS['intersoccer_test_roles'])) {
            $GLOBALS['intersoccer_test_roles'] = [];
        }
        $key = (string) $role;
        if (!isset($GLOBALS['intersoccer_test_roles'][$key])) {
            $GLOBALS['intersoccer_test_roles'][$key] = new class {
                public $capabilities = [];
                public $add_calls = 0;

                public function add_cap($cap, $grant = true) {
                    $this->add_calls++;
                    $this->capabilities[$cap] = (bool) $grant;
                }

                public function remove_cap($cap) {
                    unset($this->capabilities[$cap]);
                }

                public function has_cap($cap) {
                    return !empty($this->capabilities[$cap]);
                }
            };
        }
        return $GLOBALS['intersoccer_test_roles'][$key];
    }
}

// Caching
if (!function_exists('wp_cache_flush')) {
    function wp_cache_flush() {
        if (isset($GLOBALS['intersoccer_test_wp_cache_flush_count'])) {
            $GLOBALS['intersoccer_test_wp_cache_flush_count']++;
        }

        return true;
    }
}

if (!function_exists('wp_cache_get')) {
    function wp_cache_get($key, $group = '', $force = false, &$found = null) {
        $found = false;
        return false;
    }
}

if (!function_exists('wp_cache_set')) {
    function wp_cache_set($key, $data, $group = '', $expire = 0) { return true; }
}

if (!function_exists('wp_cache_delete')) {
    function wp_cache_delete($key, $group = '') { return true; }
}

if (!function_exists('wp_cache_supports')) {
    function wp_cache_supports($feature) {
        if (isset($GLOBALS['intersoccer_test_wp_cache_supports_map']) && is_array($GLOBALS['intersoccer_test_wp_cache_supports_map'])) {
            return !empty($GLOBALS['intersoccer_test_wp_cache_supports_map'][ $feature ]);
        }

        return $feature === 'flush_runtime';
    }
}

if (!function_exists('wp_cache_flush_runtime')) {
    function wp_cache_flush_runtime() {
        $GLOBALS['intersoccer_test_wp_cache_flush_runtime_called'] = true;

        return true;
    }
}

// Scheduling
if (!function_exists('wp_schedule_event')) {
    function wp_schedule_event($timestamp, $recurrence, $hook, $args = [], $wp_error = false) {
        if (!isset($GLOBALS['intersoccer_test_wp_schedule_event_log']) || !is_array($GLOBALS['intersoccer_test_wp_schedule_event_log'])) {
            $GLOBALS['intersoccer_test_wp_schedule_event_log'] = [];
        }
        $GLOBALS['intersoccer_test_wp_schedule_event_log'][] = [
            'timestamp' => (int) $timestamp,
            'recurrence' => (string) $recurrence,
            'hook' => (string) $hook,
            'args' => $args,
        ];

        return true;
    }
}

if (!function_exists('wp_next_scheduled')) {
    function wp_next_scheduled($hook, $args = []) {
        if (!isset($GLOBALS['intersoccer_test_wp_next_scheduled']) || !is_array($GLOBALS['intersoccer_test_wp_next_scheduled'])) {
            return false;
        }
        $key = $hook . '|' . maybe_serialize($args);
        return $GLOBALS['intersoccer_test_wp_next_scheduled'][ $key ] ?? false;
    }
}

if (!function_exists('wp_schedule_single_event')) {
    function wp_schedule_single_event($timestamp, $hook, $args = [], $wp_error = false) {
        if (!isset($GLOBALS['intersoccer_test_wp_schedule_single_event_log']) || !is_array($GLOBALS['intersoccer_test_wp_schedule_single_event_log'])) {
            $GLOBALS['intersoccer_test_wp_schedule_single_event_log'] = [];
        }
        $GLOBALS['intersoccer_test_wp_schedule_single_event_log'][] = [
            'timestamp' => (int) $timestamp,
            'hook' => (string) $hook,
            'args' => $args,
        ];
        if (!isset($GLOBALS['intersoccer_test_wp_next_scheduled']) || !is_array($GLOBALS['intersoccer_test_wp_next_scheduled'])) {
            $GLOBALS['intersoccer_test_wp_next_scheduled'] = [];
        }
        $key = (string) $hook . '|' . maybe_serialize($args);
        $GLOBALS['intersoccer_test_wp_next_scheduled'][ $key ] = (int) $timestamp;

        return true;
    }
}

if (!function_exists('wp_unschedule_event')) {
    function wp_unschedule_event($timestamp, $hook, $args = [], $wp_error = false) { return true; }
}

if (!function_exists('wp_clear_scheduled_hook')) {
    function wp_clear_scheduled_hook($hook, $args = [], $wp_error = false) { return 0; }
}

// Error handling
if (!function_exists('is_wp_error')) {
    function is_wp_error($thing) {
        return $thing instanceof WP_Error;
    }
}

if (!class_exists('WP_Error')) {
    class WP_Error {
        public $errors = [];
        public $error_data = [];
        
        public function __construct($code = '', $message = '', $data = '') {
            if (!empty($code)) {
                $this->errors[$code][] = $message;
                if (!empty($data)) {
                    $this->error_data[$code] = $data;
                }
            }
        }
        
        public function get_error_codes() { return array_keys($this->errors); }
        public function get_error_code() { return array_key_first($this->errors) ?? ''; }
        public function get_error_messages($code = '') {
            if (empty($code)) {
                return array_reduce($this->errors, 'array_merge', []);
            }
            return $this->errors[$code] ?? [];
        }
        public function get_error_message($code = '') {
            if (empty($code)) {
                $code = $this->get_error_code();
            }
            $messages = $this->errors[$code] ?? [];
            return $messages[0] ?? '';
        }
        public function get_error_data($code = '') {
            if (empty($code)) {
                $code = $this->get_error_code();
            }
            return $this->error_data[$code] ?? null;
        }
        public function has_errors() { return !empty($this->errors); }
        public function add($code, $message, $data = '') {
            $this->errors[$code][] = $message;
            if (!empty($data)) {
                $this->error_data[$code] = $data;
            }
        }
    }
}

// Escaping and sanitization
if (!function_exists('esc_html')) {
    function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
}

if (!function_exists('esc_attr')) {
    function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
}

if (!function_exists('esc_url')) {
    function esc_url($url, $protocols = null, $_context = 'display') { return filter_var($url, FILTER_SANITIZE_URL); }
}

if (!function_exists('esc_sql')) {
    function esc_sql($data) {
        global $wpdb;
        if (isset($wpdb) && method_exists($wpdb, 'prepare')) {
            return addslashes((string) $data);
        }
        return addslashes((string) $data);
    }
}

if (!function_exists('sanitize_text_field')) {
    function sanitize_text_field($str) { return trim(strip_tags((string) $str)); }
}

if (!function_exists('sanitize_key')) {
    function sanitize_key($key) {
        $key = strtolower((string) $key);
        $key = preg_replace('/[^a-z0-9_\-]/', '', $key);

        return is_string($key) ? $key : '';
    }
}

if (!function_exists('sanitize_sql_orderby')) {
    function sanitize_sql_orderby($orderby) {
        if (!is_string($orderby) || !preg_match('/^[a-zA-Z0-9_]+(?:\s+(?:ASC|DESC))?(?:\s*,\s*[a-zA-Z0-9_]+(?:\s+(?:ASC|DESC))?)*$/i', $orderby)) {
            return false;
        }

        return $orderby;
    }
}

if (!function_exists('sanitize_title')) {
    function sanitize_title($title, $fallback_title = '', $context = 'save') {
        $title = strip_tags((string) $title);
        if (function_exists('remove_accents')) {
            $title = remove_accents($title);
        }
        $title = strtolower($title);
        $title = preg_replace('/[^a-z0-9\s\-]/', '', $title);
        $title = preg_replace('/[\s_]+/', '-', (string) $title);
        $title = preg_replace('/-+/', '-', (string) $title);
        $title = trim((string) $title, '-');
        if ($title === '' && $fallback_title !== '') {
            return sanitize_title($fallback_title, '', $context);
        }

        return $title;
    }
}

if (!function_exists('sanitize_email')) {
    function sanitize_email($email) { return filter_var($email, FILTER_SANITIZE_EMAIL); }
}

if (!function_exists('wp_unslash')) {
    function wp_unslash($value) {
        return is_array($value) ? array_map('wp_unslash', $value) : stripslashes((string) $value);
    }
}

if (!function_exists('absint')) {
    function absint($maybeint) { return abs((int) $maybeint); }
}

// JSON functions
if (!function_exists('wp_json_encode')) {
    function wp_json_encode($data, $options = 0, $depth = 512) {
        return json_encode($data, $options, $depth);
    }
}

// Translation functions
if (!function_exists('__')) {
    function __($text, $domain = 'default') { return $text; }
}

if (!function_exists('_e')) {
    function _e($text, $domain = 'default') { echo $text; }
}

if (!function_exists('_n')) {
    function _n($single, $plural, $number, $domain = 'default') {
        if (!empty($GLOBALS['intersoccer_test_record_n_calls'])) {
            if (!isset($GLOBALS['intersoccer_test_recorded_n_numbers'])
                || !is_array($GLOBALS['intersoccer_test_recorded_n_numbers'])) {
                $GLOBALS['intersoccer_test_recorded_n_numbers'] = [];
            }
            $GLOBALS['intersoccer_test_recorded_n_numbers'][] = (int) $number;
        }

        return $number === 1 ? $single : $plural;
    }
}

if (!function_exists('_x')) {
    function _x($text, $context, $domain = 'default') { return $text; }
}

if (!function_exists('esc_html__')) {
    function esc_html__($text, $domain = 'default') { return esc_html($text); }
}

if (!function_exists('esc_html_e')) {
    function esc_html_e($text, $domain = 'default') { echo esc_html($text); }
}

if (!function_exists('esc_attr__')) {
    function esc_attr__($text, $domain = 'default') { return esc_attr($text); }
}

if (!function_exists('esc_attr_e')) {
    function esc_attr_e($text, $domain = 'default') { echo esc_attr($text); }
}

if (!function_exists('determine_locale')) {
    function determine_locale() { return 'en_US'; }
}

if (!function_exists('load_textdomain')) {
    function load_textdomain($domain, $mofile = '') { return true; }
}

if (!function_exists('load_plugin_textdomain')) {
    function load_plugin_textdomain($domain, $deprecated = false, $plugin_rel_path = false) { return true; }
}

// WordPress uploads
if (!function_exists('wp_upload_dir')) {
    function wp_upload_dir($time = null, $create_dir = true, $refresh_cache = false) {
        return [
            'path' => '/tmp/uploads',
            'url' => 'https://example.test/wp-content/uploads',
            'subdir' => '',
            'basedir' => '/tmp/uploads',
            'baseurl' => 'https://example.test/wp-content/uploads',
            'error' => false,
        ];
    }
}

if (!function_exists('wp_mkdir_p')) {
    function wp_mkdir_p($target) {
        if (file_exists($target)) {
            return @is_dir($target);
        }
        $target = str_replace('//', '/', $target);
        $target = rtrim($target, '/');
        if (empty($target)) {
            $target = '/';
        }
        if (file_exists($target)) {
            return @is_dir($target);
        }
        $dir = dirname($target);
        if ($dir === $target) {
            return false;
        }
        if (!wp_mkdir_p($dir)) {
            return false;
        }
        return @mkdir($target, 0755);
    }
}

if (!function_exists('wp_tempnam')) {
    function wp_tempnam($filename = '', $dir = '') {
        $prefix = $filename !== '' ? preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $filename) : 'tmp';
        if ($prefix === '') {
            $prefix = 'tmp';
        }
        $base = ($dir !== '' ? rtrim($dir, '/') : sys_get_temp_dir());
        $path = $base . '/' . $prefix . '-' . uniqid('', true);
        $fh = fopen($path, 'w');
        if ($fh === false) {
            return false;
        }
        fclose($fh);
        return $path;
    }
}

// Parse/format functions
if (!function_exists('wp_parse_args')) {
    function wp_parse_args($args, $defaults = []) {
        if (is_object($args)) {
            $parsed_args = get_object_vars($args);
        } elseif (is_array($args)) {
            $parsed_args = $args;
        } else {
            parse_str($args, $parsed_args);
        }
        return array_merge($defaults, $parsed_args);
    }
}

if (!function_exists('wp_convert_hr_to_bytes')) {
    function wp_convert_hr_to_bytes($value) {
        if (is_numeric($value)) {
            return (int) $value;
        }
        $value = trim((string) $value);
        if ($value === '' || $value === '-1') {
            return -1;
        }
        $unit = strtolower(substr($value, -1));
        $number = (int) $value;
        switch ($unit) {
            case 'g':
                return $number * 1024 * 1024 * 1024;
            case 'm':
                return $number * 1024 * 1024;
            case 'k':
                return $number * 1024;
            default:
                return (int) $value;
        }
    }
}

if (!function_exists('flush_rewrite_rules')) {
    function flush_rewrite_rules($hard = true) {
        return true;
    }
}

// AJAX functions
if (!function_exists('check_ajax_referer')) {
    function check_ajax_referer($action = -1, $query_arg = false, $die = true) { return true; }
}

if (!function_exists('wp_verify_nonce')) {
    function wp_verify_nonce($nonce, $action = -1) { return 1; }
}

if (!function_exists('wp_create_nonce')) {
    function wp_create_nonce($action = -1) { return 'test_nonce_12345'; }
}

if (!function_exists('wp_send_json')) {
    function wp_send_json($response, $status_code = null, $flags = 0) {
        echo json_encode($response, $flags);
    }
}

if (!function_exists('wp_send_json_success')) {
    function wp_send_json_success($data = null, $status_code = null, $flags = 0) {
        $json = json_encode(['success' => true, 'data' => $data], $flags);
        echo $json;
        if (!empty($GLOBALS['intersoccer_test_json_success_throws'])) {
            throw new \RuntimeException($json);
        }
    }
}

if (!function_exists('wp_send_json_error')) {
    function wp_send_json_error($data = null, $status_code = null, $flags = 0) {
        $json = json_encode(['success' => false, 'data' => $data], $flags);
        echo $json;
        if (!empty($GLOBALS['intersoccer_test_json_error_throws'])) {
            throw new \RuntimeException($json);
        }
    }
}

if (!function_exists('wp_doing_ajax')) {
    function wp_doing_ajax() {
        return !empty($GLOBALS['intersoccer_test_wp_doing_ajax']);
    }
}

// Database functions
if (!function_exists('dbDelta')) {
    function dbDelta($queries = '', $execute = true) { return ['Created table']; }
}

// Admin functions
if (!function_exists('get_current_screen')) {
    function get_current_screen() {
        $screen = new stdClass();
        $screen->id = 'test_screen';
        $screen->base = 'test';
        $screen->action = '';
        return $screen;
    }
}

if (!function_exists('wp_die')) {
    function wp_die($message, $title = '', $args = []) {
        throw new \Exception(is_string($message) ? $message : print_r($message, true));
    }
}

// Term functions (taxonomy)
if (!function_exists('get_term')) {
    function get_term($term, $taxonomy = '', $output = OBJECT, $filter = 'raw') {
        intersoccer_rr_test_api_call_count('get_term');
        if (is_numeric($term) && isset($GLOBALS['intersoccer_test_terms_by_id'][(int) $term])) {
            $row = $GLOBALS['intersoccer_test_terms_by_id'][(int) $term];
            return is_object($row) ? $row : (object) $row;
        }
        return null;
    }
}

if (!function_exists('get_term_by')) {
    function get_term_by($field, $value, $taxonomy = '', $output = OBJECT, $filter = 'raw') {
        return false;
    }
}

if (!function_exists('get_terms')) {
    function get_terms($args = [], $deprecated = '') {
        intersoccer_rr_test_api_call_count('get_terms');
        return [];
    }
}

// Post type functions
if (!function_exists('register_post_type')) {
    function register_post_type($post_type, $args = []) {
        return new stdClass();
    }
}

if (!function_exists('post_type_exists')) {
    function post_type_exists($post_type) { return false; }
}

// ============================================================================
// WooCommerce Function and Class Stubs
// ============================================================================

if (!class_exists('WooCommerce')) {
    class WooCommerce {
        public $version = '8.0.0';
        public function __construct() {}
    }
}

if (!class_exists('WC_Order')) {
    class WC_Order {
        protected $id = 1;
        protected $data = [];
        protected $meta_data = [];
        protected $items = [];
        protected $refunds = [];
        
        public function __construct($order_id = 0) {
            $this->id = $order_id ?: 1;
        }
        
        public function get_id() { return $this->id; }
        public function get_order_number() { return (string) $this->id; }
        public function get_type() { return 'shop_order'; }
        public function get_status() { return $this->data['status'] ?? 'completed'; }
        public function get_payment_method() { return $this->data['payment_method'] ?? 'stripe'; }
        public function get_total_tax() { return $this->data['total_tax'] ?? 0.0; }
        public function get_customer_id() { return 1; }
        public function get_user_id() { return $this->data['user_id'] ?? 1; }
        public function get_coupon_codes() { return $this->data['coupon_codes'] ?? []; }
        public function get_billing_email() { return 'test@example.com'; }
        public function get_billing_phone() { return '+41 12 345 67 89'; }
        public function get_billing_first_name() { return 'John'; }
        public function get_billing_last_name() { return 'Doe'; }
        public function get_items($types = 'line_item') { return $this->items; }
        public function get_item($item_id) {
            $item_id = (int) $item_id;
            return $this->items[$item_id] ?? null;
        }
        public function set_items($items) { $this->items = $items; }
        public function get_total() { return 100.00; }
        public function get_total_refunded() { return 0.0; }
        public function get_refunds() { return $this->refunds; }
        public function set_refunds($refunds) { $this->refunds = $refunds; }
        public function get_date_created() { return new \WC_DateTime(); }
        public function get_date_completed() { return new \WC_DateTime(); }
        public function get_meta($key, $single = true) {
            return $this->meta_data[$key] ?? ($single ? '' : []);
        }
        public function update_meta_data($key, $value) { $this->meta_data[$key] = $value; }
        public function add_order_note($note, $is_customer_note = false, $added_by_user = false) {
            global $intersoccer_test_order_notes;
            if (!is_array($intersoccer_test_order_notes)) {
                $intersoccer_test_order_notes = [];
            }
            if (!isset($intersoccer_test_order_notes[$this->id])) {
                $intersoccer_test_order_notes[$this->id] = [];
            }
            $intersoccer_test_order_notes[$this->id][] = [
                'note' => (string) $note,
                'is_customer_note' => (bool) $is_customer_note,
                'added_by_user' => (bool) $added_by_user,
            ];
            return 0;
        }
        public function calculate_taxes() { return true; }
        public function save() {
            if (!empty($GLOBALS['intersoccer_test_simulate_wc_order_save_pa_rewrite'])) {
                $moved_item_id = (int) ($GLOBALS['intersoccer_test_simulate_wc_order_save_moved_item_id'] ?? 0);
                global $intersoccer_test_wc_order_item_meta;
                if (is_array($intersoccer_test_wc_order_item_meta)) {
                    foreach ($this->items as $line_item_id => $_item) {
                        $line_item_id = (int) $line_item_id;
                        if ($line_item_id <= 0 || $line_item_id === $moved_item_id) {
                            continue;
                        }
                        if (!isset($intersoccer_test_wc_order_item_meta[$line_item_id])
                            || !is_array($intersoccer_test_wc_order_item_meta[$line_item_id])
                        ) {
                            continue;
                        }
                        $rewrite = static function (string $key, string $from, string $to) use ($line_item_id) {
                            global $intersoccer_test_wc_order_item_meta;
                            if (($intersoccer_test_wc_order_item_meta[$line_item_id][$key] ?? null) === $from) {
                                $intersoccer_test_wc_order_item_meta[$line_item_id][$key] = $to;
                            }
                        };
                        $rewrite('pa_age-group', '3-6-ans', '3-6y');
                        $rewrite('pa_course-day', 'mercredi', 'wednesday');
                        if (!empty($GLOBALS['intersoccer_test_simulate_wc_order_save_add_sibling_meta'])
                            && ($intersoccer_test_wc_order_item_meta[$line_item_id]['pa_age-group'] ?? null) === '3-6y'
                        ) {
                            $intersoccer_test_wc_order_item_meta[$line_item_id]['rr181_save_added_key'] = 'during-save';
                        }
                    }
                }
            }

            return true;
        }
    }
}

if (!class_exists('WC_DateTime')) {
    class WC_DateTime extends \DateTime {
        public function date($format) {
            return $this->format($format);
        }
    }
}

if (!class_exists('WC_Order_Item_Meta_Stub')) {
    class WC_Order_Item_Meta_Stub {
        public $id;
        public $key;
        public $value;

        public function __construct($key, $value, $id = 0) {
            $this->id = (int) $id;
            $this->key = $key;
            $this->value = $value;
        }

        public function get_data() {
            return ['id' => $this->id, 'key' => $this->key, 'value' => $this->value];
        }
    }
}

if (!class_exists('WC_Order_Item_Product')) {
    class WC_Order_Item_Product {
        protected $data = [];
        protected $id = 1;
        protected $meta_data = [];
        /** @var array<int,array{id:int,key:string,value:mixed}> */
        protected $meta_rows = [];
        /** Persist _meta_rows when the fixture seeded explicit row ids (RR #161) or duplicate keys exist. */
        protected $track_meta_row_ids = false;

        public function __construct($item_id = 0) {
            $this->id = $item_id ?: 1;
            $this->hydrateMetaFromTestStore();
        }

        protected function nextMetaRowId(): int {
            global $intersoccer_test_wc_order_item_meta_next_id;
            if (!isset($intersoccer_test_wc_order_item_meta_next_id)) {
                $intersoccer_test_wc_order_item_meta_next_id = 1000;
            }

            return ++$intersoccer_test_wc_order_item_meta_next_id;
        }

        protected function rebuildFlatMetaFromRows(): void {
            $this->meta_data = [];
            foreach ($this->meta_rows as $row) {
                $key = (string) $row['key'];
                if (!array_key_exists($key, $this->meta_data)) {
                    $this->meta_data[$key] = $row['value'];
                }
            }
        }

        protected function metaRowsHaveDuplicateKeys(): bool {
            $seen = [];
            foreach ($this->meta_rows as $row) {
                $key = (string) $row['key'];
                if (isset($seen[$key])) {
                    return true;
                }
                $seen[$key] = true;
            }

            return false;
        }

        protected function hydrateMetaFromTestStore(): void {
            global $intersoccer_test_wc_order_item_meta, $intersoccer_test_wc_order_item_data;
            $item_id = (int) $this->id;
            if (is_array($intersoccer_test_wc_order_item_data) && isset($intersoccer_test_wc_order_item_data[$item_id])) {
                $this->data = array_merge($this->data, $intersoccer_test_wc_order_item_data[$item_id]);
            }
            if (!is_array($intersoccer_test_wc_order_item_meta) || !isset($intersoccer_test_wc_order_item_meta[$item_id])) {
                return;
            }
            $store = $intersoccer_test_wc_order_item_meta[$item_id];
            $this->track_meta_row_ids = false;
            if (isset($store['_meta_rows']) && is_array($store['_meta_rows'])) {
                $this->track_meta_row_ids = true;
                $this->meta_rows = [];
                foreach ($store['_meta_rows'] as $row) {
                    if (!is_array($row) || !isset($row['key'])) {
                        continue;
                    }
                    $this->meta_rows[] = [
                        'id' => (int) ($row['id'] ?? $this->nextMetaRowId()),
                        'key' => (string) $row['key'],
                        'value' => $row['value'] ?? '',
                    ];
                }
                $this->rebuildFlatMetaFromRows();

                return;
            }
            $this->meta_rows = [];
            foreach ($store as $key => $value) {
                if ($key === '_meta_rows') {
                    continue;
                }
                $this->meta_rows[] = [
                    'id' => $this->nextMetaRowId(),
                    'key' => (string) $key,
                    'value' => $value,
                ];
            }
            $this->rebuildFlatMetaFromRows();
        }

        protected function persistMetaToTestStore(): void {
            global $intersoccer_test_wc_order_item_meta, $intersoccer_test_wc_order_item_data;
            if (!is_array($intersoccer_test_wc_order_item_meta)) {
                $intersoccer_test_wc_order_item_meta = [];
            }
            $store = $this->meta_data;
            if ($this->metaRowsHaveDuplicateKeys() || $this->track_meta_row_ids) {
                $store['_meta_rows'] = $this->meta_rows;
            }
            $intersoccer_test_wc_order_item_meta[(int) $this->id] = $store;
            if (!is_array($intersoccer_test_wc_order_item_data)) {
                $intersoccer_test_wc_order_item_data = [];
            }
            $intersoccer_test_wc_order_item_data[(int) $this->id] = $this->data;
        }
        
        public function get_id() { return $this->id; }
        public function get_product_id() { return $this->data['product_id'] ?? 1; }
        public function get_variation_id() { return $this->data['variation_id'] ?? 0; }
        public function get_quantity() { return $this->data['quantity'] ?? 1; }
        public function get_total() { return $this->data['total'] ?? 100.00; }
        public function get_subtotal() { return $this->data['subtotal'] ?? 100.00; }
        public function get_name() { return $this->data['name'] ?? 'Test Product'; }
        public function get_product() {
            if (!function_exists('wc_get_product')) {
                return null;
            }
            $variation_id = (int) $this->get_variation_id();
            $product_id = (int) $this->get_product_id();
            if ($variation_id > 0) {
                $product = wc_get_product($variation_id);
                if ($product) {
                    return $product;
                }
            }

            return wc_get_product($product_id) ?: null;
        }
        public function get_meta_data() {
            $out = [];
            foreach ($this->meta_rows as $row) {
                $out[] = new WC_Order_Item_Meta_Stub($row['key'], $row['value'], $row['id']);
            }
            return $out;
        }
        public function get_meta($key, $single = true) {
            $key = (string) $key;
            if (!array_key_exists($key, $this->meta_data)) {
                return $single ? '' : [];
            }
            $val = $this->meta_data[$key];
            return $single ? $val : [$val];
        }
        public function update_meta_data($key, $value, $meta_id = 0) {
            $key = (string) $key;
            if (function_exists('intersoccer_rr_test_log_order_item_meta_write')) {
                intersoccer_rr_test_log_order_item_meta_write((int) $this->id, $key, $value);
            }
            $meta_id = (int) $meta_id;
            if ($meta_id > 0) {
                foreach ($this->meta_rows as &$row) {
                    if ((int) $row['id'] === $meta_id) {
                        $row['key'] = $key;
                        $row['value'] = $value;
                        $this->rebuildFlatMetaFromRows();

                        return;
                    }
                }
                unset($row);
            }

            $updated = false;
            foreach ($this->meta_rows as &$row) {
                if ((string) $row['key'] === $key) {
                    $row['value'] = $value;
                    $updated = true;
                    break;
                }
            }
            unset($row);
            if (!$updated) {
                $this->meta_rows[] = [
                    'id' => $this->nextMetaRowId(),
                    'key' => $key,
                    'value' => $value,
                ];
            }
            $this->rebuildFlatMetaFromRows();
        }
        public function add_meta_data($key, $value, $unique = false) {
            $key = (string) $key;
            if (function_exists('intersoccer_rr_test_log_order_item_meta_write')) {
                intersoccer_rr_test_log_order_item_meta_write((int) $this->id, $key, $value);
            }
            if ($unique) {
                $this->delete_meta_data($key);
            }
            $this->meta_rows[] = [
                'id' => $this->nextMetaRowId(),
                'key' => $key,
                'value' => $value,
            ];
            $this->rebuildFlatMetaFromRows();
        }
        public function delete_meta_data($key) {
            $key = (string) $key;
            $this->meta_rows = array_values(array_filter(
                $this->meta_rows,
                static function ($row) use ($key) {
                    return (string) $row['key'] !== $key;
                }
            ));
            $this->rebuildFlatMetaFromRows();
        }
        public function save() {
            global $intersoccer_test_wc_order_item_save_count;
            if (!isset($intersoccer_test_wc_order_item_save_count)) {
                $intersoccer_test_wc_order_item_save_count = 0;
            }
            $intersoccer_test_wc_order_item_save_count++;
            $this->persistMetaToTestStore();
            return (int) $this->id;
        }
        public function set_data($data) { $this->data = $data; }
        public function set_meta_data($meta) { $this->meta_data = $meta; }
        public function set_product_id($product_id) { $this->data['product_id'] = (int) $product_id; }
        public function set_variation_id($variation_id) { $this->data['variation_id'] = (int) $variation_id; }
        public function set_subtotal($amount) { $this->data['subtotal'] = $amount; }
        public function set_total($amount) { $this->data['total'] = $amount; }
        public function set_name($name) { $this->data['name'] = (string) $name; }
    }
}

if (!class_exists('WC_Product')) {
    class WC_Product {
        protected $id = 1;
        protected $data = [];
        
        public function __construct($product_id = 0) {
            $this->id = $product_id ?: 1;
        }
        
        public function get_id() { return $this->id; }
        public function get_name() { return $this->data['name'] ?? 'Test Product'; }
        public function get_price() { return $this->data['price'] ?? 100.00; }
        public function get_regular_price() { return $this->data['regular_price'] ?? 100.00; }
        public function get_attributes() { return $this->data['attributes'] ?? []; }
        public function get_type() { return 'simple'; }
        public function is_type($type) { return $type === 'simple'; }
    }
}

if (!class_exists('WC_Product_Variation')) {
    class WC_Product_Variation extends WC_Product {
        public function get_type() { return 'variation'; }
        public function is_type($type) { return $type === 'variation'; }
        public function get_variation_attributes() { return $this->data['variation_attributes'] ?? []; }
    }
}

if (!class_exists('WC_Order_Refund')) {
    class WC_Order_Refund extends WC_Order {
        public function get_amount() { return 0.0; }
        public function get_reason() { return ''; }
    }
}

// WooCommerce functions
if (!function_exists('wc_get_order')) {
    function wc_get_order($order_id) {
        intersoccer_rr_test_api_call_count('wc_get_order');
        if (isset($GLOBALS['intersoccer_test_wc_get_order_call_count'])) {
            $GLOBALS['intersoccer_test_wc_get_order_call_count']++;
        }
        global $intersoccer_test_wc_get_order_callback;
        if (is_callable($intersoccer_test_wc_get_order_callback)) {
            return call_user_func($intersoccer_test_wc_get_order_callback, $order_id);
        }
        return false;
    }
}

if (!function_exists('wc_get_order_id_by_order_item_id')) {
    function wc_get_order_id_by_order_item_id($order_item_id) {
        global $intersoccer_test_wc_get_order_id_by_order_item_id_callback;
        if (is_callable($intersoccer_test_wc_get_order_id_by_order_item_id_callback)) {
            return call_user_func($intersoccer_test_wc_get_order_id_by_order_item_id_callback, $order_item_id);
        }
        return 0;
    }
}

if (!function_exists('wc_get_orders')) {
    function wc_get_orders($args = []) {
        intersoccer_rr_test_api_call_count('wc_get_orders');
        global $intersoccer_test_wc_get_orders_callback;
        if (is_callable($intersoccer_test_wc_get_orders_callback)) {
            return call_user_func($intersoccer_test_wc_get_orders_callback, $args);
        }
        return [];
    }
}

if (!function_exists('wc_get_product')) {
    function wc_get_product($product_id) {
        intersoccer_rr_test_api_call_count('wc_get_product');
        global $intersoccer_test_wc_get_product_callback;
        if (is_callable($intersoccer_test_wc_get_product_callback)) {
            return call_user_func($intersoccer_test_wc_get_product_callback, $product_id);
        }
        return false;
    }
}

if (!function_exists('wc_update_product_stock')) {
    function wc_update_product_stock($product, $amount, $mode = 'set', $updating = false) {
        intersoccer_rr_test_api_call_count('wc_update_product_stock');
        global $intersoccer_test_wc_update_stock_callback;
        if (is_callable($intersoccer_test_wc_update_stock_callback)) {
            return call_user_func($intersoccer_test_wc_update_stock_callback, $product, $amount, $mode, $updating);
        }

        return true;
    }
}

if (!function_exists('wc_get_order_item_meta')) {
    function wc_get_order_item_meta($item_id, $key, $single = true) {
        intersoccer_rr_test_api_call_count('wc_get_order_item_meta');
        if (isset($GLOBALS['intersoccer_test_wc_get_order_item_meta_call_count'])) {
            $GLOBALS['intersoccer_test_wc_get_order_item_meta_call_count']++;
        }
        global $intersoccer_test_wc_order_item_meta;
        $item_id = (int) $item_id;
        if ($key === '' || $key === null) {
            if (!is_array($intersoccer_test_wc_order_item_meta) || !isset($intersoccer_test_wc_order_item_meta[$item_id])) {
                return [];
            }
            $all = [];
            foreach ($intersoccer_test_wc_order_item_meta[$item_id] as $meta_key => $meta_value) {
                $all[$meta_key] = is_array($meta_value) ? $meta_value : [$meta_value];
            }

            return $all;
        }
        if (is_array($intersoccer_test_wc_order_item_meta)
            && isset($intersoccer_test_wc_order_item_meta[$item_id][$key])
        ) {
            $val = $intersoccer_test_wc_order_item_meta[$item_id][$key];
            return $single ? $val : [$val];
        }
        return $single ? '' : [];
    }
}

if (!function_exists('wc_update_order_item_meta')) {
    function wc_update_order_item_meta($item_id, $meta_key, $meta_value, $prev_value = '') {
        if (!empty($GLOBALS['intersoccer_test_track_order_meta_writes'])) {
            $GLOBALS['intersoccer_test_order_meta_write_count'] = (int) ($GLOBALS['intersoccer_test_order_meta_write_count'] ?? 0) + 1;
        }
        global $intersoccer_test_wc_order_item_meta;
        $item_id = (int) $item_id;
        if (!isset($GLOBALS['intersoccer_test_wc_update_order_item_meta_call_counts'])) {
            $GLOBALS['intersoccer_test_wc_update_order_item_meta_call_counts'] = [];
        }
        if (!isset($GLOBALS['intersoccer_test_wc_update_order_item_meta_call_counts'][$item_id])) {
            $GLOBALS['intersoccer_test_wc_update_order_item_meta_call_counts'][$item_id] = 0;
        }
        $GLOBALS['intersoccer_test_wc_update_order_item_meta_call_counts'][$item_id]++;
        if (function_exists('intersoccer_rr_test_log_order_item_meta_write')) {
            intersoccer_rr_test_log_order_item_meta_write($item_id, (string) $meta_key, $meta_value);
        }
        if (!is_array($intersoccer_test_wc_order_item_meta)) {
            $intersoccer_test_wc_order_item_meta = [];
        }
        if (!isset($intersoccer_test_wc_order_item_meta[$item_id])) {
            $intersoccer_test_wc_order_item_meta[$item_id] = [];
        }
        $intersoccer_test_wc_order_item_meta[$item_id][(string) $meta_key] = $meta_value;
        return true;
    }
}

if (!function_exists('wc_delete_order_item_meta')) {
    function wc_delete_order_item_meta($item_id, $meta_key, $meta_value = '', $delete_all = false) {
        if (!isset($GLOBALS['intersoccer_test_wc_delete_order_item_meta_call_counts'])) {
            $GLOBALS['intersoccer_test_wc_delete_order_item_meta_call_counts'] = [];
        }
        $item_id = (int) $item_id;
        if (!isset($GLOBALS['intersoccer_test_wc_delete_order_item_meta_call_counts'][$item_id])) {
            $GLOBALS['intersoccer_test_wc_delete_order_item_meta_call_counts'][$item_id] = 0;
        }
        $GLOBALS['intersoccer_test_wc_delete_order_item_meta_call_counts'][$item_id]++;

        return true;
    }
}

// ============================================================================
// InterSoccer-specific stubs
// ============================================================================

require_once dirname(__DIR__) . '/includes/roster-canonical-fields.php';

if (!function_exists('intersoccer_roster_rebuild_statuses')) {
    function intersoccer_roster_rebuild_statuses(): array {
        $default = ['completed', 'processing', 'on-hold'];
        if (!function_exists('apply_filters')) {
            return $default;
        }
        $filtered = apply_filters('intersoccer_roster_rebuild_statuses', $default);

        return intersoccer_normalize_roster_rebuild_statuses($filtered);
    }
}

if (!function_exists('intersoccer_schedule_order_completion_check')) {
    function intersoccer_schedule_order_completion_check($order_id, $delay = null) {
        global $intersoccer_test_schedule_completion_callback;
        if (is_callable($intersoccer_test_schedule_completion_callback)) {
            call_user_func($intersoccer_test_schedule_completion_callback, $order_id, $delay);
        }
    }
}

// Note: intersoccer_get_term_name is defined in includes/utils.php 
// Do NOT define it here to avoid redeclaration

// ============================================================================
// Mock WordPress database - defined as a proper mock with all needed methods
// ============================================================================

// Create a simple wpdb mock class for tests
// Using a real class rather than Mockery allows setting properties directly
if (!class_exists('InterSoccerTestWpdb')) {
    class InterSoccerTestWpdb {
        public $prefix = 'wp_';
        public $posts = 'wp_posts';
        public $postmeta = 'wp_postmeta';
        public $options = 'wp_options';
        public $users = 'wp_users';
        public $usermeta = 'wp_usermeta';
        public $termmeta = 'wp_termmeta';
        public $terms = 'wp_terms';
        public $term_taxonomy = 'wp_term_taxonomy';
        public $term_relationships = 'wp_term_relationships';
        public $comments = 'wp_comments';
        public $commentmeta = 'wp_commentmeta';
        public $links = 'wp_links';
        public $last_error = '';
        public $last_query = '';
        public $insert_id = 1;
        public $num_rows = 0;
        public $rows_affected = 1;

        /**
         * Optional test counter. The daily sales sample-send test defines the function.
         *
         * @return void
         */
        private function noteDbCall() {
            if (function_exists('intersoccer_rr_bf_note_db_call')) {
                intersoccer_rr_bf_note_db_call();
            }
        }
        
        public function prepare($query, ...$args) {
            $this->noteDbCall();
            $flat_args = [];
            foreach ($args as $arg) {
                if (is_array($arg)) {
                    foreach ($arg as $item) {
                        $flat_args[] = $item;
                    }
                } else {
                    $flat_args[] = $arg;
                }
            }
            $safe_args = array_map(function ($v) {
                return is_string($v) ? addslashes($v) : $v;
            }, $flat_args);

            // Supported: %s, %d, %f, and %% for a literal percent.
            // Numbered placeholders and anything else (including %i and %c)
            // are rejected. A supported placeholder with the wrong argument
            // count is also rejected. Neither case returns the unbound query.
            $format = '';
            $expected = 0;
            $query = (string) $query;
            $length = strlen($query);
            for ($i = 0; $i < $length; $i++) {
                if ($query[$i] !== '%') {
                    $format .= $query[$i];
                    continue;
                }
                if ($i + 1 < $length && $query[$i + 1] === '%') {
                    $format .= '%%';
                    $i++;
                    continue;
                }
                if (!preg_match('/\G%(?:\d+\$)?([a-zA-Z])/', $query, $match, 0, $i)) {
                    throw new \ValueError('Unsupported prepare placeholder %');
                }
                $token = $match[0];
                $type = strtolower($match[1]);
                if (strpos($token, '$') !== false || !in_array($type, ['s', 'd', 'f'], true)) {
                    throw new \ValueError('Unsupported prepare placeholder ' . $token);
                }
                $format .= $type === 's' ? "'%s'" : '%' . $type;
                $expected++;
                $i += strlen($token) - 1;
            }
            if ($expected !== count($safe_args)) {
                throw new \ValueError(sprintf(
                    'The arguments array must contain %d items, %d given',
                    $expected,
                    count($safe_args)
                ));
            }
            if ($expected === 0) {
                return str_replace('%%', '%', $format);
            }

            return vsprintf($format, $safe_args);
        }
        
        public function get_results($query = null, $output = OBJECT) {
            $this->noteDbCall();
            return [];
        }
        public function get_row($query = null, $output = OBJECT, $y = 0) {
            $this->noteDbCall();
            return null;
        }
        public function get_var($query = null, $x = 0, $y = 0) {
            $this->noteDbCall();
            return null;
        }
        public function get_col($query = null, $x = 0) {
            $this->noteDbCall();
            return [];
        }
        public function query($query) {
            $this->noteDbCall();
            return true;
        }
        public function insert($table, $data, $format = null) {
            $this->noteDbCall();
            return 1;
        }
        public function update($table, $data, $where, $format = null, $where_format = null) {
            $this->noteDbCall();
            return 1;
        }
        public function delete($table, $where, $where_format = null) {
            $this->noteDbCall();
            return 1;
        }
        public function replace($table, $data, $format = null) {
            $this->noteDbCall();
            return 1;
        }
        public function get_charset_collate() { return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'; }
        public function esc_like($text) { return addcslashes($text, '_%\\'); }
        public function tables($scope = 'all', $prefix = true, $blog_id = 0) { return []; }
        public function show_errors($show = true) { return true; }
        public function hide_errors() { return true; }
        public function suppress_errors($suppress = true) { return true; }
    }
}

global $wpdb;
$wpdb = new InterSoccerTestWpdb();

// ============================================================================
// Load application classes
// ============================================================================

// 1. Load Exceptions first (used by many classes)
foreach (glob(dirname(__DIR__) . '/classes/Exceptions/*.php') as $file) {
    require_once $file;
}

// 2. Load interfaces and abstracts
$interface_files = [
    'classes/export/export-interface.php',
    'classes/reports/report-interface.php',
    'classes/data/repositories/repository-interface.php',
    'classes/data/models/abstract-model.php',
    'classes/data/collections/abstract-collection.php',
    'classes/export/export-exporter.php',
    'classes/reports/abstract-report.php',
];

foreach ($interface_files as $file) {
    $full_path = dirname(__DIR__) . '/' . $file;
    if (file_exists($full_path)) {
        require_once $full_path;
    }
}

// 3. Load core and utils (used by everything else)
foreach (glob(dirname(__DIR__) . '/classes/Core/*.php') as $file) {
    require_once $file;
}
foreach (glob(dirname(__DIR__) . '/classes/utils/*.php') as $file) {
    require_once $file;
}

// 4. Load data layer
foreach (glob(dirname(__DIR__) . '/classes/data/models/*.php') as $file) {
    if (basename($file) !== 'abstract-model.php') {
        require_once $file;
    }
}
foreach (glob(dirname(__DIR__) . '/classes/data/collections/*.php') as $file) {
    if (basename($file) !== 'abstract-collection.php') {
        require_once $file;
    }
}
foreach (glob(dirname(__DIR__) . '/classes/data/repositories/*.php') as $file) {
    if (basename($file) !== 'repository-interface.php') {
        require_once $file;
    }
}

// 5. Load services (may depend on data layer)
foreach (glob(dirname(__DIR__) . '/classes/services/*.php') as $file) {
    if (basename($file) !== 'validation-tests.php') {
        require_once $file;
    }
}

// 6. Load remaining components
foreach (glob(dirname(__DIR__) . '/classes/export/*.php') as $file) {
    $basename = basename($file);
    if ($basename !== 'export-interface.php' && $basename !== 'export-exporter.php') {
        require_once $file;
    }
}
foreach (glob(dirname(__DIR__) . '/classes/reports/*.php') as $file) {
    $basename = basename($file);
    if ($basename !== 'report-interface.php' && $basename !== 'abstract-report.php') {
        require_once $file;
    }
}
foreach (glob(dirname(__DIR__) . '/classes/woocommerce/*.php') as $file) {
    require_once $file;
}
foreach (glob(dirname(__DIR__) . '/classes/admin/*.php') as $file) {
    require_once $file;
}

require_once __DIR__ . '/helpers/migration-meta-seed.php';

