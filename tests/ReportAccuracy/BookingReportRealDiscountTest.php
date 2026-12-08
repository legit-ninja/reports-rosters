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
        $this->assertEquals(10.0, $summary['Real Discounts (Base - Final):'][1]);
        $this->assertEquals(77.0, $summary['Total Discounts:'][1]);
        $this->assertArrayHasKey('Listed discounts (description only, not money)', $summary);

        $labels = array_map(static function ($row) { return $row[0] ?? null; }, $cells);
        $listed_row = array_search('Listed discounts (description only, not money)', $labels, true);
        $other_row = array_search('- Other Discounts:', $labels, true);
        $real_row = array_search('Real Discounts (Base - Final):', $labels, true);
        $this->assertLessThan($other_row, $listed_row);
        $this->assertSame($other_row + 1, $real_row, 'Real Discounts is the row right after the listed category rows');
    }
}
