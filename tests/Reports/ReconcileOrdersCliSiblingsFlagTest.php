<?php
/**
 * reconcile-orders product-siblings flag mapping.
 *
 * WP-CLI parses a bare --no-product-siblings as product-siblings=false and
 * rejects that unless the synopsis declares --product-siblings. Valued
 * --no-product-siblings=1 and =true arrive as strings and must opt out too.
 */

namespace PHPUnit\Framework\Attributes {
    if (!class_exists(DataProvider::class, false)) {
        #[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
        final class DataProvider {
            public function __construct(public string $methodName) {
            }
        }
    }
}

namespace {
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;

    class ReconcileOrdersCliSiblingsFlagTest extends TestCase {

        protected function setUp(): void {
            parent::setUp();
            $flags = dirname(__DIR__, 2) . '/includes/wp-cli/reconcile-orders-flags.php';
            if (is_file($flags)) {
                require_once $flags;
            }
        }

        /**
         * @param array<string,mixed> $assoc_args
         * @dataProvider includeProductSiblingsCases
         */
        #[DataProvider('includeProductSiblingsCases')]
        public function test_include_product_siblings_flag_mapping(string $product_ids, array $assoc_args, bool $expected): void {
            $this->assertSame($expected, $this->includeSiblings($product_ids, $assoc_args));
        }

        public function test_synopsis_declares_the_flag_wpcli_actually_parses(): void {
            $src = (string) file_get_contents(dirname(__DIR__, 2) . '/includes/wp-cli/roster-cli-commands.php');
            $this->assertMatchesRegularExpression('/\*\s+\[--product-siblings\]/', $src);
            $this->assertMatchesRegularExpression('/\*\s+\[--no-product-siblings\[=<value>\]\]/', $src);
            $this->assertStringContainsString('intersoccer_rr_cli_include_product_siblings(', $src);
            $this->assertStringNotContainsString("get_flag_value(\$assoc_args, 'no-product-siblings'", $src);
        }

        /**
         * product id, assoc args as WP-CLI would pass them, expected include_product_siblings.
         *
         * @return array<string,array{0:string,1:array<string,mixed>,2:bool}>
         */
        public static function includeProductSiblingsCases(): array {
            return array(
                'default_on' => array('', array(), true),
                'bare_product_siblings_on' => array('', array('product-siblings' => true), true),
                'bare_no_product_siblings_off' => array('', array('orders' => '101', 'product-siblings' => false), false),
                'valued_no_1_off' => array('', array('no-product-siblings' => '1'), false),
                'valued_no_true_off' => array('', array('no-product-siblings' => 'true'), false),
                'valued_no_yes_off' => array('', array('no-product-siblings' => 'yes'), false),
                'valued_no_on_off' => array('', array('no-product-siblings' => 'on'), false),
                'valued_no_bool_true_off' => array('', array('no-product-siblings' => true), false),
                'valued_no_false_stays_on' => array('', array('no-product-siblings' => 'false'), true),
                'valued_no_0_stays_on' => array('', array('no-product-siblings' => '0'), true),
                'valued_no_no_stays_on' => array('', array('no-product-siblings' => 'no'), true),
                'valued_no_off_stays_on' => array('', array('no-product-siblings' => 'off'), true),
                'valued_no_bool_false_stays_on' => array('', array('no-product-siblings' => false), true),
                'valued_no_unrecognized_not_silently_on' => array('', array('no-product-siblings' => 'maybe'), false),
                'valued_product_siblings_true_on' => array('', array('product-siblings' => 'true'), true),
                'valued_product_siblings_1_on' => array('', array('product-siblings' => '1'), true),
                'valued_product_siblings_false_off' => array('', array('product-siblings' => 'false'), false),
                'valued_product_siblings_0_off' => array('', array('product-siblings' => '0'), false),
                'valued_product_siblings_unrecognized_not_silently_on' => array('', array('product-siblings' => 'maybe'), false),
                'opt_out_value_wins_over_explicit_on' => array('', array('product-siblings' => true, 'no-product-siblings' => '1'), false),
                'products_scope_forces_off' => array('4242', array(), false),
                'products_scope_ignores_explicit_on' => array('4242', array('product-siblings' => true), false),
            );
        }

        /**
         * @param array<string,mixed> $assoc_args
         */
        private function includeSiblings(string $product_ids, array $assoc_args): bool {
            if (function_exists('intersoccer_rr_cli_include_product_siblings')) {
                return intersoccer_rr_cli_include_product_siblings($product_ids, $assoc_args);
            }

            // Pre-fix handler: only boolean true on no-product-siblings opts out,
            // so a missing helper fails these cases on the flag mapping.
            $no_siblings = (isset($assoc_args['no-product-siblings']) ? $assoc_args['no-product-siblings'] : false) === true;
            return $product_ids === '' ? !$no_siblings : false;
        }
    }
}
