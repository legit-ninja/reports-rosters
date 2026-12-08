<?php
/**
 * Booking Report: the discount figure is the real reduction (Base - Final) per line.
 *
 * Stored discount labels and amounts are for description only. A discount that is
 * already in the line price is never taken off again, and the line is flagged.
 * Synthetic data only.
 */

namespace InterSoccer\ReportsRosters\Tests\ReportAccuracy;

use InterSoccer\ReportsRosters\Core\Database;
use InterSoccer\ReportsRosters\Core\Logger;
use InterSoccer\ReportsRosters\Services\FinancialReportService;
use InterSoccer\ReportsRosters\Services\OrderFinancialAttributionService as Attr;
use InterSoccer\ReportsRosters\Services\ProductTypeClassifierService;
use InterSoccer\ReportsRosters\Tests\TestCase;
use PhpOffice\PhpSpreadsheet\IOFactory;

require_once __DIR__ . '/ReportAccuracyFixtures.php';

class BookingReportRealDiscountTest extends TestCase {

    private const FROM = '2025-01-01';
    private const TO = '2026-10-12';

    /** @var FakeBookingWpdb */
    private $wpdb;

    public static function setUpBeforeClass(): void {
        require_once dirname(__DIR__, 2) . '/includes/booking-report-planning.php';
        require_once dirname(__DIR__, 2) . '/includes/reports.php';
        require_once dirname(__DIR__, 2) . '/includes/reports-ajax.php';
    }

    protected function setUp(): void {
        parent::setUp();
        ReportAccuracyStore::reset();
        $this->wpdb = new FakeBookingWpdb();
    }

    private function report(): array {
        $database = $this->createMock(Database::class);
        $database->method('get_wpdb')->willReturn($this->wpdb);
        $classifier = $this->createMock(ProductTypeClassifierService::class);
        $classifier->method('classifyOrderItem')->willReturn(ProductTypeClassifierService::TYPE_CAMP);
        $service = new FinancialReportService($this->createMock(Logger::class), $database, $classifier);
        $result = $service->getFinancialBookingReport(self::FROM, self::TO);
        $by_ref = [];
        foreach ($result['data'] as $row) {
            $by_ref[$row['ref']] = $row;
        }
        $result['by_ref'] = $by_ref;
        return $result;
    }

    private function attributedOrder(int $id): FakeOrder {
        return (new FakeOrder($id, 'completed', '2026-07-01 10:00:00'))->setMeta(Attr::META_ORDER_ATTRIBUTION_AT, '2026-07-01 10:00:05');
    }

    /** Old flat sibling entry: listed on the line, but Final = Base. */
    private function addFlatEntryLine(int $order_id, int $item_id): void {
        ReportAccuracyStore::addOrder($this->attributedOrder($order_id)->addLine(new FakeLineItem($item_id, ['subtotal' => 500.0, 'total' => 500.0], [
            Attr::META_ITEM_DISCOUNT_TOTAL => '67',
            Attr::META_ITEM_DISCOUNTS => [[
                'name' => 'Sibling Discount', 'type' => 'sibling', 'amount' => 67.0, 'source' => 'legacy_item_meta',
            ]],
        ])));
    }

    /** Same-season discount already in the line price (Base is the reduced price). */
    private function addInPriceLine(int $order_id, int $item_id, array $extra_meta = []): void {
        ReportAccuracyStore::addOrder($this->attributedOrder($order_id)->addLine(new FakeLineItem($item_id, ['subtotal' => 60.0, 'total' => 60.0], array_merge([
            Attr::META_ITEM_DISCOUNT_TOTAL => '60',
            Attr::META_ITEM_DISCOUNTS => [[
                'name' => 'Same Season Discount', 'type' => 'same_season', 'amount' => 60.0, 'source' => 'legacy_item_meta',
            ]],
        ], $extra_meta))));
    }

    /** A normal coupon that lowers the line total. */
    private function addCouponLine(int $order_id, int $item_id): void {
        ReportAccuracyStore::addOrder($this->attributedOrder($order_id)->addLine(new FakeLineItem($item_id, ['subtotal' => 100.0, 'total' => 90.0], [
            Attr::META_ITEM_DISCOUNT_TOTAL => '10',
            Attr::META_ITEM_DISCOUNTS => [[
                'name' => 'SYNTH10', 'type' => 'coupon', 'amount' => 10.0, 'source' => 'woocommerce_coupon',
            ]],
        ]))->addCoupon(new FakeCoupon('SYNTH10', 10.0)));
    }

