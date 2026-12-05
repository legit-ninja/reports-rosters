<?php
/**
 * Roster Listing Service
 *
 * Aggregates roster data for the admin roster listing pages (camps/courses/etc)
 * using the OOP data layer.
 *
 * @package InterSoccer\ReportsRosters\Services
 * @version 2.0.0
 */

namespace InterSoccer\ReportsRosters\Services;

use InterSoccer\ReportsRosters\Core\Logger;
use InterSoccer\ReportsRosters\Data\Repositories\RosterRepository;
use InterSoccer\ReportsRosters\Data\Models\Roster;

defined('ABSPATH') or die('Restricted access');

class RosterListingService {

    /**
     * @var Logger
     */
    private $logger;

    /**
     * @var RosterRepository
     */
    private $repository;

    /**
     * Allowed WooCommerce order statuses for roster listings.
     *
     * @var string[]
     */
    private $allowed_statuses = ['wc-completed', 'wc-processing', 'wc-pending', 'wc-on-hold'];

    /**
     * Distinct stored program years for the listing currently being built.
     *
     * @var array{years:int[],has_unknown:bool}
     */
    private $listing_program_year_options = ['years' => [], 'has_unknown' => false];

    public function __construct(Logger $logger = null, RosterRepository $repository = null) {
        $this->logger = $logger ?: new Logger();
        $this->repository = $repository ?: new RosterRepository($this->logger);
    }

    /**
     * Aggregate roster data for the Camps page.
     *
     * @param array $filters Selected filter values (season, venue, camp_terms, age_group, city)
     * @param array $context Context data (is_coach, accessible_venues)
     * @param bool  $girls_only Whether to fetch girls-only camps
     * @param bool  $consolidated When true, group by canonical product + facets (all languages). Default true.
     * @return array Structured data for the page
     */
    public function getCampListings(array $filters = [], array $context = [], bool $girls_only = false, bool $consolidated = true): array {
        $filters = $this->normaliseCampFilters($filters);
        $context = $this->normaliseContext($context);

        if ($context['is_coach'] && empty($context['accessible_venues'])) {
            return $this->emptyCampResponse();
        }

        $criteria = array_merge([
            'activity_type' => function_exists('intersoccer_roster_listing_activity_types')
                ? intersoccer_roster_listing_activity_types('camp')
                : [Roster::ACTIVITY_CAMP, 'Camp, Girls Only', "Camp, Girls' only"],
            'is_placeholder' => 0,
        ], $this->resolveGirlsOnlyRepositoryCriteria($filters, $girls_only));

        // Add event_completed filter based on status
        if (isset($filters['status']) && $filters['status'] === 'closed') {
            $criteria['event_completed'] = 1;
        } elseif (!isset($filters['status']) || $filters['status'] !== 'all') {
            // Default: exclude closed rosters
            $criteria['event_completed'] = 0;
        }
        // If status is 'all', don't filter by event_completed

        $criteria = $this->applyListingFacetCriteria($criteria, $filters, $context, ['venue', 'camp_terms', 'age_group', 'city']);

        $year_criteria = $criteria;
        unset($year_criteria['program_year']);
        $this->loadProgramYearOptions($year_criteria);

        $start_time = microtime(true);
        $aggregates = $this->repository->getListingAggregates($criteria, [
            'order_statuses' => $this->allowed_statuses,
        ]);
        $rosters = $this->filterListingRows($this->mapListingAggregatesToRows($aggregates), 'camp');
        $query_time = microtime(true) - $start_time;

        $girls_only_mode = $this->normaliseGirlsOnlyMode($filters['girls_only_mode'] ?? '');
        if ($girls_only || $girls_only_mode === 'girls_only') {
            $rosters = $this->filterGirlsOnlyListingRows($rosters);
        } elseif ($girls_only_mode !== 'all') {
            $rosters = array_values(array_filter($rosters, function ($row) {
                return !function_exists('intersoccer_roster_row_matches_girls_only_listing')
                    || !intersoccer_roster_row_matches_girls_only_listing($row);
            }));
        }


        if (empty($rosters)) {
            $empty = $this->emptyCampResponse($query_time);
            $empty['filters'] = $this->attachProgramYearFilterOptions($empty['filters']);
            return $empty;
        }

        $aggregation = $this->aggregateCampGroups($rosters, $girls_only, $consolidated);

        $all_groups = array_values($aggregation['groups']);
        $filter_sets = $aggregation['filters'];

        $display_groups = $this->applyCampFilters($all_groups, $filters);
        $grouped_by_season = $this->groupCampsBySeason($display_groups);
        $available_filters = $this->attachProgramYearFilterOptions(
            $this->getAvailableCampFilterOptions($all_groups, $filters)
        );

        return [
            'query_time' => $query_time,
            'all_groups' => $all_groups,
            'display_groups' => $display_groups,
            'grouped' => $grouped_by_season,
            'filters' => $available_filters,
        ];
    }

    private function normaliseCampFilters(array $filters): array {
        return [
            'season' => isset($filters['season']) ? sanitize_text_field($filters['season']) : '',
            'venue' => isset($filters['venue']) ? sanitize_text_field($filters['venue']) : '',
            'camp_terms' => isset($filters['camp_terms']) ? sanitize_text_field($filters['camp_terms']) : '',
            'age_group' => isset($filters['age_group']) ? sanitize_text_field($filters['age_group']) : '',
            'city' => isset($filters['city']) ? sanitize_text_field($filters['city']) : '',
            'status' => isset($filters['status']) ? sanitize_text_field($filters['status']) : '',
            'girls_only_mode' => $this->normaliseGirlsOnlyMode($filters['girls_only_mode'] ?? ''),
            'program_year' => $this->normaliseProgramYearFilter($filters['program_year'] ?? ''),
        ];
    }

    private function normaliseContext(array $context): array {
        return [
            'is_coach' => !empty($context['is_coach']),
            'accessible_venues' => !empty($context['accessible_venues']) ? array_filter((array) $context['accessible_venues']) : [],
        ];
    }

    private function emptyCampResponse(float $query_time = 0.0): array {
        return [
            'query_time' => $query_time,
            'all_groups' => [],
            'display_groups' => [],
            'grouped' => [],
            'filters' => [
                'seasons' => [],
                'venues' => [],
                'camp_terms' => [],
                'age_groups' => [],
                'cities' => [],
            ],
        ];
    }

    /**
     * Push UI facet filters into SQL criteria (season stays PHP-side).
     *
     * @param string[] $facet_keys
     */
    private function applyListingFacetCriteria(array $criteria, array $filters, array $context, array $facet_keys): array {
        $selected_venue = isset($filters['venue']) ? (string) $filters['venue'] : '';
        $coach_venues = !empty($context['accessible_venues']) ? array_values((array) $context['accessible_venues']) : [];

        if ($selected_venue !== '') {
            if ($coach_venues !== [] && !in_array($selected_venue, $coach_venues, true)) {
                $criteria['venue'] = ['__no_match__'];
            } else {
                $criteria['venue'] = $selected_venue;
            }
        } elseif ($coach_venues !== []) {
            $criteria['venue'] = $coach_venues;
        }

        foreach ($facet_keys as $key) {
            if ($key === 'venue') {
                continue;
            }
            if (!empty($filters[$key])) {
                $criteria[$key] = $filters[$key];
            }
        }

        if (!empty($filters['program_year'])) {
            $criteria['program_year'] = $filters['program_year'];
        }

        return $criteria;
    }

    /**
     * @param mixed $value
     */
    private function normaliseProgramYearFilter($value): string {
        if (function_exists('intersoccer_roster_normalise_program_year_filter')) {
            return intersoccer_roster_normalise_program_year_filter($value);
        }
        $value = sanitize_text_field((string) $value);
        if ($value === '' || strcasecmp($value, 'all') === 0) {
            return '';
        }
        $unknown = function_exists('intersoccer_roster_program_year_unknown_value')
            ? intersoccer_roster_program_year_unknown_value()
            : 'unknown';
        if ($value === $unknown) {
            return $unknown;
        }
        return preg_match('/^(19|20)\d{2}$/', $value) ? $value : '';
    }

