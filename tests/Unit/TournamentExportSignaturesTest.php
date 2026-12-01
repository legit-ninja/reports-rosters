<?php
/**
 * Tournament list groups must yield signature strings for CSV export.
 *
 * Regression: tournament aggregation stored merged_event_signatures as a
 * {signature: true} map. The export collector kept only string values, so
 * the list export had an empty signature set.
 */

namespace InterSoccer\ReportsRosters\Tests\Unit;

use InterSoccer\ReportsRosters\Data\Repositories\RosterRepository;
use InterSoccer\ReportsRosters\Services\RosterListingService;
use InterSoccer\ReportsRosters\Tests\TestCase;
use Mockery;
use ReflectionMethod;

class TournamentExportSignaturesTest extends TestCase {
    protected function setUp(): void {
        parent::setUp();

        if (!function_exists('intersoccer_roster_export_collect_signatures_from_groups')) {
            require_once dirname(__DIR__, 2) . '/includes/roster-export-all-handler.php';
        }
    }

    public function test_tournament_listing_group_exports_signature_strings(): void {
        $repository = Mockery::mock(RosterRepository::class);
        $service = new RosterListingService(null, $repository);

        $method = new ReflectionMethod(RosterListingService::class, 'aggregateTournamentGroups');
        $method->setAccessible(true);
        $result = $method->invoke($service, [[
            '_listing_aggregate' => true,
            'event_signature' => 'sig-alpha',
            'merged_event_signatures' => ['sig-alpha', 'sig-beta'],
            'order_item_ids' => [1, 2],
            'variation_ids' => [3],
            'venue' => 'North Pitch',
            'city' => 'Sample Town',
            'age_group' => 'U10',
            'times' => 'Morning',
            'season' => 'Spring Cups',
            'product_name' => 'Cup Event',
            'product_id' => 0,
            'start_date' => '2099-06-01',
            'end_date' => '2099-06-02',
        ]]);

        $groups = array_values($result['groups']);
        $this->assertCount(1, $groups);
        $this->assertSame(['sig-alpha', 'sig-beta'], $groups[0]['merged_event_signatures']);

        $signatures = intersoccer_roster_export_collect_signatures_from_groups($groups);
        $this->assertSame(['sig-alpha', 'sig-beta'], $signatures);
        $this->assertNotSame([], $signatures);
    }

    public function test_export_collector_reads_signature_map_keys_and_string_lists(): void {
        $from_map = intersoccer_roster_export_collect_signatures_from_groups([[
            'event_signature' => 'sig-primary',
            'merged_event_signatures' => [
                'sig-alpha' => true,
                'sig-beta' => true,
            ],
        ]]);
        $this->assertSame(['sig-alpha', 'sig-beta'], $from_map);
        $this->assertNotSame([], $from_map);

        $from_list = intersoccer_roster_export_collect_signatures_from_groups([[
            'event_signature' => 'sig-primary',
            'merged_event_signatures' => ['sig-alpha', 'sig-beta'],
        ]]);
        $this->assertSame(['sig-alpha', 'sig-beta'], $from_list);
    }
}