    public function test_flat_entry_with_final_equal_to_base_is_zero_discount_and_net_is_not_reduced(): void {
        $this->addFlatEntryLine(201, 2011);
        $row = $this->report()['by_ref']['201-2011'];

        $this->assertSame('500.00', $row['base_price']);
        $this->assertSame('500.00', $row['final_price']);
        $this->assertSame('0.00', $row['discount_real'], 'Real discount is Base - Final');
        $this->assertSame(0.0, $row['discount_real_raw']);
        $this->assertSame(500.0, $row['net_ex_vat'], 'Net is Final minus refunds; nothing is taken off again');
        $this->assertSame('67.00', $row['discount_amount'], 'The listed amount stays for description');
        $this->assertTrue($row['discount_in_price_raw']);
        $this->assertSame('Yes', $row['discount_in_price']);
    }

    public function test_discount_already_in_the_line_price_is_not_taken_off_again_and_is_flagged(): void {
        $this->addInPriceLine(202, 2021);
        $row = $this->report()['by_ref']['202-2021'];

        $this->assertSame('60.00', $row['final_price'], 'Final stays the line total, not 60 - 60');
        $this->assertSame(60.0, $row['net_ex_vat']);
        $this->assertSame('0.00', $row['discount_real']);
        $this->assertTrue($row['discount_in_price_raw']);
        $this->assertSame('Yes', $row['discount_in_price']);
    }

    public function test_in_price_line_net_is_final_minus_refunds(): void {
        $this->addInPriceLine(203, 2031, [Attr::META_ITEM_REFUND => '20']);
        $row = $this->report()['by_ref']['203-2031'];

        $this->assertSame('60.00', $row['final_price']);
        $this->assertSame('20.00', $row['reimbursement']);
        $this->assertSame(40.0, $row['net_ex_vat']);
    }

    public function test_stored_total_with_no_breakdown_that_matches_line_discount_meta_is_not_taken_off_again(): void {
        ReportAccuracyStore::addOrder($this->attributedOrder(204)->addLine(new FakeLineItem(2041, ['subtotal' => 420.0, 'total' => 420.0], [
            'Discount' => 'Sibling Discount',
            'Discount Amount' => '105.00',
            Attr::META_ITEM_DISCOUNT_TOTAL => '105',
        ])));
        $row = $this->report()['by_ref']['204-2041'];

        $this->assertSame('420.00', $row['final_price']);
        $this->assertSame('0.00', $row['discount_real']);
        $this->assertSame('Yes', $row['discount_in_price']);
    }

    public function test_normal_coupon_discount_is_base_minus_final(): void {
        $this->addCouponLine(205, 2051);
        $row = $this->report()['by_ref']['205-2051'];

        $this->assertSame('100.00', $row['base_price']);
        $this->assertSame('90.00', $row['final_price']);
        $this->assertSame('10.00', $row['discount_real']);
        $this->assertSame(10.0, $row['discount_real_raw']);
        $this->assertSame('10.00', $row['discount_amount']);
        $this->assertFalse($row['discount_in_price_raw']);
        $this->assertSame('', $row['discount_in_price']);
    }

    public function test_footer_real_discount_is_the_sum_of_base_minus_final_not_the_listed_amounts(): void {
        $this->addFlatEntryLine(201, 2011);
        $this->addInPriceLine(202, 2021);
        $this->addCouponLine(205, 2051);
        $report = $this->report();
        $totals = $report['totals'];

        $this->assertEqualsWithDelta(10.0, $totals['discount_real'], 0.001);
        $this->assertEqualsWithDelta(67.0 + 60.0 + 10.0, $totals['discount_amount'], 0.001, 'Listed amounts are still summed for description');
        $this->assertEqualsWithDelta($totals['base_price'] - $totals['final_price'], $totals['discount_real'], 0.001);
        $this->assertEqualsWithDelta(10.0, intersoccer_reports_totals_real_discount($totals), 0.001);

        // The event-date filter path recomputes the same total from the rows.
        $recomputed = intersoccer_brp_recompute_totals($report['data'], $report['revenue_by_type']);
        $this->assertEqualsWithDelta(10.0, $recomputed['totals']['discount_real'], 0.001);
    }

