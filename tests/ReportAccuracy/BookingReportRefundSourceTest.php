<?php
/**
 * Booking Report reimbursement: WooCommerce refund records are the source of truth.
 *
 * Synthetic data only. No real order ids, item ids, amounts or names.
 */

namespace InterSoccer\ReportsRosters\Tests\ReportAccuracy;

use InterSoccer\ReportsRosters\Core\Database;
use InterSoccer\ReportsRosters\Core\Logger;
use InterSoccer\ReportsRosters\Services\FinancialReportService;
use InterSoccer\ReportsRosters\Services\OrderFinancialAttributionService as Attr;
use InterSoccer\ReportsRosters\Services\ProductTypeClassifierService;
use InterSoccer\ReportsRosters\Tests\TestCase;

require_once __DIR__ . '/ReportAccuracyFixtures.php';

class BookingReportRefundSourceTest extends TestCase {

    /** @var FakeBookingWpdb */
    private $wpdb;

    protected function setUp(): void {
        parent::setUp();
        ReportAccuracyStore::reset();
        $this->wpdb = new FakeBookingWpdb();
    }

    private function service(): FinancialReportService {
        $database = $this->createMock(Database::class);
        $database->method('get_wpdb')->willReturn($this->wpdb);
        $classifier = $this->createMock(ProductTypeClassifierService::class);
        $classifier->method('classifyOrderItem')->willReturn(ProductTypeClassifierService::TYPE_CAMP);
        return new FinancialReportService($this->createMock(Logger::class), $database, $classifier);
    }

    private function report(?FinancialReportService $service = null): array {
        $service = $service ?? $this->service();
        $result = $service->getFinancialBookingReport('2025-01-01', '2026-12-31');
        $by_ref = [];
        foreach ($result['data'] as $row) {
            $by_ref[$row['ref']] = $row;
        }
        $result['by_ref'] = $by_ref;
        return $result;
    }

    private function attributedOrder(int $id, string $status = 'completed'): FakeOrder {
        return (new FakeOrder($id, $status, '2026-07-01 10:00:00'))->setMeta(Attr::META_ORDER_ATTRIBUTION_AT, '2026-07-01 10:00:05');
    }

    private static function money($v): float {
        return round((float) str_replace(',', '', (string) $v), 2);
    }

    private static function sumReimbursement(array $result, int $order_id): float {
        $sum = 0.0;
        foreach ($result['data'] as $row) {
            if ((int) $row['order_id'] === $order_id) {
                $sum += (float) $row['reimbursement_raw'];
            }
        }
        return round($sum, 2);
    }

    /** Order refunded once; the line has both the stored item refund meta and a matching WC refund line. */
    public function test_order_refunded_once_counts_refund_once(): void {
        $order = $this->attributedOrder(9001)->addLine(new FakeLineItem(90011, ['subtotal' => 120.0, 'total' => 120.0], [
            Attr::META_ITEM_REFUND => '80.00',
        ]));
        $order->addRefund(new FakeRefund(90019, 80.0, [new FakeRefundLine(90011, -80.0)]));
        ReportAccuracyStore::addOrder($order);

        $result = $this->report();
        $row = $result['by_ref']['9001-90011'];

        $this->assertSame(80.0, self::money($row['reimbursement']));
        $this->assertSame(80.0, self::money($result['totals']['reimbursement']));
        $this->assertSame(40.0, round((float) $result['totals']['final_price'] - (float) $result['totals']['reimbursement'], 2));
    }

    /** Stored item refund meta doubled by a repeated attribution run; the WC refund record wins. */
    public function test_doubled_stored_item_refund_meta_is_not_used_when_wc_refund_exists(): void {
        $order = $this->attributedOrder(9002)->addLine(new FakeLineItem(90021, ['subtotal' => 150.0, 'total' => 150.0], [
            Attr::META_ITEM_REFUND => '120.00', // stored twice (60 + 60)
        ]));
        $order->addRefund(new FakeRefund(90029, 60.0, [new FakeRefundLine(90021, -60.0)]));
        ReportAccuracyStore::addOrder($order);

        $result = $this->report();

        $this->assertSame(60.0, self::money($result['by_ref']['9002-90021']['reimbursement']));
        $this->assertSame(60.0, self::money($result['totals']['reimbursement']));
    }

