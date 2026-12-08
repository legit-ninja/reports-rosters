<?php
/**
 * Refund attribution is idempotent and keyed by WooCommerce refund ID.
 * All fixtures are synthetic: made-up ids and amounts.
 */

namespace InterSoccer\ReportsRosters\Tests\Services;

use InterSoccer\ReportsRosters\Core\Logger;
use InterSoccer\ReportsRosters\Services\OrderFinancialAttributionService as Attr;
use InterSoccer\ReportsRosters\Tests\ReportAccuracy\FakeLineItem;
use InterSoccer\ReportsRosters\Tests\ReportAccuracy\FakeOrder;
use InterSoccer\ReportsRosters\Tests\ReportAccuracy\FakeRefund;
use InterSoccer\ReportsRosters\Tests\ReportAccuracy\FakeRefundLine;
use InterSoccer\ReportsRosters\Tests\ReportAccuracy\ReportAccuracyStore;
use InterSoccer\ReportsRosters\Tests\TestCase;

require_once dirname(__DIR__) . '/ReportAccuracy/ReportAccuracyFixtures.php';

class RefundAttributionIdempotentTest extends TestCase {

    /** @var Attr */
    private $service;

    protected function setUp(): void {
        parent::setUp();
        ReportAccuracyStore::reset();
        $this->service = new Attr($this->createMock(Logger::class));
    }

    private function stored(int $item_id): float {
        return (float) ReportAccuracyStore::getItemMeta($item_id, Attr::META_ITEM_REFUND, true);
    }

    private function map(FakeOrder $order) {
        return $order->get_meta(Attr::META_REFUND_ATTRIBUTION_MAP, true);
    }

    /** Two lines of 100 each. */
    private function orderWithTwoLines(int $order_id, int $a, int $b): FakeOrder {
        $order = (new FakeOrder($order_id))
            ->addLine(new FakeLineItem($a, ['subtotal' => 100.0, 'total' => 100.0]))
            ->addLine(new FakeLineItem($b, ['subtotal' => 100.0, 'total' => 100.0]));
        ReportAccuracyStore::addOrder($order);
        return $order;
    }

    public function test_same_refund_attributed_twice_is_stored_once(): void {
        $order = $this->orderWithTwoLines(700, 7001, 7002);
        $refund = new FakeRefund(70001, 40.0, [new FakeRefundLine(7001, 40.0)]);
        $order->addRefund($refund);

        $this->service->attributeOrderRefunds($order, $refund);
        $this->assertEquals(40.0, $this->stored(7001));

        $this->service->attributeOrderRefunds($order, $refund);
        $this->service->attributeOrderRefunds($order, $refund);

        $this->assertEquals(40.0, $this->stored(7001));
        $this->assertEquals(0.0, $this->stored(7002));
        $map = $this->map($order);
        $this->assertIsArray($map);
        $this->assertSame([70001], array_keys($map['refunds']));
    }

    public function test_two_different_refunds_both_count(): void {
        $order = $this->orderWithTwoLines(710, 7101, 7102);
        $first = new FakeRefund(71001, 30.0, [new FakeRefundLine(7101, 30.0)]);
        $second = new FakeRefund(71002, 25.0, [new FakeRefundLine(7101, 25.0)]);
        $order->addRefund($first)->addRefund($second);

        $this->service->attributeOrderRefunds($order, $first);
        $this->service->attributeOrderRefunds($order, $second);
        $this->assertEquals(55.0, $this->stored(7101));

        // Re-running either refund changes nothing.
        $this->service->attributeOrderRefunds($order, $first);
        $this->service->attributeOrderRefunds($order, $second);
        $this->assertEquals(55.0, $this->stored(7101));
    }