    public function test_final_price_helper_never_takes_a_line_level_entry_off_again(): void {
        $flat = [['name' => 'Sibling Discount', 'type' => 'sibling', 'amount' => 67.0, 'source' => 'legacy_item_meta']];
        $same_season = [['name' => 'Same Season Discount', 'type' => 'same_season', 'amount' => 60.0, 'source' => 'legacy_item_meta']];
        $pro_rata = [['name' => 'Pro-rata', 'type' => 'other', 'amount' => 30.0, 'source' => 'legacy_item_meta']];

        $this->assertEquals(500.0, intersoccer_financial_line_final_price(500.0, 500.0, 67.0, $flat));
        $this->assertEquals(60.0, intersoccer_financial_line_final_price(60.0, 60.0, 60.0, $same_season));
        $this->assertEquals(90.0, intersoccer_financial_line_final_price(90.0, 90.0, 30.0, $pro_rata));
        // An order fee that is not in the line is still taken off.
        $fee = [['name' => 'Referral Credits Discount', 'type' => 'referral_points', 'amount' => 15.0, 'source' => 'order_fee']];
        $this->assertEquals(510.0, intersoccer_financial_line_final_price(525.0, 525.0, 15.0, $fee));
    }

    public function test_real_discount_and_flag_helpers(): void {
        $this->assertSame(10.0, intersoccer_financial_real_discount(100.0, 90.0));
        $this->assertSame(0.0, intersoccer_financial_real_discount(100.0, 100.0));
        $this->assertSame(0.0, intersoccer_financial_real_discount(100.0, 120.0), 'Never below zero');
        $this->assertFalse(intersoccer_financial_discount_already_in_price(10.0, 100.0, 90.0));
        $this->assertTrue(intersoccer_financial_discount_already_in_price(67.0, 500.0, 500.0));
        $this->assertFalse(intersoccer_financial_discount_already_in_price(0.0, 100.0, 100.0));
        $this->assertSame(['discount_real', 'discount_in_price'], array_keys(intersoccer_reports_discount_check_columns()));
    }

    public function test_on_screen_notes_match_the_new_logic_and_say_stripe_fees_are_not_deducted(): void {
        ob_start();
        intersoccer_render_revenue_by_type_table(
            ['Camp' => ['gross' => 100.0, 'final' => 90.0, 'net' => 90.0, 'net_percent' => 100.0, 'count' => 1]],
            ['final_price' => 90.0, 'reimbursement' => 0.0]
        );
        $html = (string) ob_get_clean();
        $this->assertStringNotContainsString('Final = Gross − discounts.', $html);
        $this->assertStringContainsString('the real discount is Gross − Final', $html);
        $this->assertStringContainsString('Stripe fees are not deducted', $html);
        $this->assertStringContainsString('The "Listed discount not taken from price" column shows Yes in two cases', $html);
        $this->assertStringContainsString('a listed discount that was never taken off the price', $html);
        $this->assertStringContainsString('a discount that is already in the line price and is not deducted again', $html);

        ob_start();
        intersoccer_render_enhanced_booking_totals([
            'bookings' => 1, 'places' => 1, 'base_price' => 100.0, 'discount_amount' => 67.0, 'discount_real' => 10.0,
            'final_price' => 90.0, 'reimbursement' => 0.0, 'zero_total_buyclub_bookings' => 0,
        ]);
        $footer = (string) ob_get_clean();
        $this->assertStringContainsString('Real Discounts (Base − Final):', $footer);
        $this->assertStringContainsString('Listed discounts (description only, not money)', $footer);
        $listed_pos = strpos($footer, 'Listed discounts (description only, not money)');
        $real_pos = strpos($footer, 'Real Discounts (Base − Final):');
        $this->assertGreaterThan($listed_pos, $real_pos, 'The Real Discounts money figure sits right after the listed group');
        $this->assertStringContainsString('CHF 10.00', $footer);
        $this->assertStringContainsString('Stripe fees are not deducted', $footer);
    }