    /** Partial refund linked to one item on a two-item order. */
    public function test_partial_refund_linked_to_one_item_of_two(): void {
        $order = $this->attributedOrder(9003)
            ->addLine(new FakeLineItem(90031, ['subtotal' => 100.0, 'total' => 100.0]))
            ->addLine(new FakeLineItem(90032, ['subtotal' => 300.0, 'total' => 300.0]));
        $order->addRefund(new FakeRefund(90039, 40.0, [new FakeRefundLine(90031, -40.0)]));
        ReportAccuracyStore::addOrder($order);

        $result = $this->report();

        $this->assertSame(40.0, self::money($result['by_ref']['9003-90031']['reimbursement']));
        $this->assertSame(0.0, self::money($result['by_ref']['9003-90032']['reimbursement']));
        $this->assertSame(40.0, self::sumReimbursement($result, 9003));
    }

    /** Order-level refund with no item links is split proportionally by line total. */
    public function test_order_level_refund_without_links_is_split_proportionally(): void {
        $order = $this->attributedOrder(9004)
            ->addLine(new FakeLineItem(90041, ['subtotal' => 100.0, 'total' => 100.0]))
            ->addLine(new FakeLineItem(90042, ['subtotal' => 300.0, 'total' => 300.0]));
        $order->addRefund(new FakeRefund(90049, 80.0, []));
        ReportAccuracyStore::addOrder($order);

        $result = $this->report();

        $this->assertSame(20.0, self::money($result['by_ref']['9004-90041']['reimbursement']));
        $this->assertSame(60.0, self::money($result['by_ref']['9004-90042']['reimbursement']));
        $this->assertSame(80.0, self::sumReimbursement($result, 9004));
    }

    /** Too low before: attributed order refunded later, no stored item refund meta. */
    public function test_refund_after_attribution_without_item_refund_meta_is_counted(): void {
        $order = $this->attributedOrder(9005)->addLine(new FakeLineItem(90051, ['subtotal' => 200.0, 'total' => 200.0]));
        $order->addRefund(new FakeRefund(90059, 50.0, [new FakeRefundLine(90051, -50.0)]));
        ReportAccuracyStore::addOrder($order);

        $result = $this->report();

        $this->assertSame(50.0, self::money($result['by_ref']['9005-90051']['reimbursement']));
    }

    /** Too low before: fully refunded order (refunded status) with no stored item refund meta. */
    public function test_refunded_status_order_without_item_refund_meta_nets_to_zero(): void {
        $order = $this->attributedOrder(9006, 'refunded')->addLine(new FakeLineItem(90061, ['subtotal' => 250.0, 'total' => 250.0]));
        $order->addRefund(new FakeRefund(90069, 250.0, [new FakeRefundLine(90061, -250.0)]));
        ReportAccuracyStore::addOrder($order);

        $result = $this->report();
        $row = $result['by_ref']['9006-90061'];

        $this->assertSame(250.0, self::money($row['reimbursement']));
        $this->assertSame(0.0, round(self::money($row['final_price']) - self::money($row['reimbursement']), 2));
    }

    /**
     * Too low before: a refund that has refund lines, but one of them names no product line.
     * The unlinked part used to be dropped; now it is split proportionally.
     */
    public function test_refund_with_unlinked_part_allocates_remainder(): void {
        $order = $this->attributedOrder(9007)
            ->addLine(new FakeLineItem(90071, ['subtotal' => 100.0, 'total' => 100.0]))
            ->addLine(new FakeLineItem(90072, ['subtotal' => 100.0, 'total' => 100.0]));
        // Refund total 90: 30 linked to the first line, 60 not linked to any product line.
        $order->addRefund(new FakeRefund(90079, 90.0, [
            new FakeRefundLine(90071, -30.0),
            new FakeRefundLine(0, -60.0),
        ]));
        ReportAccuracyStore::addOrder($order);

        $result = $this->report();

        $this->assertSame(60.0, self::money($result['by_ref']['9007-90071']['reimbursement']));
        $this->assertSame(30.0, self::money($result['by_ref']['9007-90072']['reimbursement']));
        $this->assertSame(90.0, self::sumReimbursement($result, 9007));
    }

