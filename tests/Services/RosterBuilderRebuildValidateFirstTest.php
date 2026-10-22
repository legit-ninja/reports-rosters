<?php

namespace InterSoccer\ReportsRosters\Tests\Services;

use InterSoccer\ReportsRosters\Core\Database;
use InterSoccer\ReportsRosters\Core\Logger;
use InterSoccer\ReportsRosters\Data\Collections\PlayersCollection;
use InterSoccer\ReportsRosters\Data\Collections\RostersCollection;
use InterSoccer\ReportsRosters\Data\Models\Player;
use InterSoccer\ReportsRosters\Data\Models\Roster;
use InterSoccer\ReportsRosters\Data\Repositories\PlayerRepository;
use InterSoccer\ReportsRosters\Data\Repositories\RosterRepository;
use InterSoccer\ReportsRosters\Exceptions\ValidationException;
use InterSoccer\ReportsRosters\Services\DataValidator;
use InterSoccer\ReportsRosters\Services\EventMatcher;
use InterSoccer\ReportsRosters\Services\PlayerMatcher;
use InterSoccer\ReportsRosters\Services\RosterBuilder;
use InterSoccer\ReportsRosters\Tests\TestCase;
use Mockery;

class RosterBuilderRebuildValidateFirstTest extends TestCase {

    private function createBuilder(
        RosterRepository $rosterRepository,
        DataValidator $dataValidator,
        PlayerMatcher $playerMatcher,
        PlayerRepository $playerRepository = null
    ): RosterBuilder {
        $logger = Mockery::mock(Logger::class);
        $logger->shouldReceive('info', 'debug', 'warning', 'error')->andReturn(null);

        $database = $this->databaseWithTransaction();

        if ($playerRepository === null) {
            $playerRepository = Mockery::mock(PlayerRepository::class);
            $playerRepository->shouldReceive('getPlayersByCustomerId')->andReturn(new PlayersCollection());
        }

        return new RosterBuilder(
            $logger,
            $database,
            $playerRepository,
            $rosterRepository,
            $dataValidator,
            Mockery::mock(EventMatcher::class),
            $playerMatcher
        );
    }

    private function databaseWithTransaction(): Database {
        $database = Mockery::mock(Database::class);
        $database->shouldReceive('transaction')
            ->andReturnUsing(static function ($callback) {
                return $callback();
            });

        return $database;
    }

    private function createOrderItemMeta(string $key, $value) {
        $meta = Mockery::mock();
        $meta->shouldReceive('get_data')->andReturn(['key' => $key, 'value' => $value]);
        return $meta;
    }

    private function mockSuccessfulOrder(int $order_id, int $item_id): void {
        $order = $this->buildOrderMock($order_id, $item_id);
        $GLOBALS['intersoccer_test_wc_get_order_callback'] = static function ($requested_id) use ($order_id, $order) {
            return (int) $requested_id === (int) $order_id ? $order : false;
        };
    }

    protected function setUp(): void {
        parent::setUp();
        $utils = dirname(__DIR__, 2) . '/includes/utils.php';
        if (file_exists($utils) && !function_exists('intersoccer_resolve_roster_girls_only_flag')) {
            require_once $utils;
        }
    }

    protected function tearDown(): void {
        unset($GLOBALS['intersoccer_test_wc_get_order_callback']);
        parent::tearDown();
    }

    public function test_rebuild_specific_orders_skips_delete_when_validation_fails(): void {
        $rosterRepository = Mockery::mock(RosterRepository::class);
        $rosterRepository->shouldReceive('deleteWhere')->never();

        $dataValidator = Mockery::mock(DataValidator::class);
        $dataValidator->shouldReceive('validateRosterData')
            ->andThrow(new ValidationException('invalid roster payload'));

        $player = new Player([
            'player_index' => 0,
            'first_name' => 'Child',
            'last_name' => 'One',
            'dob' => '2015-06-01',
            'gender' => 'male',
        ]);
        $players = new PlayersCollection([$player]);
        $playerMatcher = Mockery::mock(PlayerMatcher::class);
        $playerMatcher->shouldReceive('getAssignedPlayers')->andReturn($players);

        $playerRepository = Mockery::mock(PlayerRepository::class);
        $playerRepository->shouldReceive('getPlayersByCustomerId')->andReturn($players);

        $this->mockSuccessfulOrder(501, 9001);

        $builder = $this->createBuilder($rosterRepository, $dataValidator, $playerMatcher, $playerRepository);
        $result = $builder->rebuildSpecificOrders([501]);

        $this->assertSame(1, $result['statistics']['skipped_orders']);
        $this->assertGreaterThan(0, $result['statistics']['validation_errors']);
    }