    public function test_excel_export_has_the_real_discount_column_and_footer(): void {
        if (!class_exists('ZipArchive')) {
            $this->markTestSkipped('Reading .xlsx back needs the zip extension.');
        }
        $this->addCouponLine(205, 2051);
        $this->addFlatEntryLine(201, 2011);
        $report = $this->report();
        $built = intersoccer_office365_build_booking_report_xlsx(
            $report, '', '', 2026, ['ref', 'base_price', 'discount_amount', 'discount_real', 'discount_in_price', 'final_price']
        );
        $file = tempnam(sys_get_temp_dir(), 'brd');
        file_put_contents($file, $built['content']);
        $cells = IOFactory::load($file)->getSheet(0)->toArray(null, false, false, false);
        unlink($file);

        $this->assertSame('Total Discount (listed) (CHF)', $cells[0][2]);
        $this->assertSame('Real Discount (Base − Final) (CHF)', $cells[0][3]);
        $this->assertSame('Listed discount not taken from price', $cells[0][4]);
        $by_ref = [];
        foreach (array_slice($cells, 1, 2) as $row) {
            $by_ref[$row[0]] = $row;
        }
        $this->assertEquals(10.0, $by_ref['205-2051'][3]);
        $this->assertEquals(0.0, $by_ref['201-2011'][3]);
        $this->assertSame('Yes', $by_ref['201-2011'][4]);

        $summary = [];
        foreach ($cells as $row) {
            if (isset($row[0]) && is_string($row[0]) && $row[0] !== '') {
                $summary[$row[0]] = $row;
            }
        }
        $this->assertEquals(10.0, $summary['Real Discounts (Base − Final):'][1]);
        $this->assertEquals(77.0, $summary['Total Discounts:'][1]);
        $this->assertArrayHasKey('Listed discounts (description only, not money)', $summary);

        $labels = array_map(static function ($row) { return $row[0] ?? null; }, $cells);
        $listed_row = array_search('Listed discounts (description only, not money)', $labels, true);
        $other_row = array_search('- Other Discounts:', $labels, true);
        $real_row = array_search('Real Discounts (Base − Final):', $labels, true);
        $this->assertLessThan($other_row, $listed_row);
        $this->assertSame($other_row + 1, $real_row, 'Real Discounts is the row right after the listed category rows');
    }

    /** The review's example: a flat line-level 67 plus a coupon that also takes 67 off the total. */
    public function test_line_level_entry_and_a_coupon_gap_of_the_same_size_are_both_counted(): void {
        $breakdown = [
            ['name' => 'Sibling Discount', 'type' => 'sibling', 'amount' => 67.0, 'source' => 'legacy_item_meta'],
            ['name' => 'SYNTH67', 'type' => 'coupon', 'amount' => 67.0, 'source' => 'woocommerce_coupon'],
        ];
        $this->assertEquals(433.0, intersoccer_financial_line_final_price(500.0, 433.0, 134.0, $breakdown));

        // A bigger coupon gap works the same way.
        $bigger = [
            ['name' => 'Sibling Discount', 'type' => 'sibling', 'amount' => 67.0, 'source' => 'legacy_item_meta'],
            ['name' => 'SYNTH90', 'type' => 'coupon', 'amount' => 90.0, 'source' => 'woocommerce_coupon'],
        ];
        $this->assertEquals(410.0, intersoccer_financial_line_final_price(500.0, 410.0, 157.0, $bigger));

        // A line-level entry plus an order-level coupon that is not in the line total: only the coupon comes off.
        $not_in_line = [
            ['name' => 'Sibling Discount', 'type' => 'sibling', 'amount' => 67.0, 'source' => 'legacy_item_meta'],
            ['name' => 'SYNTH20', 'type' => 'coupon', 'amount' => 20.0, 'source' => 'woocommerce_coupon'],
        ];
        $this->assertEquals(480.0, intersoccer_financial_line_final_price(500.0, 500.0, 87.0, $not_in_line));
    }

    public function test_line_level_entry_plus_coupon_gap_through_the_service(): void {
        ReportAccuracyStore::addOrder($this->attributedOrder(206)->addLine(new FakeLineItem(2061, ['subtotal' => 500.0, 'total' => 433.0], [
            Attr::META_ITEM_DISCOUNT_TOTAL => '134',
            Attr::META_ITEM_DISCOUNTS => [
                ['name' => 'Sibling Discount', 'type' => 'sibling', 'amount' => 67.0, 'source' => 'legacy_item_meta'],
                ['name' => 'SYNTH67', 'type' => 'coupon', 'amount' => 67.0, 'source' => 'woocommerce_coupon'],
            ],
        ]))->addCoupon(new FakeCoupon('SYNTH67', 67.0)));
        $row = $this->report()['by_ref']['206-2061'];

        $this->assertSame('433.00', $row['final_price']);
        $this->assertSame(433.0, $row['net_ex_vat']);
        $this->assertSame('67.00', $row['discount_real']);
        $this->assertSame('134.00', $row['discount_amount']);
        $this->assertSame('Yes', $row['discount_in_price'], 'The listed amount is bigger than the real reduction');
    }