    /**
     * Taxed, item-linked refund with tax recorded on the refund line. The refund total
     * includes tax; Reimbursement must be the tax-exclusive amount, like Final Price.
     */
    public function test_taxed_item_linked_refund_uses_refund_line_tax(): void {
        $order = $this->attributedOrder(9011)->addLine(new FakeLineItem(90111, ['subtotal' => 100.0, 'total' => 100.0], [
            '_line_tax' => '10.00',
        ]));
        // Refund total 55 = 50 excluding tax + 5 tax, linked to the line.
        $order->addRefund(new FakeRefund(90119, 55.0, [new FakeRefundLine(90111, -50.0, 5.0)]));
        ReportAccuracyStore::addOrder($order);

        $result = $this->report();

        $this->assertSame(50.0, self::money($result['by_ref']['9011-90111']['reimbursement']));
        $this->assertSame(50.0, self::money($result['totals']['reimbursement']));
    }

    /**
     * Taxed, item-linked refund with no tax recorded on the refund line: the original
     * line's tax ratio is used to find the tax inside the refund total.
     */
    public function test_taxed_item_linked_refund_without_refund_line_tax_uses_line_ratio(): void {
        $order = $this->attributedOrder(9012)->addLine(new FakeLineItem(90121, ['subtotal' => 200.0, 'total' => 200.0], [
            '_line_tax' => '20.00',
        ]));
        // Refund total 110 = 100 excluding tax + 10 tax.
        $order->addRefund(new FakeRefund(90129, 110.0, [new FakeRefundLine(90121, -100.0)]));
        ReportAccuracyStore::addOrder($order);

        $result = $this->report();

        $this->assertSame(100.0, self::money($result['by_ref']['9012-90121']['reimbursement']));
    }

    /** Taxed order-level refund with no item links, split proportionally, on the tax-exclusive basis. */
    public function test_taxed_order_level_refund_is_split_proportionally_excluding_tax(): void {
        $order = $this->attributedOrder(9013)
            ->addLine(new FakeLineItem(90131, ['subtotal' => 100.0, 'total' => 100.0], ['_line_tax' => '10.00']))
            ->addLine(new FakeLineItem(90132, ['subtotal' => 300.0, 'total' => 300.0], ['_line_tax' => '30.00']));
        // Order-level refund 88 = 80 excluding tax + 8 tax.
        $order->addRefund(new FakeRefund(90139, 88.0, []));
        ReportAccuracyStore::addOrder($order);

        $result = $this->report();

        $this->assertSame(20.0, self::money($result['by_ref']['9013-90131']['reimbursement']));
        $this->assertSame(60.0, self::money($result['by_ref']['9013-90132']['reimbursement']));
        $this->assertSame(80.0, self::sumReimbursement($result, 9013));
    }

    /** No WooCommerce refund records: Reimbursement is 0, and the stored item refund meta is not read. */
    public function test_stored_item_refund_meta_without_wc_refunds_counts_as_zero(): void {
        $order = $this->attributedOrder(9008)->addLine(new FakeLineItem(90081, ['subtotal' => 100.0, 'total' => 100.0], [
            Attr::META_ITEM_REFUND => '25.00',
        ]));
        ReportAccuracyStore::addOrder($order);

        $result = $this->report();

        $this->assertSame(0.0, self::money($result['by_ref']['9008-90081']['reimbursement']));
        $this->assertSame(0.0, self::money($result['totals']['reimbursement']));
    }

