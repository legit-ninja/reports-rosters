<?php
/**
 * Map reconcile-orders CLI args to include_product_siblings.
 *
 * @package InterSoccer_Reports_Rosters
 */

defined('ABSPATH') or die('Restricted access');

if (!function_exists('intersoccer_rr_cli_include_product_siblings')) {
    /**
     * Whether reconcile-orders should include sibling roster rows of the same products.
     *
     * WP-CLI turns a bare --no-product-siblings into product-siblings=false.
     * A missing product-siblings flag defaults to true, matching
     * WP_CLI\Utils\get_flag_value($assoc_args, 'product-siblings', true).
     * --no-product-siblings=1, =true, =yes, and =on are opt-outs too.
     * Any other value on that key also turns siblings off, except 0, false, no, and off.
     * A --products scope never includes siblings.
     *
     * @param string               $product_ids Raw --products value. Empty when unused.
     * @param array<string, mixed> $assoc_args  Associative args as WP-CLI passes them.
     * @return bool
     */
    function intersoccer_rr_cli_include_product_siblings($product_ids, array $assoc_args) {
        if ((string) $product_ids !== '') {
            return false;
        }

        if (array_key_exists('no-product-siblings', $assoc_args)) {
            $opt_out = $assoc_args['no-product-siblings'];
            $opt_out_declined = $opt_out === false
                || $opt_out === null
                || $opt_out === 0
                || (is_string($opt_out) && in_array(strtolower(trim($opt_out)), ['0', 'false', 'no', 'off'], true));
            if (!$opt_out_declined) {
                return false;
            }
        }

        if (function_exists('WP_CLI\\Utils\\get_flag_value')) {
            $include = \WP_CLI\Utils\get_flag_value($assoc_args, 'product-siblings', true);
        } else {
            $include = isset($assoc_args['product-siblings']) ? $assoc_args['product-siblings'] : true;
        }

        if ($include === true) {
            return true;
        }
        if (is_int($include)) {
            return $include === 1;
        }
        if (is_string($include)) {
            return in_array(strtolower(trim($include)), ['1', 'true', 'yes', 'on'], true);
        }

        return false;
    }
}