    public function test_breakdown_entries_with_no_source_follow_their_type(): void {
        $same_season = [['name' => 'Same Season Discount', 'type' => 'same_season', 'amount' => 60.0]];
        $pro_rata = [['name' => 'Pro-rata', 'type' => 'other', 'amount' => 30.0]];
        $no_type = [['name' => 'Sibling Discount', 'amount' => 67.0]];
        $coupon = [['name' => 'SYNTH10', 'type' => 'coupon', 'amount' => 10.0]];

        $this->assertEquals(60.0, intersoccer_financial_line_final_price(60.0, 60.0, 60.0, $same_season));
        $this->assertEquals(90.0, intersoccer_financial_line_final_price(90.0, 90.0, 30.0, $pro_rata));
        $this->assertEquals(500.0, intersoccer_financial_line_final_price(500.0, 500.0, 67.0, $no_type));
        // A coupon with no source is order-level: still taken off when it is not in the line total.
        $this->assertEquals(90.0, intersoccer_financial_line_final_price(100.0, 100.0, 10.0, $coupon));
        // And not taken off twice when the line total already has it.
        $this->assertEquals(90.0, intersoccer_financial_line_final_price(100.0, 90.0, 10.0, $coupon));
    }

    public function test_same_season_entry_with_no_source_is_not_taken_off_again_through_the_service(): void {
        ReportAccuracyStore::addOrder($this->attributedOrder(207)->addLine(new FakeLineItem(2071, ['subtotal' => 120.0, 'total' => 120.0], [
            Attr::META_ITEM_DISCOUNT_TOTAL => '60',
            Attr::META_ITEM_DISCOUNTS => [['name' => 'Same Season Discount', 'type' => 'same_season', 'amount' => 60.0]],
        ])));
        $row = $this->report()['by_ref']['207-2071'];

        $this->assertSame('120.00', $row['final_price']);
        $this->assertSame('0.00', $row['discount_real']);
        $this->assertSame('Yes', $row['discount_in_price']);
    }

    public function test_line_discount_amount_with_no_discount_name_is_not_taken_off_again(): void {
        ReportAccuracyStore::addOrder($this->attributedOrder(208)->addLine(new FakeLineItem(2081, ['subtotal' => 80.0, 'total' => 80.0], [
            'Discount Amount' => '40.00',
        ])));
        $row = $this->report()['by_ref']['208-2081'];

        $this->assertSame('80.00', $row['final_price']);
        $this->assertSame('0.00', $row['discount_real']);
        $this->assertSame('Yes', $row['discount_in_price']);
    }

    public function test_order_level_coupon_not_in_the_line_total_is_taken_off_once_through_the_service(): void {
        ReportAccuracyStore::addOrder($this->attributedOrder(209)->addLine(new FakeLineItem(2091, ['subtotal' => 100.0, 'total' => 100.0], [
            Attr::META_ITEM_DISCOUNT_TOTAL => '10',
            Attr::META_ITEM_DISCOUNTS => [
                ['name' => 'SYNTH10', 'type' => 'coupon', 'amount' => 10.0, 'source' => 'woocommerce_coupon'],
            ],
        ]))->addCoupon(new FakeCoupon('SYNTH10', 10.0)));
        $row = $this->report()['by_ref']['209-2091'];

        $this->assertSame('90.00', $row['final_price']);
        $this->assertSame('10.00', $row['discount_real']);
        $this->assertSame(90.0, $row['net_ex_vat']);
        $this->assertFalse($row['discount_in_price_raw']);
    }