    /** Revenue by Type net matches the totals row net even when a refund exceeds the line's final price. */
    public function test_revenue_by_type_net_matches_totals_net(): void {
        $order = $this->attributedOrder(9009)->addLine(new FakeLineItem(90091, ['subtotal' => 50.0, 'total' => 50.0]));
        $order->addRefund(new FakeRefund(90099, 70.0, []));
        ReportAccuracyStore::addOrder($order);

        $result = $this->report();
        $type_net = 0.0;
        foreach ($result['revenue_by_type'] as $values) {
            $type_net += (float) $values['net'];
        }
        $totals_net = (float) $result['totals']['final_price'] - (float) $result['totals']['reimbursement'];

        $this->assertSame(70.0, self::money($result['totals']['reimbursement']));
        $this->assertSame(round($totals_net, 2), round($type_net, 2));
    }

    /** The report does not write order or item meta. */
    public function test_report_does_not_write_order_or_item_meta(): void {
        $order = $this->attributedOrder(9010)->addLine(new FakeLineItem(90101, ['subtotal' => 100.0, 'total' => 100.0]));
        $order->addRefund(new FakeRefund(90109, 30.0, [new FakeRefundLine(90101, -30.0)]));
        ReportAccuracyStore::addOrder($order);
        ReportAccuracyStore::$writes = [];

        $this->report();

        $this->assertSame([], ReportAccuracyStore::$writes);
    }

    /** Line shares of one refund add up exactly to the refund's tax-exclusive total (largest remainder). */
    public function test_taxed_order_level_split_shares_add_up_exactly(): void {
        $order = $this->attributedOrder(9101);
        foreach ([91011, 91012, 91013] as $id) {
            $order->addLine(new FakeLineItem($id, ['subtotal' => 100.0, 'total' => 100.0], ['_line_tax' => '8.10']));
        }
        // 100 including tax over three equal lines; 100 / 1.081 = 92.5069 -> 92.51.
        // Rounding each share on its own gives 92.50.
        $order->addRefund(new FakeRefund(91019, 100.0, []));
        ReportAccuracyStore::addOrder($order);

        $result = $this->report();
        $this->assertSame(92.51, self::sumReimbursement($result, 9101));
        $this->assertSame(92.51, self::money($result['totals']['reimbursement']));
        foreach ([91011, 91012, 91013] as $id) {
            $share = self::money($result['by_ref']['9101-' . $id]['reimbursement']);
            $this->assertTrue($share === 30.83 || $share === 30.84, 'share ' . $share);
        }
    }

    /** Several taxed refunds on one order: each refund counts once, all on the tax-exclusive basis. */
    public function test_several_taxed_refunds_on_one_order(): void {
        $order = $this->attributedOrder(9102)
            ->addLine(new FakeLineItem(91021, ['subtotal' => 100.0, 'total' => 100.0], ['_line_tax' => '10.00']))
            ->addLine(new FakeLineItem(91022, ['subtotal' => 200.0, 'total' => 200.0], ['_line_tax' => '20.00']));
        // Linked: 40 + 4 tax on the first line.
        $order->addRefund(new FakeRefund(91027, 44.0, [new FakeRefundLine(91021, -40.0, 4.0)]));
        // Linked: 100 on the second line, tax not recorded (line ratio 10%).
        $order->addRefund(new FakeRefund(91028, 110.0, [new FakeRefundLine(91022, -100.0)]));
        // Order-level 33 including tax, split 1:2 -> 11 and 22 -> 10 and 20 excluding tax.
        $order->addRefund(new FakeRefund(91029, 33.0, []));
        ReportAccuracyStore::addOrder($order);

        $result = $this->report();
        $this->assertSame(50.0, self::money($result['by_ref']['9102-91021']['reimbursement']));
        $this->assertSame(120.0, self::money($result['by_ref']['9102-91022']['reimbursement']));
        $this->assertSame(170.0, self::money($result['totals']['reimbursement']));
    }