    public function test_order_level_refund_split_proportionally_run_twice(): void {
        $order = (new FakeOrder(720))
            ->addLine(new FakeLineItem(7201, ['subtotal' => 100.0, 'total' => 100.0]))
            ->addLine(new FakeLineItem(7202, ['subtotal' => 300.0, 'total' => 300.0]));
        ReportAccuracyStore::addOrder($order);
        $refund = new FakeRefund(72001, 80.0, []);
        $order->addRefund($refund);

        $this->service->attributeOrderRefunds($order, $refund);
        $this->service->attributeOrderRefunds($order, $refund);

        $this->assertEquals(20.0, $this->stored(7201));
        $this->assertEquals(60.0, $this->stored(7202));
    }

    public function test_deleted_refund_drops_out_on_next_run(): void {
        $order = $this->orderWithTwoLines(730, 7301, 7302);
        $first = new FakeRefund(73001, 30.0, [new FakeRefundLine(7301, 30.0)]);
        $second = new FakeRefund(73002, 25.0, [new FakeRefundLine(7301, 25.0)]);
        $order->addRefund($first)->addRefund($second);
        $this->service->attributeOrderRefunds($order, $first);
        $this->service->attributeOrderRefunds($order, $second);
        $this->assertEquals(55.0, $this->stored(7301));

        // The second refund is deleted in WooCommerce; the hook re-runs for the first.
        $order->set_refunds([$first]);
        $this->service->attributeOrderRefunds($order, $first);

        $this->assertEquals(30.0, $this->stored(7301));
    }

    public function test_old_order_doubled_value_without_map_is_rebuilt_when_same_refund_reruns(): void {
        $order = $this->orderWithTwoLines(740, 7401, 7402);
        $refund = new FakeRefund(74001, 50.0, [new FakeRefundLine(7401, 50.0)]);
        $order->addRefund($refund);
        // Old behaviour stored the refund twice.
        ReportAccuracyStore::setItemMeta(7401, Attr::META_ITEM_REFUND, 100.0, false);

        $this->service->attributeOrderRefunds($order, $refund);

        $this->assertEquals(50.0, $this->stored(7401), 'Rebuilt from the WooCommerce refund records.');
        $map = $this->map($order);
        $this->assertIsArray($map);
        $this->assertSame([74001], array_keys($map['refunds']));
        $this->assertArrayNotHasKey('legacy', $map);

        $this->service->attributeOrderRefunds($order, $refund);
        $this->assertEquals(50.0, $this->stored(7401));
    }

    public function test_old_order_doubled_value_rebuilds_from_wc_when_new_refund_arrives(): void {
        $order = $this->orderWithTwoLines(750, 7501, 7502);
        $old = new FakeRefund(75001, 50.0, [new FakeRefundLine(7501, 50.0)]);
        $order->addRefund($old);
        ReportAccuracyStore::setItemMeta(7501, Attr::META_ITEM_REFUND, 100.0, false);

        $new = new FakeRefund(75002, 20.0, [new FakeRefundLine(7501, 20.0)]);
        $order->addRefund($new);
        $this->service->attributeOrderRefunds($order, $new);

        $this->assertEquals(70.0, $this->stored(7501), 'Rebuilt from WooCommerce refund records.');
        $map = $this->map($order);
        $this->assertEqualsCanonicalizing([75001, 75002], array_keys($map['refunds']));
    }

    public function test_old_order_unmatched_stored_value_plus_new_refund_equals_wc_rebuild(): void {
        $order = $this->orderWithTwoLines(790, 7901, 7902);
        $old = new FakeRefund(79001, 50.0, [new FakeRefundLine(7901, 50.0)]);
        $new = new FakeRefund(79002, 20.0, [new FakeRefundLine(7902, 20.0)]);
        $order->addRefund($old)->addRefund($new);
        // Old stored value that matches neither the WooCommerce total nor a clean double.
        ReportAccuracyStore::setItemMeta(7901, Attr::META_ITEM_REFUND, 35.0, false);
        ReportAccuracyStore::setItemMeta(7902, Attr::META_ITEM_REFUND, 15.0, false);

        $this->service->attributeOrderRefunds($order, $new);

        $expected = $this->service->computeItemRefundsForOrder($order);
        $this->assertEquals(50.0, $this->stored(7901));
        $this->assertEquals(20.0, $this->stored(7902), 'The new refund is counted.');
        $this->assertEquals((float) ($expected[7901] ?? 0.0), $this->stored(7901));
        $this->assertEquals((float) ($expected[7902] ?? 0.0), $this->stored(7902));

        $map = $this->map($order);
        $this->assertEqualsCanonicalizing([79001, 79002], array_keys($map['refunds']));

        $this->service->attributeOrderRefunds($order, $new);
        $this->assertEquals(50.0, $this->stored(7901));
        $this->assertEquals(20.0, $this->stored(7902));
    }

