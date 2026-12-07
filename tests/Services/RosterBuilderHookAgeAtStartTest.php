<?php
/**
 * Live completed-order hook must roster a paid course line when the child is outside
 * the age group on the start date, and flag under-min rows the same way Reconcile does.
 *
 * The hook used to call buildRosterFromOrder without skip_age_group_validation, so
 * Roster::validateAgeGroup threw and processOrderItem dropped the line.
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

namespace InterSoccer\ReportsRosters\Tests\Services {

use InterSoccer\ReportsRosters\Core\Database;
use InterSoccer\ReportsRosters\Core\Logger;
use InterSoccer\ReportsRosters\Data\Collections\PlayersCollection;
use InterSoccer\ReportsRosters\Data\Collections\RostersCollection;
use InterSoccer\ReportsRosters\Data\Models\Player;
use InterSoccer\ReportsRosters\Data\Repositories\PlayerRepository;
use InterSoccer\ReportsRosters\Data\Repositories\RosterRepository;
use InterSoccer\ReportsRosters\Services\CacheManager;
use InterSoccer\ReportsRosters\Services\DataValidator;
use InterSoccer\ReportsRosters\Services\EventMatcher;
use InterSoccer\ReportsRosters\Services\PlayerMatcher;
use InterSoccer\ReportsRosters\Services\RosterBuilder;
use InterSoccer\ReportsRosters\Tests\TestCase;
use InterSoccer\ReportsRosters\WooCommerce\OrderProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use Mockery;

class RosterBuilderHookAgeAtStartTest extends TestCase {

    private const ORDER_ID = 41;
    private const ITEM_ID = 42;
    private const CUSTOMER_ID = 7;
    private const PRODUCT_ID = 11;
    private const VARIATION_ID = 12;
    private const START_DATE = '2026-08-23';
    private const END_DATE = '2026-12-20';
    private const AGE_GROUP = '3-12y';

    /** @var array<int,mixed> */
    private static $orders = [];

    /** @var array<int,array<string,mixed>> */
    private $inserted = [];

    /** @var mixed */
    private $previousOrderCallback;

    /** @var mixed */
    private $previousWpdb;

    protected function setUp(): void {
        parent::setUp();
        $this->previousOrderCallback = $GLOBALS['intersoccer_test_wc_get_order_callback'] ?? null;
        $this->previousWpdb = $GLOBALS['wpdb'] ?? null;
        $GLOBALS['intersoccer_test_wc_get_order_callback'] = [self::class, 'getOrder'];
        self::$orders = [];
        $this->inserted = [];
    }

    protected function tearDown(): void {
        $GLOBALS['intersoccer_test_wc_get_order_callback'] = $this->previousOrderCallback;
        $GLOBALS['wpdb'] = $this->previousWpdb;
        self::$orders = [];
        parent::tearDown();
    }

    public static function getOrder($id) {
        return self::$orders[(int) $id] ?? false;
    }

    /**
     * Age on the course start date, and whether the row should carry under_age_at_start.
     * Over-max is included because Reconcile writes the row and does not set that flag.
     *
     * @return array<string,array{0:string,1:bool}>
     */
    public static function ageAtStartCases(): array {
        return [
            'under_min' => ['2024-08-23', true],
            'exactly_at_min' => ['2023-08-23', false],
            'in_range' => ['2018-08-23', false],
            'over_max' => ['2012-08-23', false],
        ];
    }

    public function test_live_hook_skips_age_group_validation_like_reconcile(): void {
        $order = Mockery::mock('WC_Order');
        $order->shouldReceive('get_id')->andReturn(self::ORDER_ID);
        $order->shouldReceive('get_status')->andReturn('completed');
        $repo = Mockery::mock(RosterRepository::class);
        $repo->shouldReceive('count')->with(['order_id' => self::ORDER_ID])->andReturn(0);
        $captured = null;
        $builder = Mockery::mock(RosterBuilder::class);
        $builder->shouldReceive('buildRosterFromOrder')->once()->andReturnUsing(
            function ($id, $options) use (&$captured) {
                $captured = $options;
                return new RostersCollection();
            }
        );
        $logger = Mockery::mock(Logger::class);
        $logger->shouldIgnoreMissing();

        (new OrderProcessor($logger, $repo, $builder))->processOrder($order);

        $this->assertIsArray($captured);
        $this->assertTrue(!empty($captured['skip_age_group_validation']));
    }

    public function test_under_min_paid_course_line_is_rostered_and_flagged(): void {
        $dob = '2024-08-23';
        $this->seedCourseOrder($dob);
        [$builder, $processor] = $this->harness($dob);

        $processor->processOrder(self::ORDER_ID);

        $errors = $builder->getBuildStatistics()['errors'] ?? [];
        $this->assertCount(1, $this->inserted, 'live hook wrote no roster row: ' . json_encode($errors));
        $this->assertSame(['under_age_at_start' => true], $this->ageFlags($this->inserted[0]['event_details'] ?? null));
    }

    /**
     * @dataProvider ageAtStartCases
     */
    #[DataProvider('ageAtStartCases')]
    public function test_hook_age_flags_match_reconcile(string $dob, bool $underAge): void {
        $this->seedCourseOrder($dob);

        [$hookBuilder, $processor] = $this->harness($dob);
        $processor->processOrder(self::ORDER_ID);
        $hookErrors = $hookBuilder->getBuildStatistics()['errors'] ?? [];
        $this->assertCount(1, $this->inserted, 'live hook wrote no roster row: ' . json_encode($hookErrors));
        $hookDetails = $this->eventDetails($this->inserted[0]['event_details'] ?? null);
        $hookFlags = $this->ageFlags($hookDetails);

        $this->inserted = [];
        [$reconcileBuilder] = $this->harness($dob);
        $reconcileBuilder->reconcile([
            'order_ids' => [self::ORDER_ID],
            'delete_obsolete' => false,
            'batch_size' => 10,
        ]);
        $reconcileErrors = $reconcileBuilder->getBuildStatistics()['errors'] ?? [];
        $this->assertCount(1, $this->inserted, 'reconcile wrote no roster row: ' . json_encode($reconcileErrors));
        $reconcileDetails = $this->eventDetails($this->inserted[0]['event_details'] ?? null);
        $reconcileFlags = $this->ageFlags($reconcileDetails);

        $this->assertSame($reconcileDetails, $hookDetails);
        $this->assertSame($reconcileFlags, $hookFlags);
        if ($underAge) {
            $this->assertSame(['under_age_at_start' => true], $hookFlags);
        } else {
            $this->assertArrayNotHasKey('under_age_at_start', $hookFlags);
            $this->assertSame([], $hookFlags);
        }
    }

    /**
     * @param mixed $eventDetails
     * @return array<string,mixed>
     */
    private function eventDetails($eventDetails): array {
        if (is_string($eventDetails)) {
            $decoded = json_decode($eventDetails, true);
            $eventDetails = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($eventDetails)) {
            return [];
        }
        ksort($eventDetails);
        return $eventDetails;
    }

    /**
     * @param mixed $eventDetails
     * @return array<string,mixed>
     */
    private function ageFlags($eventDetails): array {
        $eventDetails = $this->eventDetails($eventDetails);
        $flags = [];
        if (array_key_exists('under_age_at_start', $eventDetails)) {
            $flags['under_age_at_start'] = $eventDetails['under_age_at_start'];
        }
        return $flags;
    }

    private function seedCourseOrder(string $dob): void {
        $uuid = '00000000-0000-4000-8000-000000000001';
        $meta = [
            'Activity Type' => 'Course',
            'Booking Type' => 'Full Term',
            'Age Group' => self::AGE_GROUP,
            'pa_age-group' => self::AGE_GROUP,
            'Course Day' => 'Sunday',
            'pa_course-day' => 'sunday',
            'Course Times' => '1000-1130',
            'pa_course-times' => '1000-1130',
            'Start Date' => self::START_DATE,
            'End Date' => self::END_DATE,
            'Season' => 'Autumn 2026',
            'Sites InterSoccer' => 'Example Centre',
            'Canton / Region' => 'Example Region',
            'City' => 'Example City',
            'assigned_player_id' => $uuid,
            'Player Index' => '0',
            'Player DOB' => $dob,
            'Attendee Gender' => 'male',
        ];
        $item = Mockery::mock('WC_Order_Item_Product');
        $item->shouldReceive('get_product')->andReturn(null);
        $item->shouldReceive('get_product_id')->andReturn(self::PRODUCT_ID);
        $item->shouldReceive('get_variation_id')->andReturn(self::VARIATION_ID);
        $item->shouldReceive('get_name')->andReturn('Example Course');
        $item->shouldReceive('get_subtotal')->andReturn(100);
        $item->shouldReceive('get_total')->andReturn(100);
        $item->shouldReceive('get_id')->andReturn(self::ITEM_ID);
        $item->shouldReceive('get_meta_data')->andReturn(array_map(
            function ($key) use ($meta) {
                $row = Mockery::mock();
                $row->shouldReceive('get_data')->andReturn(['key' => $key, 'value' => $meta[$key]]);
                return $row;
            },
            array_keys($meta)
        ));
        $item->shouldReceive('get_meta')->andReturnUsing(function ($key, $single = true) use ($meta) {
            unset($single);
            return $meta[$key] ?? '';
        });

        $order = Mockery::mock('WC_Order');
        $order->shouldReceive('get_id')->andReturn(self::ORDER_ID);
        $order->shouldReceive('get_status')->andReturn('completed');
        $order->shouldReceive('get_type')->andReturn('shop_order');
        $order->shouldReceive('get_customer_id')->andReturn(self::CUSTOMER_ID);
        $order->shouldReceive('get_items')->andReturn([self::ITEM_ID => $item]);
        $order->shouldReceive('get_item')->andReturnUsing(function ($id) use ($item) {
            return (int) $id === self::ITEM_ID ? $item : false;
        });
        $order->shouldReceive('get_billing_email')->andReturn('guardian@example.com');
        $order->shouldReceive('get_billing_phone')->andReturn('0000000000');
        $order->shouldReceive('get_billing_first_name')->andReturn('Guardian');
        $order->shouldReceive('get_billing_last_name')->andReturn('Example');
        $order->shouldReceive('get_coupon_codes')->andReturn([]);
        $order->shouldIgnoreMissing();
        $item->shouldIgnoreMissing();
        self::$orders[self::ORDER_ID] = $order;
    }

    /**
     * @return array{0:RosterBuilder,1:OrderProcessor}
     */
    private function harness(string $dob): array {
        $logger = Mockery::mock(Logger::class);
        $logger->shouldIgnoreMissing();

        $wpdb = new class {
            public $prefix = 'wp_';
            public $posts = 'wp_posts';
            public $last_error = '';
            public function prepare($query, ...$args) {
                return $query;
            }
            public function get_var($query = null) {
                return '0';
            }
            public function get_row($query = null) {
                return null;
            }
            public function get_results($query = null) {
                return [];
            }
        };
        $GLOBALS['wpdb'] = $wpdb;

        $db = Mockery::mock(Database::class);
        $db->shouldReceive('get_wpdb')->andReturn($wpdb);
        $db->shouldReceive('insert_roster_entry')->andReturnUsing(function (array $row) {
            $this->inserted[] = $row;
            return 900 + count($this->inserted);
        });
        $db->shouldIgnoreMissing();

        $cache = Mockery::mock(CacheManager::class);
        $cache->shouldIgnoreMissing();

        $player = Player::fromUserMetadata(self::CUSTOMER_ID, 0, [
            'player_id' => '00000000-0000-4000-8000-000000000001',
            'first_name' => 'Test',
            'last_name' => 'Player',
            'dob' => $dob,
            'gender' => 'male',
            'medical_conditions' => '',
        ]);
        $players = new PlayersCollection();
        $players->add($player);
        $playerRepo = Mockery::mock(PlayerRepository::class);
        $playerRepo->shouldReceive('getPlayersByCustomerId')->andReturn($players);

        $matcher = Mockery::mock(PlayerMatcher::class);
        $matcher->shouldReceive('getAssignedPlayers')->andReturn($players);

        $validator = Mockery::mock(DataValidator::class);
        $validator->shouldReceive('validateRosterData')->andReturn(['valid' => true, 'errors' => []]);

        $repo = Mockery::mock(RosterRepository::class, [$logger, $db, $cache])->makePartial();
        $repo->shouldReceive('first')->andReturn(null);
        $repo->shouldReceive('count')->andReturn(0);
        $repo->shouldReceive('where')->andReturn(new RostersCollection());

        $builder = new RosterBuilder(
            $logger,
            $db,
            $playerRepo,
            $repo,
            $validator,
            Mockery::mock(EventMatcher::class),
            $matcher
        );

        return [$builder, new OrderProcessor($logger, $repo, $builder)];
    }
}

}