    /** A refund larger than the line it lands on is kept in full, not capped at the line total. */
    public function test_refund_larger_than_line(): void {
        $order = $this->attributedOrder(9103)->addLine(new FakeLineItem(91031, ['subtotal' => 50.0, 'total' => 50.0]));
        $order->addRefund(new FakeRefund(91039, 70.0, []));
        ReportAccuracyStore::addOrder($order);

        $result = $this->report();
        $this->assertSame(70.0, self::money($result['by_ref']['9103-91031']['reimbursement']));
        $this->assertSame(70.0, self::money($result['totals']['reimbursement']));
    }

    /** Refund line with a recorded tax of 0 on a taxed line is tax-free; the line ratio is not used. */
    public function test_zero_tax_refund_line_on_taxed_line_is_tax_free(): void {
        $order = $this->attributedOrder(9104)
            ->addLine(new FakeLineItem(91041, ['subtotal' => 100.0, 'total' => 100.0], ['_line_tax' => '10.00']));
        // 50 linked with tax 0, plus 11 unlinked (10 + 1 tax by the line ratio).
        $order->addRefund(new FakeRefund(91049, 61.0, [new FakeRefundLine(91041, -50.0, 0.0)]));
        ReportAccuracyStore::addOrder($order);

        $result = $this->report();
        // With the old ratio fallback the linked part would count as 55 including tax: 50 + 6/1.1 = 55.45.
        $this->assertSame(60.0, self::money($result['by_ref']['9104-91041']['reimbursement']));
    }

    /** Only orders named by the one refund-parent query are loaded for refunds. */
    public function test_refund_records_loaded_only_for_orders_with_refunds(): void {
        $with = $this->attributedOrder(9105)->addLine(new FakeLineItem(91051, ['subtotal' => 100.0, 'total' => 100.0], [
            Attr::META_ITEM_REFUND => '80.00',
        ]));
        $with->addRefund(new FakeRefund(91059, 40.0, [new FakeRefundLine(91051, -40.0)]));
        $hidden = $this->attributedOrder(9106)->addLine(new FakeLineItem(91061, ['subtotal' => 100.0, 'total' => 100.0], [
            Attr::META_ITEM_REFUND => '25.00',
        ]));
        $hidden->addRefund(new FakeRefund(91069, 30.0, [new FakeRefundLine(91061, -30.0)]));
        ReportAccuracyStore::addOrder($with);
        ReportAccuracyStore::addOrder($hidden);
        // The refund-parent query does not name order 9106, so its refund records are
        // not read, and the stored meta is not used either: Reimbursement is 0.
        $this->wpdb->hiddenRefundParents = [9106];

        $result = $this->report();
        $this->assertSame(40.0, self::money($result['by_ref']['9105-91051']['reimbursement']));
        $this->assertSame(0.0, self::money($result['by_ref']['9106-91061']['reimbursement']));

        $this->wpdb->hiddenRefundParents = [];
        $this->wpdb->refundParentQueryFails = true;
        $result = $this->report();
        $this->assertSame(40.0, self::money($result['by_ref']['9105-91051']['reimbursement']));
        $this->assertSame(30.0, self::money($result['by_ref']['9106-91061']['reimbursement']));

        $refund_queries = array_filter($this->wpdb->queries, static function ($q) {
            return strpos($q, "'shop_order_refund'") !== false;
        });
        $this->assertCount(2, $refund_queries);
    }

    /** The refund cache lives for one report run: a second run on the same service sees a new refund. */
    public function test_refund_cache_is_scoped_to_one_report_run(): void {
        $order = $this->attributedOrder(9107)->addLine(new FakeLineItem(91071, ['subtotal' => 100.0, 'total' => 100.0]));
        $order->addRefund(new FakeRefund(91078, 20.0, [new FakeRefundLine(91071, -20.0)]));
        ReportAccuracyStore::addOrder($order);
        $service = $this->service();

        $first = $this->report($service);
        $this->assertSame(20.0, self::money($first['totals']['reimbursement']));

        $order->addRefund(new FakeRefund(91079, 30.0, [new FakeRefundLine(91071, -30.0)]));
        $second = $this->report($service);
        $this->assertSame(50.0, self::money($second['totals']['reimbursement']));
    }
}