    public function test_old_order_correct_value_without_map_adopts_record(): void {
        $order = $this->orderWithTwoLines(760, 7601, 7602);
        $refund = new FakeRefund(76001, 50.0, [new FakeRefundLine(7601, 50.0)]);
        $order->addRefund($refund);
        ReportAccuracyStore::setItemMeta(7601, Attr::META_ITEM_REFUND, 50.0, false);

        $this->service->attributeOrderRefunds($order, $refund);
        $this->service->attributeOrderRefunds($order, $refund);

        $this->assertEquals(50.0, $this->stored(7601));
        $map = $this->map($order);
        $this->assertSame([76001], array_keys($map['refunds']));
    }

    public function test_old_order_new_refund_without_prior_run_adds_it_once(): void {
        $order = $this->orderWithTwoLines(770, 7701, 7702);
        $old = new FakeRefund(77001, 50.0, [new FakeRefundLine(7701, 50.0)]);
        $new = new FakeRefund(77002, 20.0, [new FakeRefundLine(7702, 20.0)]);
        $order->addRefund($old)->addRefund($new);
        ReportAccuracyStore::setItemMeta(7701, Attr::META_ITEM_REFUND, 50.0, false);

        $this->service->attributeOrderRefunds($order, $new);
        $this->service->attributeOrderRefunds($order, $new);

        $this->assertEquals(50.0, $this->stored(7701));
        $this->assertEquals(20.0, $this->stored(7702));
    }

    public function test_explicit_reattribution_rebuilds_from_wc(): void {
        $order = $this->orderWithTwoLines(780, 7801, 7802);
        $refund = new FakeRefund(78001, 50.0, [new FakeRefundLine(7801, 50.0)]);
        $order->addRefund($refund);
        ReportAccuracyStore::setItemMeta(7801, Attr::META_ITEM_REFUND, 100.0, false);

        $this->service->reattributeFullOrder($order);
        $this->assertEquals(50.0, $this->stored(7801));
    }

    public function test_taxed_refunds_are_stored_excluding_tax(): void {
        // Line 100 excluding tax + 10 tax (ratio 0.1).
        $order = (new FakeOrder(800))
            ->addLine(new FakeLineItem(8001, ['subtotal' => 100.0, 'total' => 100.0], ['_line_tax' => '10.00']))
            ->addLine(new FakeLineItem(8002, ['subtotal' => 300.0, 'total' => 300.0], ['_line_tax' => '30.00']));
        ReportAccuracyStore::addOrder($order);

        // Item-linked refund: line total 50 excluding tax, refund total 55 including tax.
        $linked = new FakeRefund(80001, 55.0, [new TaxedRefundLine(8001, -50.0, 5.0)]);
        // Order-level refund 44 including tax = 40 excluding tax, split 1:3 by line total.
        $order_level = new FakeRefund(80002, 44.0, []);
        $order->addRefund($linked)->addRefund($order_level);

        $this->service->attributeOrderRefunds($order, $order_level);

        $this->assertEquals(60.0, $this->stored(8001));
        $this->assertEquals(30.0, $this->stored(8002));
    }
}

/** Refund line with a recorded tax (negative, as WooCommerce stores it). */
class TaxedRefundLine extends FakeRefundLine {
    private $tax;
    public function __construct(int $refunded_item_id, float $total, float $tax) {
        parent::__construct($refunded_item_id, $total);
        $this->tax = $tax;
    }
    public function get_total_tax() {
        return -abs($this->tax);
    }
}