    /**
     * @param array<string,mixed> $criteria Criteria without the program_year predicate.
     */
    private function loadProgramYearOptions(array $criteria): void {
        $rows = $this->repository->getListingAggregates($criteria, [
            'order_statuses' => $this->allowed_statuses,
            'distinct_program_year' => true,
            'skip_cache' => true,
        ]);
        $years = [];
        $has_unknown = false;
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row) || !array_key_exists('program_year', $row) || $row['program_year'] === null || $row['program_year'] === '') {
                $has_unknown = true;
                continue;
            }
            $year = (int) $row['program_year'];
            if ($year >= 1900 && $year <= 2100) {
                $years[$year] = $year;
            }
        }
        rsort($years, SORT_NUMERIC);
        $this->listing_program_year_options = [
            'years' => array_values($years),
            'has_unknown' => $has_unknown,
        ];
    }

    /**
     * @param array<string,mixed> $filters
     * @return array<string,mixed>
     */
    private function attachProgramYearFilterOptions(array $filters): array {
        $filters['program_years'] = $this->listing_program_year_options['years'];
        $filters['program_year_has_unknown'] = $this->listing_program_year_options['has_unknown'];
        return $filters;
    }

    /**
     * @param array<string,mixed> $group
     */
    private function groupMatchesProgramYear(array $group, string $filter): bool {
        if ($filter === '') {
            return true;
        }
        $unknown = function_exists('intersoccer_roster_program_year_unknown_value')
            ? intersoccer_roster_program_year_unknown_value()
            : 'unknown';
        $value = $group['program_year'] ?? null;
        if ($filter === $unknown) {
            return $value === null || $value === '' ;
        }
        return (string) $value === $filter;
    }

    /**
     * @param array<string,mixed> $row
     * @return int|null
     */
    private function programYearForGroup(array $row) {
        if (!array_key_exists('program_year', $row) || $row['program_year'] === null || $row['program_year'] === '') {
            return null;
        }
        if (!is_numeric($row['program_year'])) {
            return null;
        }
        $year = (int) $row['program_year'];
        if ($year < 1900 || $year > 2100) {
            return null;
        }
        return $year;
    }

    /**
     * @param array<int,array<string,mixed>> $aggregates
     * @return array<int,array<string,mixed>>
     */
    private function mapListingAggregatesToRows(array $aggregates): array {
        $rows = [];
        foreach ($aggregates as $agg) {
            if (!is_array($agg)) {
                continue;
            }
            $order_item_ids = $this->parseCsvIntList($agg['order_item_ids_csv'] ?? '');
            $variation_ids = $this->parseCsvIntList($agg['variation_ids_csv'] ?? '');
            $sigs = [];
            foreach (explode(',', (string) ($agg['event_signatures_csv'] ?? '')) as $sig) {
                $sig = trim($sig);
                if ($sig !== '') {
                    $sigs[] = $sig;
                }
            }

            $row = [
                'event_signature' => (string) ($agg['event_signature'] ?? $agg['group_key'] ?? ''),
                'product_id' => (int) ($agg['product_id'] ?? 0),
                'product_name' => (string) ($agg['product_name'] ?? 'N/A'),
                'variation_id' => (int) ($agg['variation_id'] ?? 0),
                'venue' => (string) ($agg['venue'] ?? 'N/A'),
                'city' => (string) ($agg['city'] ?? 'N/A'),
                'age_group' => (string) ($agg['age_group'] ?? 'N/A'),
                'camp_terms' => (string) ($agg['camp_terms'] ?? 'N/A'),
                'course_day' => (string) ($agg['course_day'] ?? ''),
                'times' => (string) ($agg['times'] ?? 'N/A'),
                'season' => (string) ($agg['season'] ?? 'N/A'),
                'program_year' => $this->programYearForGroup($agg),
                'activity_type' => (string) ($agg['activity_type'] ?? ''),
                'start_date' => (string) ($agg['start_date'] ?? ''),
                'end_date' => (string) ($agg['end_date'] ?? ''),
                'event_completed' => (int) ($agg['event_completed'] ?? 0),
                'girls_only' => (int) ($agg['girls_only'] ?? 0),
                'order_item_id' => $order_item_ids[0] ?? 0,
                'order_item_ids' => $order_item_ids,
                'variation_ids' => $variation_ids,
                'merged_event_signatures' => $sigs,
                'player_count' => (int) ($agg['player_count'] ?? count($order_item_ids)),
                '_listing_aggregate' => true,
            ];

            if (function_exists('intersoccer_roster_normalize_row_facets_for_display')) {
                $row = intersoccer_roster_normalize_row_facets_for_display($row);
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @return int[]
     */
    private function parseCsvIntList($csv): array {
        $out = [];
        foreach (explode(',', (string) $csv) as $part) {
            $part = trim($part);
            if ($part === '' || !ctype_digit($part)) {
                continue;
            }
            $out[] = (int) $part;
        }

        return array_values(array_unique($out));
    }

    private function prepareRosterArray($collection): array {
        $rows = [];

        foreach ($collection as $model) {
            if (!$model->order_id) {
                continue;
            }

            $row_status = (string) ($model->order_status ?? '');
            if (RosterRefundService::isFlaggedRowStatus($row_status)) {
                continue;
            }

            $status = get_post_status($model->order_id);
            if (!$status) {
                continue;
            }
            if (!in_array($status, $this->allowed_statuses, true)) {
                continue;
            }

            $data = $model->toArray();
            if (function_exists('intersoccer_roster_normalize_row_facets_for_display')) {
                $data = intersoccer_roster_normalize_row_facets_for_display($data);
            }
            if (method_exists($model, 'getAttribute')) {
                foreach (['girls_only', 'is_placeholder', 'event_completed'] as $flag) {
                    $val = $model->getAttribute($flag);
                    if ($val !== null && $val !== '') {
                        $data[$flag] = (int) $val;
                    }
                }
            }
            $data['girls_only'] = isset($data['girls_only']) ? (int) $data['girls_only'] : 0;
            $data['order_status'] = $status;
            $data['event_signature'] = $data['event_signature'] ?? '';
            $data['city'] = $data['city'] ?? 'N/A';
            $data['camp_terms'] = $data['camp_terms'] ?? 'N/A';
            $data['times'] = $data['times'] ?? ($data['camp_times'] ?? ($data['course_times'] ?? 'N/A'));
            $data['product_name'] = $data['product_name'] ?? ($data['event_type'] ?? 'N/A');

            $rows[] = $data;
        }

        return $rows;
    }

    /**
     * Drop rows that do not belong on a Camps/Courses listing (mis-labeled birthdays, etc.).
     *
     * @param array  $rosters Prepared roster rows.
     * @param string $kind    "camp" or "course".
     * @return array
     */
    private function filterListingRows(array $rosters, string $kind): array {
        if (!function_exists('intersoccer_roster_row_matches_listing_kind')) {
            return $rosters;
        }

        return array_values(array_filter($rosters, function ($row) use ($kind) {
            return intersoccer_roster_row_matches_listing_kind($row, $kind);
        }));
    }

    /**
     * @param array<int,array<string,mixed>> $primary
     * @param array<int,array<string,mixed>> $extra
     * @return array<int,array<string,mixed>>
     */
    private function mergeListingRowsByOrderItemId(array $primary, array $extra): array {
        $seen = [];
        foreach ($primary as $row) {
            $oid = (int) ($row['order_item_id'] ?? 0);
            if ($oid > 0) {
                $seen[$oid] = true;
            }
        }
        foreach ($extra as $row) {
            $oid = (int) ($row['order_item_id'] ?? 0);
            if ($oid > 0 && isset($seen[$oid])) {
                continue;
            }
            if ($oid > 0) {
                $seen[$oid] = true;
            }
            $primary[] = $row;
        }

        return $primary;
    }

    /**
     * @param array<int,array<string,mixed>> $rosters
     * @return array<int,array<string,mixed>>
     */
    private function filterGirlsOnlyListingRows(array $rosters): array {
        if (!function_exists('intersoccer_roster_row_matches_girls_only_listing')) {
            return $rosters;
        }

        return array_values(array_filter($rosters, function ($row) {
            return intersoccer_roster_row_matches_girls_only_listing($row);
        }));
    }

    /**
     * Aggregate roster data for the Courses page.
     *
     * @param bool $consolidated When true, group by canonical product + facets (all languages). Default true.
     */
    public function getCourseListings(array $filters = [], array $context = [], bool $girls_only = false, bool $consolidated = true): array {
        $filters = $this->normaliseCourseFilters($filters);
        $context = $this->normaliseContext($context);

        if ($context['is_coach'] && empty($context['accessible_venues'])) {
            return $this->emptyCourseResponse();
        }

        $criteria = array_merge([
            'activity_type' => function_exists('intersoccer_roster_listing_activity_types')
                ? intersoccer_roster_listing_activity_types('course')
                : [Roster::ACTIVITY_COURSE, 'Course, Girls Only', "Course, Girls' only"],
            'is_placeholder' => 0,
        ], $this->resolveGirlsOnlyRepositoryCriteria($filters, $girls_only));

        // Add event_completed filter based on status
        if (isset($filters['status']) && $filters['status'] === 'closed') {
            $criteria['event_completed'] = 1;
        } elseif (!isset($filters['status']) || $filters['status'] !== 'all') {
            // Default: exclude closed rosters
            $criteria['event_completed'] = 0;
        }
        // If status is 'all', don't filter by event_completed

        $criteria = $this->applyListingFacetCriteria($criteria, $filters, $context, ['venue', 'course_day', 'age_group', 'city']);

        $year_criteria = $criteria;
        unset($year_criteria['program_year']);
        $this->loadProgramYearOptions($year_criteria);

        $start_time = microtime(true);
        $aggregates = $this->repository->getListingAggregates($criteria, [
            'order_statuses' => $this->allowed_statuses,
        ]);
        $rosters = $this->filterListingRows($this->mapListingAggregatesToRows($aggregates), 'course');

        // Recover course products stored under camp-shaped activity_type (mis-labeled only; camp facets excluded in filter).
        if (!$girls_only) {
            $mislabel_criteria = $criteria;
            $mislabel_criteria['activity_type'] = function_exists('intersoccer_roster_listing_activity_types')
                ? intersoccer_roster_listing_activity_types('camp')
                : [Roster::ACTIVITY_CAMP, 'Camp, Girls Only', "Camp, Girls' only"];
            $mislabel_aggregates = $this->repository->getListingAggregates($mislabel_criteria, [
                'order_statuses' => $this->allowed_statuses,
            ]);
            $recovered = $this->filterListingRows($this->mapListingAggregatesToRows($mislabel_aggregates), 'course');
            $rosters = $this->mergeListingRowsByOrderItemId($rosters, $recovered);
        }

        $query_time = microtime(true) - $start_time;

        $girls_only_mode = $this->normaliseGirlsOnlyMode($filters['girls_only_mode'] ?? '');
        if ($girls_only || $girls_only_mode === 'girls_only') {
            $rosters = $this->filterGirlsOnlyListingRows($rosters);
        } elseif ($girls_only_mode !== 'all') {
            $rosters = array_values(array_filter($rosters, function ($row) {
                return !function_exists('intersoccer_roster_row_matches_girls_only_listing')
                    || !intersoccer_roster_row_matches_girls_only_listing($row);
            }));
        }

        if (empty($rosters)) {
            $empty = $this->emptyCourseResponse($query_time);
            $empty['filters'] = $this->attachProgramYearFilterOptions($empty['filters']);
            return $empty;
        }

        $aggregation = $this->aggregateCourseGroups($rosters, $girls_only, $consolidated);

        $all_groups = array_values($aggregation['groups']);
        $filter_sets = $aggregation['filters'];

        $display_groups = $this->applyCourseFilters($all_groups, $filters);
        $grouped = $this->groupCoursesBySeasonDay($display_groups);
        $available_filters = $this->attachProgramYearFilterOptions(
            $this->getAvailableCourseFilterOptions($all_groups, $filters)
        );

        return [
            'query_time' => $query_time,
            'all_groups' => $all_groups,
            'display_groups' => $display_groups,
            'grouped' => $grouped,
            'filters' => $available_filters,
        ];
    }

    private function normaliseCourseFilters(array $filters): array {
        return [
            'season' => isset($filters['season']) ? sanitize_text_field($filters['season']) : '',
            'venue' => isset($filters['venue']) ? sanitize_text_field($filters['venue']) : '',
            'course_day' => isset($filters['course_day']) ? sanitize_text_field($filters['course_day']) : '',
            'age_group' => isset($filters['age_group']) ? sanitize_text_field($filters['age_group']) : '',
            'city' => isset($filters['city']) ? sanitize_text_field($filters['city']) : '',
            'status' => isset($filters['status']) ? sanitize_text_field($filters['status']) : '',
            'girls_only_mode' => $this->normaliseGirlsOnlyMode($filters['girls_only_mode'] ?? ''),
            'program_year' => $this->normaliseProgramYearFilter($filters['program_year'] ?? ''),
        ];
    }

    /**
     * @param mixed $mode
     * @return string mixed|all|girls_only
     */
    private function normaliseGirlsOnlyMode($mode): string {
        $mode = sanitize_key((string) $mode);
        if (in_array($mode, ['yes', 'girls_only'], true)) {
            return 'girls_only';
        }
        if (in_array($mode, ['no', 'mixed'], true)) {
            return 'mixed';
        }
        if ($mode === 'all' || $mode === '') {
            return 'all';
        }

        return 'all';
    }

    /**
     * Repository girls_only criterion for camp/course listings.
     *
     * Yes/No listing uses PHP post-filter (product_name / activity_type / flag) so
     * rows with Girls Only=Yes meta but stale girls_only=0 are not dropped by SQL.
     * Dedicated getGirlsOnlyListings still passes $legacyGirlsOnlyFlag=true → SQL =1.
     *
     * @param array<string,mixed> $filters
     * @return array<string,int>
     */
    private function resolveGirlsOnlyRepositoryCriteria(array $filters, bool $legacyGirlsOnlyFlag): array {
        if ($legacyGirlsOnlyFlag) {
            return ['girls_only' => 1];
        }

        // Intentionally empty: SQL on girls_only hides unreconciled Yes-meta rows (flag still 0).
        return [];
    }

    private function emptyCourseResponse(float $query_time = 0.0): array {
        return [
            'query_time' => $query_time,
            'all_groups' => [],
            'display_groups' => [],
            'grouped' => [],
            'filters' => [
                'seasons' => [],
                'venues' => [],
                'course_days' => [],
                'age_groups' => [],
                'cities' => [],
            ],
        ];
    }

    private function aggregateCourseGroups(array $rosters, bool $girls_only, bool $consolidated = true): array {
        $groups = [];
        $filters = [
            'seasons' => [],
            'venues' => [],
            'course_days' => [],
            'age_groups' => [],
            'cities' => [],
        ];

        foreach ($rosters as $row) {
            if ($consolidated && function_exists('intersoccer_consolidated_roster_group_key')) {
                $signature = intersoccer_consolidated_roster_group_key($row, 'course');
            } else {
                $signature = $row['event_signature'];
                if (empty($signature)) {
                    $signature = md5(($row['product_id'] ?? 0) . '|' . ($row['course_day'] ?? '') . '|' . ($row['venue'] ?? '') . '|' . ($row['times'] ?? ''));
                }
            }

            if (!isset($groups[$signature])) {
                $season_raw = $row['season'] ?? 'N/A';
                $season_display = function_exists('intersoccer_roster_normalize_course_listing_season')
                    ? \intersoccer_roster_normalize_course_listing_season($season_raw, $row)
                    : \intersoccer_normalize_season_for_display($season_raw);

                $groups[$signature] = [
                    'event_signature' => $row['event_signature'] ?: $signature,
                    'season' => $season_display,
                    'season_raw' => $season_raw,
                    'program_year' => $this->programYearForGroup($row),
                    'venue' => $row['venue'] ?? 'N/A',
                    'city' => $row['city'] ?? 'N/A',
                    'age_group' => $row['age_group'] ?? 'N/A',
                    'times' => $row['times'] ?? 'N/A',
                    'course_day' => $row['course_day'] ?? 'N/A',
                    'product_name' => $row['product_name'] ?? 'N/A',
                    'girls_only' => (int) ($row['girls_only'] ?? 0),
                    'variation_ids' => [],
                    'order_item_ids' => [],
                    'merged_event_signatures' => [],
                    'start_dates' => [],
                    'end_dates' => [],
                ];
            }

            $group =& $groups[$signature];
            $group['girls_only'] = max((int) ($group['girls_only'] ?? 0), (int) ($row['girls_only'] ?? 0));

            $this->mergeListingRowIdsIntoGroup($group, $row);

            if (!empty($row['start_date'])) {
                $group['start_dates'][] = $row['start_date'];
            }

            if (!empty($row['end_date'])) {
                $group['end_dates'][] = $row['end_date'];
            }

            if (empty($group['product_name']) || $group['product_name'] === 'N/A') {
                $group['product_name'] = $row['product_name'] ?? 'N/A';
            }
        }

        if (function_exists('intersoccer_roster_merge_course_groups_with_empty_season')) {
            $groups = intersoccer_roster_merge_course_groups_with_empty_season($groups);
        }
        if (function_exists('intersoccer_roster_merge_course_groups_by_shared_facets')) {
            $groups = intersoccer_roster_merge_course_groups_by_shared_facets($groups);
        }

        foreach ($groups as &$group) {
            $group['variation_ids'] = array_values($group['variation_ids']);
            $group['order_item_ids'] = array_keys($group['order_item_ids']);
            $group['merged_event_signatures'] = array_keys($group['merged_event_signatures'] ?? []);
            $group['consolidated_listing'] = $consolidated;
            $group['total_players'] = count($group['order_item_ids']);

            $group['corrected_start_date'] = $this->getEarliestDate($group['start_dates']);
            $group['corrected_end_date'] = $this->getLatestDate($group['end_dates']);

            if (function_exists('intersoccer_roster_normalize_course_listing_season')) {
                $group['season'] = \intersoccer_roster_normalize_course_listing_season(
                    $group['season_raw'] ?? $group['season'],
                    [
                        'product_name' => $group['product_name'] ?? '',
                        'course_day' => $group['course_day'] ?? '',
                        'activity_type' => 'Course',
                    ]
                );
            }

            $filters['seasons'][$group['season']] = $group['season'];
            $filters['venues'][$group['venue']] = $group['venue'];
            if (!empty($group['course_day']) && $group['course_day'] !== 'N/A') {
                $filters['course_days'][$group['course_day']] = $group['course_day'];
            }
            if (!empty($group['age_group']) && $group['age_group'] !== 'N/A') {
                $filters['age_groups'][$group['age_group']] = $group['age_group'];
            }
            if (!empty($group['city']) && $group['city'] !== 'N/A') {
                $filters['cities'][$group['city']] = $group['city'];
            }

            unset($group['start_dates'], $group['end_dates']);
        }
        unset($group);

        foreach ($filters as $key => $values) {
            $filters[$key] = array_values($values);
            sort($filters[$key], SORT_NATURAL | SORT_FLAG_CASE);
        }

        return [
            'groups' => $groups,
            'filters' => $filters,
        ];
    }

    private function applyCourseFilters(array $groups, array $filters): array {
        return array_values(array_filter($groups, function ($group) use ($filters) {
            if ($filters['season'] && function_exists('intersoccer_roster_course_season_filter_matches')) {
                if (!intersoccer_roster_course_season_filter_matches($group, $filters['season'])) {
                    return false;
                }
            } elseif ($filters['season'] && $group['season'] !== $filters['season'] && $group['season_raw'] !== $filters['season']) {
                return false;
            }
            if ($filters['venue'] && $group['venue'] !== $filters['venue']) {
                return false;
            }
            if ($filters['course_day'] && $group['course_day'] !== $filters['course_day']) {
                return false;
            }
            if ($filters['age_group'] && $group['age_group'] !== $filters['age_group']) {
                return false;
            }
            if ($filters['city'] && $group['city'] !== $filters['city']) {
                return false;
            }
            if (!$this->groupMatchesProgramYear($group, (string) ($filters['program_year'] ?? ''))) {
                return false;
            }
            return true;
        }));
    }

    /**
     * Filter groups by all course dimensions except one; used to derive cascading option lists.
     */
    private function filterCourseGroupsExcept(array $groups, array $filters, string $omit_dimension): array {
        return array_values(array_filter($groups, function ($group) use ($filters, $omit_dimension) {
            if ($omit_dimension !== 'season' && $filters['season']) {
                if (function_exists('intersoccer_roster_course_season_filter_matches')) {
                    if (!intersoccer_roster_course_season_filter_matches($group, $filters['season'])) {
                        return false;
                    }
                } elseif ($group['season'] !== $filters['season'] && $group['season_raw'] !== $filters['season']) {
                    return false;
                }
            }
            if ($omit_dimension !== 'venue' && $filters['venue'] && $group['venue'] !== $filters['venue']) {
                return false;
            }
            if ($omit_dimension !== 'course_day' && $filters['course_day'] && $group['course_day'] !== $filters['course_day']) {
                return false;
            }
            if ($omit_dimension !== 'age_group' && $filters['age_group'] && $group['age_group'] !== $filters['age_group']) {
                return false;
            }
            if ($omit_dimension !== 'city' && $filters['city'] && $group['city'] !== $filters['city']) {
                return false;
            }
            if ($omit_dimension !== 'program_year' && !$this->groupMatchesProgramYear($group, (string) ($filters['program_year'] ?? ''))) {
                return false;
            }
            return true;
        }));
    }

    /**
     * Return cascading filter option lists for Courses: each dimension lists only values still valid given other selections.
     */
    private function getAvailableCourseFilterOptions(array $all_groups, array $filters): array {
        $dimensions = [
            'seasons' => 'season',
            'venues' => 'venue',
            'course_days' => 'course_day',
            'age_groups' => 'age_group',
            'cities' => 'city',
        ];
        $result = [];
        foreach ($dimensions as $key => $field) {
            $filtered = $this->filterCourseGroupsExcept($all_groups, $filters, $field);
            $values = [];
            foreach ($filtered as $group) {
                $v = $group[$field] ?? '';
                if ($v !== '' && $v !== 'N/A') {
                    $values[$v] = true;
                }
            }
            $result[$key] = array_keys($values);
            sort($result[$key], SORT_NATURAL | SORT_FLAG_CASE);
        }
        return $result;
    }

    private function groupCoursesBySeasonDay(array $groups): array {
        usort($groups, function ($a, $b) {
            return strcmp($a['season'], $b['season'])
                ?: strcmp($a['course_day'], $b['course_day'])
                ?: strcmp($a['venue'], $b['venue'])
                ?: strcmp($a['age_group'], $b['age_group']);
        });

        $grouped = [];
        foreach ($groups as $group) {
            $season = $group['season'] ?: 'N/A';
            $day = $group['course_day'] ?: 'N/A';
            $grouped[$season][$day][] = $group;
        }

        if (!empty($grouped)) {
            krsort($grouped, SORT_NATURAL);
            foreach ($grouped as &$days) {
                ksort($days, SORT_NATURAL);
            }
        }

        return $grouped;
    }

    /**
     * Aggregate roster data for Girls Only listings (camps & courses).
     */
    public function getGirlsOnlyListings(array $filters = [], array $context = []): array {
        $filters = $this->normaliseGirlsFilters($filters);
        $context = $this->normaliseContext($context);

        if ($context['is_coach'] && empty($context['accessible_venues'])) {
            return $this->emptyGirlsResponse();
        }

        $criteria = [
            'is_placeholder' => 0,
            'girls_only' => 1,
        ];

        if (isset($filters['status']) && $filters['status'] === 'closed') {
            $criteria['event_completed'] = 1;
        } elseif (!isset($filters['status']) || $filters['status'] !== 'all') {
            $criteria['event_completed'] = 0;
        }

        $criteria = $this->applyListingFacetCriteria($criteria, $filters, $context, ['venue', 'camp_terms', 'course_day', 'age_group', 'city']);

        $year_criteria = $criteria;
        unset($year_criteria['program_year']);
        $this->loadProgramYearOptions($year_criteria);

        $start_time = microtime(true);
        $aggregates = $this->repository->getListingAggregates($criteria, [
            'order_statuses' => $this->allowed_statuses,
        ]);
        $prepared = $this->mapListingAggregatesToRows($aggregates);
        $rosters = $this->filterGirlsOnlyListingRows($prepared);
        $query_time = microtime(true) - $start_time;


        if (empty($rosters)) {
            $empty = $this->emptyGirlsResponse($query_time);
            $empty['filters'] = $this->attachProgramYearFilterOptions($empty['filters']);
            return $empty;
        }

        $aggregation = $this->aggregateGirlsGroups($rosters);
        $all_groups = array_merge($aggregation['camps'], $aggregation['courses']);
        $filter_sets = $aggregation['filters'];

        $display_groups = $this->applyGirlsFilters($all_groups, $filters);
        $grouped = $this->groupGirlsBySeasonType($display_groups);

        return [
            'query_time' => $query_time,
            'all_groups' => $all_groups,
            'display_groups' => $display_groups,
            'grouped_camps' => $grouped['camps'],
            'grouped_courses' => $grouped['courses'],
            'filters' => $this->attachProgramYearFilterOptions([
                'seasons' => $filter_sets['seasons'],
                'venues' => $filter_sets['venues'],
                'camp_terms' => $filter_sets['camp_terms'],
                'course_days' => $filter_sets['course_days'],
                'age_groups' => $filter_sets['age_groups'],
                'cities' => $filter_sets['cities'],
            ]),
        ];
    }

    /**
     * Aggregate roster data for Tournament listings.
     */
    public function getTournamentListings(array $filters = [], array $context = []): array {
        $filters = $this->normaliseTournamentFilters($filters);
        $context = $this->normaliseContext($context);

        if ($context['is_coach'] && empty($context['accessible_venues'])) {
            return $this->emptyTournamentResponse();
        }

        $criteria = [
            'activity_type' => ['Tournament', 'Tournament, Girls Only', "Tournament, Girls' only"],
            'is_placeholder' => 0,
        ];

        $criteria = $this->applyListingFacetCriteria($criteria, $filters, $context, ['venue', 'age_group', 'city', 'times']);

        $year_criteria = $criteria;
        unset($year_criteria['program_year']);
        $this->loadProgramYearOptions($year_criteria);

        $start_time = microtime(true);
        $aggregates = $this->repository->getListingAggregates($criteria, [
            'order_statuses' => $this->allowed_statuses,
        ]);
        $rosters = $this->mapListingAggregatesToRows($aggregates);
        $query_time = microtime(true) - $start_time;

        if (empty($rosters)) {
            $empty = $this->emptyTournamentResponse($query_time);
            $empty['filters'] = $this->attachProgramYearFilterOptions($empty['filters']);
            return $empty;
        }

        $aggregation = $this->aggregateTournamentGroups($rosters);
        $all_groups = array_values($aggregation['groups']);
        $filter_sets = $aggregation['filters'];

        $display_groups = $this->applyTournamentFilters($all_groups, $filters);
        $grouped = $this->groupTournamentsBySeason($display_groups);

        return [
            'query_time' => $query_time,
            'all_groups' => $all_groups,
            'display_groups' => $display_groups,
            'grouped' => $grouped,
            'filters' => $this->attachProgramYearFilterOptions([
                'seasons' => $filter_sets['seasons'],
                'venues' => $filter_sets['venues'],
                'age_groups' => $filter_sets['age_groups'],
                'cities' => $filter_sets['cities'],
                'times' => $filter_sets['times'],
            ]),
        ];
    }

    private function normaliseGirlsFilters(array $filters): array {
        return [
            'season' => isset($filters['season']) ? sanitize_text_field($filters['season']) : '',
            'venue' => isset($filters['venue']) ? sanitize_text_field($filters['venue']) : '',
            'camp_terms' => isset($filters['camp_terms']) ? sanitize_text_field($filters['camp_terms']) : '',
            'course_day' => isset($filters['course_day']) ? sanitize_text_field($filters['course_day']) : '',
            'age_group' => isset($filters['age_group']) ? sanitize_text_field($filters['age_group']) : '',
            'city' => isset($filters['city']) ? sanitize_text_field($filters['city']) : '',
            'type' => isset($filters['type']) ? sanitize_key($filters['type']) : '',
            'status' => isset($filters['status']) ? sanitize_text_field($filters['status']) : '',
            'program_year' => $this->normaliseProgramYearFilter($filters['program_year'] ?? ''),
        ];
    }

    private function emptyGirlsResponse(float $query_time = 0.0): array {
        return [
            'query_time' => $query_time,
            'all_groups' => [],
            'display_groups' => [],
            'grouped_camps' => [],
            'grouped_courses' => [],
            'filters' => [
                'seasons' => [],
                'venues' => [],
                'camp_terms' => [],
                'course_days' => [],
                'age_groups' => [],
                'cities' => [],
            ],
        ];
    }

    private function aggregateGirlsGroups(array $rosters): array {
        $camps = [];
        $courses = [];
        $filters = [
            'seasons' => [],
            'venues' => [],
            'camp_terms' => [],
            'course_days' => [],
            'age_groups' => [],
            'cities' => [],
        ];

        foreach ($rosters as $row) {
            $bucket = function_exists('intersoccer_roster_girls_only_listing_bucket')
                ? intersoccer_roster_girls_only_listing_bucket($row)
                : '';
            if ($bucket === '') {
                continue;
            }

            $signature = $row['event_signature'];
            if (empty($signature)) {
                $signature = md5(($row['product_id'] ?? 0) . '|' . ($row['activity_type'] ?? '') . '|' . ($row['venue'] ?? '') . '|' . ($row['times'] ?? ''));
            }

            if ($bucket === 'camp') {
                if (!isset($camps[$signature])) {
                    $season_raw = $this->deriveSeasonFromCamp($row);
                    $camps[$signature] = $this->initialGirlsGroup($row, $season_raw, 'camp_terms');
                }
                $group =& $camps[$signature];
            } elseif ($bucket === 'course') {
                if (!isset($courses[$signature])) {
                    $season_raw = $row['season'] ?? 'N/A';
                    $courses[$signature] = $this->initialGirlsGroup($row, $season_raw, 'course_day');
                    $courses[$signature]['course_day'] = $row['course_day'] ?? 'N/A';
                }
                $group =& $courses[$signature];
            } else {
                if (!isset($camps[$signature])) {
                    $season_raw = $row['season'] ?? 'N/A';
                    $camps[$signature] = $this->initialGirlsGroup($row, $season_raw, 'camp_terms');
                    $camps[$signature]['camp_terms'] = $row['product_name'] ?? __('Tournament', 'intersoccer-reports-rosters');
                }
                $group =& $camps[$signature];
            }

            if (!empty($row['variation_id']) || !empty($row['_listing_aggregate']) || !empty($row['order_item_id'])) {
                $this->mergeListingRowIdsIntoGroup($group, $row);
            }
            if (!empty($row['start_date'])) {
                $group['start_dates'][] = $row['start_date'];
            }
            if (!empty($row['end_date'])) {
                $group['end_dates'][] = $row['end_date'];
            }
            $group['event_completed'] = max(
                (int) ($group['event_completed'] ?? 0),
                !empty($row['event_completed']) ? 1 : 0
            );
            if (empty($group['product_name']) || $group['product_name'] === 'N/A') {
                $group['product_name'] = $row['product_name'] ?? 'N/A';
            }
        }

        $camps_list = $this->finaliseGirlsGroups($camps, $filters, true);
        $courses_list = $this->finaliseGirlsGroups($courses, $filters, false);

        return [
            'camps' => $camps_list,
            'courses' => $courses_list,
            'filters' => $filters,
        ];
    }

    private function initialGirlsGroup(array $row, string $season_raw, string $term_key): array {
        $season_display = \intersoccer_normalize_season_for_display($season_raw);

        return [
            'event_signature' => $row['event_signature'] ?: md5(json_encode($row)),
            'season' => $season_display,
            'season_raw' => $season_raw,
            'program_year' => $this->programYearForGroup($row),
            'venue' => $row['venue'] ?? 'N/A',
            'city' => $row['city'] ?? 'N/A',
            'age_group' => $row['age_group'] ?? 'N/A',
            'times' => $row['times'] ?? 'N/A',
            'product_name' => $row['product_name'] ?? 'N/A',
            'variation_ids' => [],
            'order_item_ids' => [],
            'start_dates' => [],
            'end_dates' => [],
            'event_completed' => 0,
            'camp_terms' => $term_key === 'camp_terms' ? ($row['camp_terms'] ?? 'N/A') : 'N/A',
            'course_day' => $term_key === 'course_day' ? ($row['course_day'] ?? 'N/A') : 'N/A',
            'total_players' => 0,
        ];
    }

    private function finaliseGirlsGroups(array $groups, array &$filters, bool $isCamp): array {
        foreach ($groups as &$group) {
            $group['variation_ids'] = array_values($group['variation_ids']);
            $group['order_item_ids'] = array_keys($group['order_item_ids']);
            $group['total_players'] = count($group['order_item_ids']);

            $group['corrected_start_date'] = $this->getEarliestDate($group['start_dates']);
            $group['corrected_end_date'] = $this->getLatestDate($group['end_dates']);
            if (function_exists('intersoccer_roster_nullable_storage_date')) {
                $group['start_date'] = intersoccer_roster_nullable_storage_date($group['corrected_start_date'] ?? null);
                $group['end_date'] = intersoccer_roster_nullable_storage_date($group['corrected_end_date'] ?? null);
            } else {
                $group['start_date'] = $group['corrected_start_date'] ?? null;
                $group['end_date'] = $group['corrected_end_date'] ?? null;
            }

            $filters['seasons'][$group['season']] = $group['season'];
            $filters['venues'][$group['venue']] = $group['venue'];
            if (!empty($group['age_group']) && $group['age_group'] !== 'N/A') {
                $filters['age_groups'][$group['age_group']] = $group['age_group'];
            }
            if (!empty($group['city']) && $group['city'] !== 'N/A') {
                $filters['cities'][$group['city']] = $group['city'];
            }

            if ($isCamp) {
                if (!empty($group['camp_terms']) && $group['camp_terms'] !== 'N/A') {
                    $filters['camp_terms'][$group['camp_terms']] = $group['camp_terms'];
                }
            } else {
                if (!empty($group['course_day']) && $group['course_day'] !== 'N/A') {
                    $filters['course_days'][$group['course_day']] = $group['course_day'];
                }
            }

            unset($group['start_dates'], $group['end_dates']);
        }

        return array_values($groups);
    }

    private function applyGirlsFilters(array $groups, array $filters): array {
        return array_values(array_filter($groups, function ($group) use ($filters) {
            $season = (string) ($filters['season'] ?? '');
            $type = (string) ($filters['type'] ?? '');
            $venue = (string) ($filters['venue'] ?? '');
            $camp_terms = (string) ($filters['camp_terms'] ?? '');
            $course_day = (string) ($filters['course_day'] ?? '');
            $age_group = (string) ($filters['age_group'] ?? '');
            $city = (string) ($filters['city'] ?? '');

            if ($season !== '') {
                if (function_exists('intersoccer_roster_listing_season_filter_matches')) {
                    $row = [
                        'season' => (string) ($group['season_raw'] ?? $group['season'] ?? ''),
                        'start_date' => (string) ($group['corrected_start_date'] ?? $group['start_date'] ?? ''),
                        'product_name' => (string) ($group['product_name'] ?? ''),
                    ];
                    $season_kind = $type === 'courses' ? 'course' : 'camp';
                    if (!intersoccer_roster_listing_season_filter_matches($row, $season, $season_kind)) {
                        return false;
                    }
                } elseif (($group['season'] ?? '') !== $season && ($group['season_raw'] ?? '') !== $season) {
                    return false;
                }
            }
            if ($venue !== '' && ($group['venue'] ?? '') !== $venue) {
                return false;
            }
            if ($type === 'camps') {
                $is_camp = !empty($group['camp_terms']) && $group['camp_terms'] !== 'N/A';
                if (!$is_camp) {
                    return false;
                }
            } elseif ($type === 'courses') {
                $is_camp = !empty($group['camp_terms']) && $group['camp_terms'] !== 'N/A';
                if ($is_camp) {
                    return false;
                }
            }
            if ($camp_terms !== '' && (!isset($group['camp_terms']) || $group['camp_terms'] !== $camp_terms)) {
                return false;
            }
            if ($course_day !== '' && (!isset($group['course_day']) || $group['course_day'] !== $course_day)) {
                return false;
            }
            if ($age_group !== '' && ($group['age_group'] ?? '') !== $age_group) {
                return false;
            }
            if ($city !== '' && ($group['city'] ?? '') !== $city) {
                return false;
            }
            if (!$this->groupMatchesProgramYear($group, (string) ($filters['program_year'] ?? ''))) {
                return false;
            }
            return true;
        }));
    }

    private function groupGirlsBySeasonType(array $groups): array {
        $buckets = [
            'camps' => [],
            'courses' => [],
        ];

        foreach ($groups as $group) {
            $season = $group['season'] ?: 'N/A';
            $has_course_day = !empty($group['course_day']) && $group['course_day'] !== 'N/A';
            $has_camp_terms = !empty($group['camp_terms']) && $group['camp_terms'] !== 'N/A';
            $bucketKey = $has_course_day && !$has_camp_terms ? 'courses' : 'camps';

            if ($bucketKey === 'courses') {
                $course_day = $group['course_day'] ?: 'N/A';
                if (!isset($buckets[$bucketKey][$season][$course_day])) {
                    $buckets[$bucketKey][$season][$course_day] = [];
                }
                $buckets[$bucketKey][$season][$course_day][] = $group;
                continue;
            }

            if (!isset($buckets[$bucketKey][$season])) {
                $buckets[$bucketKey][$season] = [];
            }

            $buckets[$bucketKey][$season][] = $group;
        }

        foreach ($buckets as $type => $seasons) {
            if (empty($seasons)) {
                $buckets[$type] = [];
                continue;
            }

            krsort($seasons, SORT_NATURAL);

            foreach ($seasons as &$items) {
                if ($type === 'courses') {
                    ksort($items, SORT_NATURAL);
                    foreach ($items as &$day_courses) {
                        usort($day_courses, function ($a, $b) {
                            return strcmp($a['venue'], $b['venue'])
                                ?: strcmp($a['age_group'], $b['age_group']);
                        });
                    }
                    unset($day_courses);
                    continue;
                }

                usort($items, function ($a, $b) {
                    return strcmp($a['venue'], $b['venue'])
                        ?: strcmp($a['age_group'], $b['age_group']);
                });
            }
            unset($items);

            $buckets[$type] = $seasons;
        }

        return $buckets;
    }

    private function normaliseTournamentFilters(array $filters): array {
        return [
            'season' => isset($filters['season']) ? sanitize_text_field($filters['season']) : '',
            'venue' => isset($filters['venue']) ? sanitize_text_field($filters['venue']) : '',
            'age_group' => isset($filters['age_group']) ? sanitize_text_field($filters['age_group']) : '',
            'city' => isset($filters['city']) ? sanitize_text_field($filters['city']) : '',
            'times' => isset($filters['times']) ? sanitize_text_field($filters['times']) : '',
            'program_year' => $this->normaliseProgramYearFilter($filters['program_year'] ?? ''),
        ];
    }

    private function emptyTournamentResponse(float $query_time = 0.0): array {
        return [
            'query_time' => $query_time,
            'all_groups' => [],
            'display_groups' => [],
            'grouped' => [],
            'filters' => [
                'seasons' => [],
                'venues' => [],
                'age_groups' => [],
                'cities' => [],
                'times' => [],
            ],
        ];
    }

    private function aggregateTournamentGroups(array $rosters): array {
        $groups = [];
        $filters = [
            'seasons' => [],
            'venues' => [],
            'age_groups' => [],
            'cities' => [],
            'times' => [],
        ];

        foreach ($rosters as $row) {
            $season_raw = isset($row['season']) && $row['season'] !== '' ? $row['season'] : 'N/A';
            $season_display = \intersoccer_normalize_season_for_display($season_raw);
            $venue = isset($row['venue']) && $row['venue'] !== '' ? $row['venue'] : 'N/A';
            $city = isset($row['city']) && $row['city'] !== '' ? $row['city'] : 'N/A';
            $age_group = isset($row['age_group']) && $row['age_group'] !== '' ? $row['age_group'] : 'N/A';
            $times = isset($row['times']) && $row['times'] !== '' ? $row['times'] : 'N/A';
            $product_name = isset($row['product_name']) && $row['product_name'] !== '' ? $row['product_name'] : __('Tournament', 'intersoccer-reports-rosters');

            $product_id = isset($row['product_id']) ? (int) $row['product_id'] : 0;
            if (function_exists('intersoccer_get_english_product_name')) {
                $product_name = intersoccer_get_english_product_name($product_name, $product_id);
            }

            $signature = !empty($row['event_signature'])
                ? $row['event_signature']
                : md5($product_name . '|' . $venue . '|' . $times . '|' . ($row['start_date'] ?? ''));

            if (!isset($groups[$signature])) {
                $groups[$signature] = [
                    'event_signature' => !empty($row['event_signature']) ? $row['event_signature'] : $signature,
                    'season' => $season_display,
                    'season_raw' => $season_raw,
                    'program_year' => $this->programYearForGroup($row),
                    'venue' => $venue,
                    'city' => $city,
                    'age_group' => $age_group,
                    'times' => $times,
                    'product_name' => $product_name,
                    'variation_ids' => [],
                    'order_item_ids' => [],
                    'start_dates' => [],
                    'end_dates' => [],
                    'total_players' => 0,
                ];
            }

            $group =& $groups[$signature];
            $this->mergeListingRowIdsIntoGroup($group, $row);
            if (!empty($row['start_date']) && $row['start_date'] !== '1970-01-01') {
                $group['start_dates'][] = $row['start_date'];
            }
            if (!empty($row['end_date']) && $row['end_date'] !== '1970-01-01') {
                $group['end_dates'][] = $row['end_date'];
            }

            if ($season_display !== 'N/A') {
                $filters['seasons'][$season_display] = $season_display;
            }
            if ($venue !== 'N/A') {
                $filters['venues'][$venue] = $venue;
            }
            if ($age_group !== 'N/A') {
                $filters['age_groups'][$age_group] = $age_group;
            }
            if ($city !== 'N/A') {
                $filters['cities'][$city] = $city;
            }
            if ($times !== 'N/A') {
                $filters['times'][$times] = $times;
            }
        }

        foreach ($groups as &$group) {
            $group['variation_ids'] = array_values($group['variation_ids']);
            $group['order_item_ids'] = array_keys($group['order_item_ids']);
            $group['merged_event_signatures'] = array_keys($group['merged_event_signatures'] ?? []);
            $group['total_players'] = count($group['order_item_ids']);
            $group['corrected_start_date'] = $this->getEarliestDate($group['start_dates']);
            $group['corrected_end_date'] = $this->getLatestDate($group['end_dates']);
            unset($group['start_dates'], $group['end_dates']);
        }
        unset($group);

        foreach ($filters as $key => $values) {
            $filters[$key] = array_values(array_unique($values));
            sort($filters[$key], SORT_NATURAL | SORT_FLAG_CASE);
        }

        return [
            'groups' => $groups,
            'filters' => $filters,
        ];
    }

    private function applyTournamentFilters(array $groups, array $filters): array {
        return array_values(array_filter($groups, function ($group) use ($filters) {
            if ($filters['season'] && $group['season'] !== $filters['season'] && ($group['season_raw'] ?? '') !== $filters['season']) {
                return false;
            }
            if ($filters['venue'] && $group['venue'] !== $filters['venue']) {
                return false;
            }
            if ($filters['age_group'] && $group['age_group'] !== $filters['age_group']) {
                return false;
            }
            if ($filters['city'] && $group['city'] !== $filters['city']) {
                return false;
            }
            if ($filters['times'] && $group['times'] !== $filters['times']) {
                return false;
            }
            if (!$this->groupMatchesProgramYear($group, (string) ($filters['program_year'] ?? ''))) {
                return false;
            }
            return true;
        }));
    }

    private function groupTournamentsBySeason(array $groups): array {
        usort($groups, function ($a, $b) {
            return strcmp($a['venue'], $b['venue'])
                ?: strcmp($a['age_group'], $b['age_group'])
                ?: strcmp($a['times'], $b['times']);
        });

        $grouped = [];
        foreach ($groups as $group) {
            $season = $group['season'] ?: 'N/A';
            if (!isset($grouped[$season])) {
                $grouped[$season] = [];
            }
            $grouped[$season][] = $group;
        }

        if (!empty($grouped)) {
            krsort($grouped, SORT_NATURAL);
        }

        return $grouped;
    }

    private function aggregateCampGroups(array $rosters, bool $girls_only, bool $consolidated = true): array {
        $groups = [];

        $filters = [
            'seasons' => [],
            'venues' => [],
            'camp_terms' => [],
            'age_groups' => [],
            'cities' => [],
        ];

        foreach ($rosters as $row) {
            if ($consolidated && function_exists('intersoccer_consolidated_roster_group_key')) {
                $signature = intersoccer_consolidated_roster_group_key($row, 'camp');
            } else {
                $signature = $row['event_signature'];
                if (empty($signature)) {
                    $signature = md5(($row['product_id'] ?? 0) . '|' . ($row['start_date'] ?? '') . '|' . ($row['venue'] ?? '') . '|' . ($row['camp_terms'] ?? ''));
                }
            }

            if (!isset($groups[$signature])) {
                $season_raw = $this->deriveSeasonFromCamp($row);
                $season_display = \intersoccer_normalize_season_for_display($season_raw);

                $groups[$signature] = [
                    'event_signature' => $row['event_signature'] ?: $signature,
                    'camp_terms' => $row['camp_terms'] ?? 'N/A',
                    'venue' => $row['venue'] ?? 'N/A',
                    'city' => $row['city'] ?? 'N/A',
                    'age_group' => $row['age_group'] ?? 'N/A',
                    'times' => $row['times'] ?? 'N/A',
                    'product_name' => $row['product_name'] ?? 'N/A',
                    'girls_only' => (int) ($row['girls_only'] ?? 0),
                    'season' => $season_display,
                    'season_raw' => $season_raw,
                    'program_year' => $this->programYearForGroup($row),
                    'event_completed' => !empty($row['event_completed']) ? 1 : 0,
                    'variation_ids' => [],
                    'order_item_ids' => [],
                    'merged_event_signatures' => [],
                    'start_dates' => [],
                    'end_dates' => [],
                ];
            }

            $group =& $groups[$signature];
            $group['event_completed'] = max((int) ($group['event_completed'] ?? 0), !empty($row['event_completed']) ? 1 : 0);
            $group['girls_only'] = max((int) ($group['girls_only'] ?? 0), (int) ($row['girls_only'] ?? 0));

            $this->mergeListingRowIdsIntoGroup($group, $row);

            if (!empty($row['start_date'])) {
                $group['start_dates'][] = $row['start_date'];
            }

            if (!empty($row['end_date'])) {
                $group['end_dates'][] = $row['end_date'];
            }

            if (empty($group['product_name']) || $group['product_name'] === 'N/A') {
                $group['product_name'] = $row['product_name'] ?? 'N/A';
            }
        }

        foreach ($groups as &$group) {
            $group['variation_ids'] = array_values($group['variation_ids']);
            $group['order_item_ids'] = array_keys($group['order_item_ids']);
            $group['merged_event_signatures'] = array_keys($group['merged_event_signatures'] ?? []);
            $group['consolidated_listing'] = $consolidated;
            $group['total_players'] = count($group['order_item_ids']);

            $group['corrected_start_date'] = $this->getEarliestDate($group['start_dates']);
            $group['corrected_end_date'] = $this->getLatestDate($group['end_dates']);

            $filters['seasons'][$group['season']] = $group['season'];
            $filters['venues'][$group['venue']] = $group['venue'];
            if (!empty($group['camp_terms']) && $group['camp_terms'] !== 'N/A') {
                $filters['camp_terms'][$group['camp_terms']] = $group['camp_terms'];
            }
            if (!empty($group['age_group']) && $group['age_group'] !== 'N/A') {
                $filters['age_groups'][$group['age_group']] = $group['age_group'];
            }
            if (!empty($group['city']) && $group['city'] !== 'N/A') {
                $filters['cities'][$group['city']] = $group['city'];
            }

            unset($group['start_dates'], $group['end_dates']);
        }

        foreach ($filters as $key => $values) {
            $filters[$key] = array_values($values);
            sort($filters[$key], SORT_NATURAL | SORT_FLAG_CASE);
        }

        return [
            'groups' => $groups,
            'filters' => $filters,
        ];
    }

    /**
     * Merge order_item / variation / signature ids from a listing row into a group bucket.
     *
     * @param array<string,mixed> $group
     * @param array<string,mixed> $row
     */
    private function mergeListingRowIdsIntoGroup(array &$group, array $row): void {
        if (!isset($group['merged_event_signatures']) || !is_array($group['merged_event_signatures'])) {
            $group['merged_event_signatures'] = [];
        }
        if (!isset($group['variation_ids']) || !is_array($group['variation_ids'])) {
            $group['variation_ids'] = [];
        }
        if (!isset($group['order_item_ids']) || !is_array($group['order_item_ids'])) {
            $group['order_item_ids'] = [];
        }

        if (!empty($row['_listing_aggregate'])) {
            foreach ((array) ($row['merged_event_signatures'] ?? []) as $sig) {
                $sig = trim((string) $sig);
                if ($sig !== '') {
                    $group['merged_event_signatures'][$sig] = true;
                }
            }
            if (!empty($row['event_signature'])) {
                $group['merged_event_signatures'][$row['event_signature']] = true;
            }
            foreach ((array) ($row['variation_ids'] ?? []) as $vid) {
                $vid = (int) $vid;
                if ($vid > 0) {
                    $group['variation_ids'][$vid] = $vid;
                }
            }
            foreach ((array) ($row['order_item_ids'] ?? []) as $oid) {
                $oid = (int) $oid;
                if ($oid > 0) {
                    $group['order_item_ids'][$oid] = true;
                }
            }
            return;
        }

        if (!empty($row['event_signature'])) {
            $group['merged_event_signatures'][$row['event_signature']] = true;
        }
        if (!empty($row['variation_id'])) {
            $group['variation_ids'][$row['variation_id']] = $row['variation_id'];
        }
        if (!empty($row['order_item_id'])) {
            $group['order_item_ids'][$row['order_item_id']] = true;
        }
    }

    private function deriveSeasonFromCamp(array $row): string {
        $season = (!empty($row['season']) && $row['season'] !== 'N/A') ? $row['season'] : '';
        $year = $this->extractYearFromCampRow($row);


        if ($season && preg_match('/^(\w+)\s+Week\s+\d+/i', $season, $m)) {
            $base = ucfirst(strtolower($m[1]));
            return $base . ' Camps' . ($year ? ' ' . $year : '');
        }

        if (!empty($season)) {
            return $season;
        }

        $camp_terms = $row['camp_terms'] ?? '';
        $seasonless_week = function_exists('intersoccer_reports_camp_term_is_seasonless_week')
            && intersoccer_reports_camp_term_is_seasonless_week($camp_terms);
        if (!$seasonless_week && !empty($camp_terms) && $camp_terms !== 'N/A') {
            $parts = explode('-', $camp_terms);
            $derived = !empty($parts[0]) ? ucfirst(trim($parts[0])) : '';

            if ($derived && preg_match('/^(\w+)\s+Week\s+\d+/i', $derived, $m)) {
                $base = ucfirst(strtolower($m[1]));
                return $base . ' Camps' . ($year ? ' ' . $year : '');
            }

            // A seasonless "Week 1: March 22-25" label must not become the season.
            if (!empty($derived) && !preg_match('/^week\b/i', $derived)) {
                return $derived;
            }
        }

        $product_name = $row['product_name'] ?? '';
        if (!empty($product_name) && preg_match('/(Summer|Winter|Easter|Autumn|Spring|Herbst|Frühling|Sommer|Oster|Pâques)/i', $product_name, $pm)) {
            $base = ucfirst(strtolower($pm[1]));
            return $base . ' Camps' . ($year ? ' ' . $year : '');
        }

        return 'N/A';
    }

    private function extractYearFromCampRow(array $row): string {
        if (!empty($row['start_date']) && $row['start_date'] !== '1970-01-01') {
            return date('Y', strtotime($row['start_date']));
        }
        if (!empty($row['end_date']) && $row['end_date'] !== '1970-01-01') {
            return date('Y', strtotime($row['end_date']));
        }
        if (!empty($row['product_name']) && preg_match('/(\d{4})/', $row['product_name'], $m)) {
            return $m[1];
        }
        if (!empty($row['registration_timestamp'])) {
            $ts = strtotime($row['registration_timestamp']);
            if ($ts) return date('Y', $ts);
        }
        if (!empty($row['created_at'])) {
            $ts = strtotime($row['created_at']);
            if ($ts) return date('Y', $ts);
        }
        return '';
    }

    private function applyCampFilters(array $groups, array $filters): array {
        return array_values(array_filter($groups, function ($group) use ($filters) {
            if ($filters['season']) {
                if (function_exists('intersoccer_roster_listing_season_filter_matches')) {
                    $row = [
                        'season' => (string) ($group['season_raw'] ?? $group['season'] ?? ''),
                        'start_date' => (string) ($group['corrected_start_date'] ?? ''),
                        'product_name' => (string) ($group['product_name'] ?? ''),
                    ];
                    if (!intersoccer_roster_listing_season_filter_matches($row, $filters['season'], 'camp')) {
                        return false;
                    }
                } elseif ($group['season'] !== $filters['season'] && $group['season_raw'] !== $filters['season']) {
                    return false;
                }
            }
            if ($filters['venue'] && $group['venue'] !== $filters['venue']) {
                return false;
            }
            if ($filters['camp_terms'] && $group['camp_terms'] !== $filters['camp_terms']) {
                return false;
            }
            if ($filters['age_group'] && $group['age_group'] !== $filters['age_group']) {
                return false;
            }
            if ($filters['city'] && $group['city'] !== $filters['city']) {
                return false;
            }
            if (!$this->groupMatchesProgramYear($group, (string) ($filters['program_year'] ?? ''))) {
                return false;
            }
            return true;
        }));
    }

    /**
     * Filter groups by all camp dimensions except one; used to derive cascading option lists.
     */
    private function filterCampGroupsExcept(array $groups, array $filters, string $omit_dimension): array {
        return array_values(array_filter($groups, function ($group) use ($filters, $omit_dimension) {
            if ($omit_dimension !== 'season' && $filters['season']) {
                if (function_exists('intersoccer_roster_listing_season_filter_matches')) {
                    $row = [
                        'season' => (string) ($group['season_raw'] ?? $group['season'] ?? ''),
                        'start_date' => (string) ($group['corrected_start_date'] ?? ''),
                        'product_name' => (string) ($group['product_name'] ?? ''),
                    ];
                    if (!intersoccer_roster_listing_season_filter_matches($row, $filters['season'], 'camp')) {
                        return false;
                    }
                } elseif ($group['season'] !== $filters['season'] && $group['season_raw'] !== $filters['season']) {
                    return false;
                }
            }
            if ($omit_dimension !== 'venue' && $filters['venue'] && $group['venue'] !== $filters['venue']) {
                return false;
            }
            if ($omit_dimension !== 'camp_terms' && $filters['camp_terms'] && $group['camp_terms'] !== $filters['camp_terms']) {
                return false;
            }
            if ($omit_dimension !== 'age_group' && $filters['age_group'] && $group['age_group'] !== $filters['age_group']) {
                return false;
            }
            if ($omit_dimension !== 'city' && $filters['city'] && $group['city'] !== $filters['city']) {
                return false;
            }
            if ($omit_dimension !== 'program_year' && !$this->groupMatchesProgramYear($group, (string) ($filters['program_year'] ?? ''))) {
                return false;
            }
            return true;
        }));
    }

    /**
     * Return cascading filter option lists for Camps: each dimension lists only values still valid given other selections.
     */
    private function getAvailableCampFilterOptions(array $all_groups, array $filters): array {
        $dimensions = [
            'seasons' => 'season',
            'venues' => 'venue',
            'camp_terms' => 'camp_terms',
            'age_groups' => 'age_group',
            'cities' => 'city',
        ];
        $result = [];
        foreach ($dimensions as $key => $field) {
            $filtered = $this->filterCampGroupsExcept($all_groups, $filters, $field);
            $values = [];
            foreach ($filtered as $group) {
                $v = $group[$field] ?? '';
                if ($v !== '' && $v !== 'N/A') {
                    $values[$v] = true;
                }
            }
            $result[$key] = array_keys($values);
            sort($result[$key], SORT_NATURAL | SORT_FLAG_CASE);
        }
        return $result;
    }

    private function groupCampsBySeason(array $groups): array {
        usort($groups, function ($a, $b) {
            return strcmp($a['camp_terms'], $b['camp_terms'])
                ?: strcmp($a['venue'], $b['venue'])
                ?: strcmp($a['age_group'], $b['age_group']);
        });

        $grouped = [];
        foreach ($groups as $group) {
            $season = $group['season'] ?: 'N/A';
            $grouped[$season][] = $group;
        }


        if (!empty($grouped)) {
            krsort($grouped, SORT_NATURAL);
        }

        return $grouped;
    }

    private function getEarliestDate(array $dates): string {
        $dates = array_filter(array_map('strtotime', $dates));
        if (empty($dates)) {
            return '';
        }
        return date('Y-m-d', min($dates));
    }

    private function getLatestDate(array $dates): string {
        $dates = array_filter(array_map('strtotime', $dates));
        if (empty($dates)) {
            return '';
        }
        return date('Y-m-d', max($dates));
    }
}