    public function test_rebuild_specific_orders_deletes_after_successful_validation(): void {
        $rosterRepository = Mockery::mock(RosterRepository::class);
        $rosterRepository->shouldReceive('deleteWhere')
            ->once()
            ->with(['order_id' => 502])
            ->andReturn(1);

        $logger = Mockery::mock(Logger::class);
        $logger->shouldReceive('info', 'debug', 'warning', 'error')->andReturn(null);
        $builder = new SuccessfulRebuildRosterBuilder(
            $logger,
            $this->databaseWithTransaction(),
            $rosterRepository
        );

        $result = $builder->rebuildSpecificOrders([502]);

        $this->assertSame(1, $result['statistics']['orders_processed']);
        $this->assertSame(0, $result['statistics']['skipped_orders']);
    }

    public function test_rebuild_specific_orders_mixed_batch_keeps_failing_order_rows(): void {
        $rosterRepository = Mockery::mock(RosterRepository::class);
        $rosterRepository->shouldReceive('deleteWhere')
            ->once()
            ->with(['order_id' => 504])
            ->andReturn(1);
        $rosterRepository->shouldNotReceive('deleteWhere')
            ->with(['order_id' => 503]);

        $logger = Mockery::mock(Logger::class);
        $logger->shouldReceive('info', 'debug', 'warning', 'error')->andReturn(null);
        $builder = new MixedRebuildRosterBuilder(
            $logger,
            $this->databaseWithTransaction(),
            $rosterRepository
        );

        $result = $builder->rebuildSpecificOrders([503, 504]);

        $this->assertSame(1, $result['statistics']['orders_processed']);
        $this->assertSame(1, $result['statistics']['skipped_orders']);
    }

    private function buildOrderMock(int $order_id, int $item_id) {
        $order = Mockery::mock('WC_Order');
        $order->shouldReceive('get_id')->andReturn($order_id);
        $order->shouldReceive('get_status')->andReturn('completed');
        $order->shouldReceive('get_customer_id')->andReturn(10);
        $order->shouldReceive('get_billing_email')->andReturn('parent@example.com');
        $order->shouldReceive('get_billing_phone')->andReturn('');
        $order->shouldReceive('get_billing_first_name')->andReturn('Parent');
        $order->shouldReceive('get_billing_last_name')->andReturn('Name');

        $item = Mockery::mock('WC_Order_Item_Product');
        $item->shouldReceive('get_product')->andReturn(null);
        $item->shouldReceive('get_variation_id')->andReturn(0);
        $item->shouldReceive('get_product_id')->andReturn(100);
        $item->shouldReceive('get_meta')->andReturn('');
        $item->shouldReceive('get_meta_data')->andReturn([
            $this->createOrderItemMeta('Activity Type', 'Camp'),
            $this->createOrderItemMeta('Assigned Attendee', 'Child One'),
        ]);

        $order->shouldReceive('get_items')->andReturn([$item_id => $item]);
        $order->shouldIgnoreMissing();
        $item->shouldIgnoreMissing();

        return $order;
    }
}

final class SuccessfulRebuildRosterBuilder extends RosterBuilder {

    public function __construct(Logger $logger, Database $database, RosterRepository $rosterRepository) {
        parent::__construct(
            $logger,
            $database,
            Mockery::mock(PlayerRepository::class),
            $rosterRepository,
            Mockery::mock(DataValidator::class),
            Mockery::mock(EventMatcher::class),
            Mockery::mock(PlayerMatcher::class)
        );
    }

    protected function previewRostersForOrder(int $order_id, array $options): RostersCollection {
        return new RostersCollection([new Roster(['order_id' => $order_id])]);
    }

    protected function persistRostersForOrder(int $order_id, array $options): RostersCollection {
        return new RostersCollection([new Roster(['order_id' => $order_id])]);
    }
}

final class MixedRebuildRosterBuilder extends RosterBuilder {

    public function __construct(Logger $logger, Database $database, RosterRepository $rosterRepository) {
        parent::__construct(
            $logger,
            $database,
            Mockery::mock(PlayerRepository::class),
            $rosterRepository,
            Mockery::mock(DataValidator::class),
            Mockery::mock(EventMatcher::class),
            Mockery::mock(PlayerMatcher::class)
        );
    }

    protected function previewRostersForOrder(int $order_id, array $options): RostersCollection {
        if ($order_id === 503) {
            throw new ValidationException('invalid roster payload');
        }

        return new RostersCollection([new Roster(['order_id' => $order_id])]);
    }

    protected function persistRostersForOrder(int $order_id, array $options): RostersCollection {
        return new RostersCollection([new Roster(['order_id' => $order_id])]);
    }
}