    public function test_zero_total_and_base_below_final_lines_through_the_service(): void {
        // Zero total: the whole price was taken off by a coupon.
        ReportAccuracyStore::addOrder($this->attributedOrder(210)->addLine(new FakeLineItem(2101, ['subtotal' => 100.0, 'total' => 0.0], [
            Attr::META_ITEM_DISCOUNT_TOTAL => '100',
            Attr::META_ITEM_DISCOUNTS => [
                ['name' => 'SYNTH100', 'type' => 'coupon', 'amount' => 100.0, 'source' => 'woocommerce_coupon'],
            ],
        ]))->addCoupon(new FakeCoupon('SYNTH100', 100.0)));
        // Base below Final: no discount and a total higher than the subtotal.
        ReportAccuracyStore::addOrder($this->attributedOrder(211)->addLine(new FakeLineItem(2111, ['subtotal' => 50.0, 'total' => 80.0])));
        $report = $this->report();

        $zero = $report['by_ref']['210-2101'];
        $this->assertSame('0.00', $zero['final_price']);
        $this->assertSame('100.00', $zero['discount_real']);
        $this->assertFalse($zero['discount_in_price_raw']);

        $above = $report['by_ref']['211-2111'];
        $this->assertSame('80.00', $above['final_price']);
        $this->assertSame('0.00', $above['discount_real'], 'Real discount is never below zero');
        $this->assertSame('', $above['discount_in_price']);
        $this->assertEqualsWithDelta(100.0, $report['totals']['discount_real'], 0.001);
    }

    public function test_cancelled_lines_are_left_out_of_the_real_discount_total(): void {
        $rows = [
            ['base_price_raw' => 100.0, 'final_price_raw' => 90.0, 'discount_raw' => 10.0, 'discount_real_raw' => 10.0, 'reimbursement_raw' => 0.0, 'product_type' => 'Camp'],
            ['base_price_raw' => 100.0, 'final_price_raw' => 40.0, 'discount_raw' => 60.0, 'discount_real_raw' => 60.0, 'reimbursement_raw' => 0.0, 'product_type' => 'Camp', '_brp_cancelled' => true],
            ['base_price_raw' => 0.0, 'final_price_raw' => 0.0, 'discount_raw' => 0.0, 'discount_real_raw' => 0.0, 'reimbursement_raw' => 0.0, 'product_type' => 'Camp'],
            ['base_price_raw' => 50.0, 'final_price_raw' => 80.0, 'discount_raw' => 0.0, 'discount_real_raw' => 0.0, 'reimbursement_raw' => 0.0, 'product_type' => 'Camp'],
        ];
        $result = intersoccer_brp_recompute_totals($rows, ['Camp' => []]);

        $this->assertEqualsWithDelta(10.0, $result['totals']['discount_real'], 0.001);
        $this->assertSame(3, $result['totals']['bookings']);
        $this->assertEqualsWithDelta(170.0, $result['totals']['final_price'], 0.001);
    }

    public function test_excel_discount_rate_uses_the_real_discount_and_effectiveness_sits_in_the_listed_group(): void {
        if (!class_exists('ZipArchive')) {
            $this->markTestSkipped('Reading .xlsx back needs the zip extension.');
        }
        $this->addCouponLine(205, 2051);
        $this->addFlatEntryLine(201, 2011);
        $built = intersoccer_office365_build_booking_report_xlsx($this->report(), '', '', 2026, ['ref', 'base_price', 'final_price']);
        $file = tempnam(sys_get_temp_dir(), 'brd');
        file_put_contents($file, $built['content']);
        $cells = IOFactory::load($file)->getSheet(0)->toArray(null, false, false, false);
        unlink($file);

        $labels = array_map(static function ($row) { return $row[0] ?? null; }, $cells);
        $rate_row = array_search('Discount Rate:', $labels, true);
        $this->assertNotFalse($rate_row);
        // Real discounts 10 of gross 600; the listed 77 would give a different rate.
        $this->assertEqualsWithDelta(10.0 / 600.0, (float) $cells[$rate_row][1], 0.000001);

        $total_row = array_search('Total Discounts:', $labels, true);
        $effectiveness_row = array_search('Discount Effectiveness (listed):', $labels, true);
        $listed_row = array_search('Listed discounts (description only, not money)', $labels, true);
        $real_row = array_search('Real Discounts (Base − Final):', $labels, true);
        $this->assertNotFalse($effectiveness_row);
        $this->assertGreaterThan($listed_row, $effectiveness_row);
        $this->assertLessThan($real_row, $effectiveness_row);
        $this->assertSame($total_row + 1, $effectiveness_row);
        $this->assertFalse(array_search('Discount Effectiveness:', $labels, true));
    }
}
