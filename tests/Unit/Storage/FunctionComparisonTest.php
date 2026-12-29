<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Storage;

use PHPUnit\Framework\Attributes\DataProvider;
use Tsitsishvili\ElasticAudit\Contracts\Storage\MetricsStore;
use Tsitsishvili\ElasticAudit\Storage\FunctionComparison;
use Tsitsishvili\ElasticAudit\Testing\TestCase;

class FunctionComparisonTest extends TestCase
{
    public function test_rows_label_each_function_against_the_window_before(): void
    {
        $current = [
            'slower' => self::stats(10, 120.0),
            'faster' => self::stats(10, 80.0),
            'same'   => self::stats(10, 100.0),
            'fresh'  => self::stats(10, 50.0),
            'rare'   => self::stats(2, 500.0),
        ];
        $before = [
            'slower'       => self::stats(10, 100.0),
            'faster'       => self::stats(10, 100.0),
            'same'         => self::stats(10, 105.0),
            'rare'         => self::stats(10, 100.0),
            'stopped'      => self::stats(10, 100.0),
            'stopped-rare' => self::stats(2, 100.0),
        ];
        $windows   = [];
        $aggregate = function (array $filters, int $size, string $sort, ?array $include = null) use ($current, $before, &$windows): array {
            $windows[] = [$filters['from'], $filters['to']];
            $rows      = $filters['from'] === '2026-12-16T10:00:00+00:00' ? $current : $before;

            return $include === null ? $rows : array_intersect_key($rows, array_flip($include));
        };

        $rows = FunctionComparison::rows(
            $aggregate,
            ['from' => '2026-12-16T10:00:00+00:00', 'to' => '2026-12-16T11:00:00+00:00'],
            50, 3, MetricsStore::SORT_AVERAGE,
        );

        $this->assertEquals(
            ['slower' => 'regressed', 'faster' => 'improved', 'same' => 'stable', 'fresh' => 'new', 'rare' => 'unknown', 'stopped' => 'gone'],
            array_column($rows, 'status', 'key'),
        );
        $this->assertSame('rare', $rows[0]['key']);                       // sorted by avg_ms, largest first
        $this->assertContains(['2026-12-16T09:00:00+00:00', '2026-12-16T10:00:00+00:00'], $windows);

        $byKey = array_column($rows, null, 'key');
        $this->assertSame([20.0, 20.0, 10, 100.0], [$byKey['slower']['delta_ms'], $byKey['slower']['delta_pct'], $byKey['slower']['baseline_count'], $byKey['slower']['baseline_avg_ms']]);
        $this->assertSame([0, null, null], [$byKey['fresh']['baseline_count'], $byKey['fresh']['baseline_avg_ms'], $byKey['fresh']['delta_ms']]);
        $this->assertSame([0, 0.0, []], [$byKey['stopped']['count'], $byKey['stopped']['avg_ms'], $byKey['stopped']['trend']]);
    }

    public function test_a_function_outside_one_windows_top_is_looked_up_by_name(): void
    {
        $current = ['climbed' => self::stats(10, 200.0), 'dropped' => self::stats(10, 10.0)];
        $before  = ['climbed' => self::stats(10, 100.0), 'dropped' => self::stats(10, 100.0)];
        // Each window's top holds one function only, a different one in each.
        $aggregate = function (array $filters, int $size, string $sort, ?array $include) use ($current, $before): array {
            $isCurrent = $filters['from'] === '2026-12-16T10:00:00+00:00';
            $rows      = $isCurrent ? $current : $before;

            return array_intersect_key($rows, array_flip($include ?? [$isCurrent ? 'climbed' : 'dropped']));
        };

        $rows = FunctionComparison::rows(
            $aggregate,
            ['from' => '2026-12-16T10:00:00+00:00', 'to' => '2026-12-16T11:00:00+00:00'],
            1, 3, MetricsStore::SORT_AVERAGE,
        );

        // `climbed` is not new, and `dropped` still runs, so it is not gone.
        $this->assertSame(['climbed' => 'regressed'], array_column($rows, 'status', 'key'));
    }

    public function test_an_open_window_has_no_comparison(): void
    {
        $filters   = ['from' => '2026-12-16T10:00:00+00:00'];
        $windows   = [];
        $aggregate = function (array $filters, int $size, string $sort, ?array $include) use (&$windows): array {
            $windows[] = $filters;

            return $include === [] ? [] : ['slow' => self::stats(10, 100.0), 'rare' => self::stats(1, 50.0)];
        };

        $rows = FunctionComparison::rows($aggregate, $filters, 50, 3, MetricsStore::SORT_CALLS);

        $this->assertSame(['slow' => 'unknown', 'rare' => 'unknown'], array_column($rows, 'status', 'key'));
        $this->assertSame([$filters], array_values(array_unique($windows, SORT_REGULAR)));
    }

    public function test_the_first_call_gets_the_callers_filters_and_the_only_trend_that_is_read(): void
    {
        // Neither key order nor an unknown key may change: a store recognises this call by comparing with ===.
        $filters   = ['to' => '2026-12-16T11:00', 'from' => '2026-12-16T10:00', 'service' => 'orders', 'timezone' => 'Asia/Tbilisi'];
        $calls     = [];
        $aggregate = function (array $window, int $size, string $sort, ?array $include) use (&$calls): array {
            $calls[] = [$window, $include];
            $call    = count($calls);
            // The two windows' tops are different functions, so each is looked up by name in the other window.
            $names = $include ?? [$call === 1 ? 'now' : 'before'];

            return array_fill_keys($names, ['trend' => [['at' => "call {$call}", 'p75_ms' => null, 'count' => $call]]] + self::stats(10, 100.0));
        };

        $rows = FunctionComparison::rows($aggregate, $filters, 1, 3, MetricsStore::SORT_TOTAL);

        $this->assertCount(4, $calls);
        $this->assertSame([$filters, null], $calls[0]);
        $this->assertSame([null, ['now'], ['before']], array_column(array_slice($calls, 1), 1));
        $this->assertSame(['now'], array_column($rows, 'key'));
        $this->assertSame([['at' => 'call 1', 'p75_ms' => null, 'count' => 1]], $rows[0]['trend']);
    }

    public function test_a_numeric_function_name_stays_a_string(): void
    {
        $includes  = [];
        $aggregate = function (array $filters, int $size, string $sort, ?array $include) use (&$includes): array {
            if ($include !== null) {
                $includes[] = $include;

                return [];
            }

            return [$filters['from'] === '2026-12-16T10:00:00+00:00' ? '404' : '500' => self::stats(10, 100.0)];
        };

        $rows = FunctionComparison::rows(
            $aggregate,
            ['from' => '2026-12-16T10:00:00+00:00', 'to' => '2026-12-16T11:00:00+00:00'],
            1, 3, MetricsStore::SORT_AVERAGE,
        );

        $this->assertSame([['404'], ['500']], $includes);
        $this->assertSame(['404', '500'], array_column($rows, 'key'));
        $this->assertSame(['new', 'gone'], array_column($rows, 'status'));
    }

    public function test_an_empty_list_of_names_is_not_looked_up(): void
    {
        $includes  = [];
        $aggregate = function (array $filters, int $size, string $sort, ?array $include) use (&$includes): array {
            $includes[] = $include;

            return ['same' => self::stats(10, 100.0)];
        };

        FunctionComparison::rows(
            $aggregate,
            ['from' => '2026-12-16T10:00:00+00:00', 'to' => '2026-12-16T11:00:00+00:00'],
            50, 3, MetricsStore::SORT_CALLS,
        );

        $this->assertSame([null, null], $includes);

        $includes = [];
        FunctionComparison::rows($aggregate, [], 50, 3, MetricsStore::SORT_CALLS);

        $this->assertSame([null], $includes);
    }

    /**
     * @param  array<string, string>  $filters
     * @param  array{string, string}  $before
     */
    #[DataProvider('windowsBefore')]
    public function test_the_window_before_ends_where_the_requested_one_begins(array $filters, array $before): void
    {
        $windows   = [];
        $aggregate = function (array $filters) use (&$windows): array {
            $windows[] = [$filters['from'], $filters['to']];

            return [];
        };

        $defaultZone = date_default_timezone_get();
        date_default_timezone_set('UTC');

        try {
            FunctionComparison::rows($aggregate, $filters, 50, 3, MetricsStore::SORT_CALLS);
        } finally {
            date_default_timezone_set($defaultZone);
        }

        $this->assertSame([[$filters['from'], $filters['to']], $before], $windows);
    }

    /** @return array<string, array{array<string, string>, array{string, string}}> */
    public static function windowsBefore(): array
    {
        $local  = ['from' => '2026-12-16T10:00', 'to' => '2026-12-16T11:00'];
        $offset = ['from' => '2026-12-16T10:00:00+02:00', 'to' => '2026-12-16T11:00:00+02:00'];

        return [
            'in the callers time zone' => [
                $local + ['timezone' => 'Asia/Tbilisi'],
                ['2026-12-16T09:00:00+04:00', '2026-12-16T10:00:00+04:00'],
            ],
            'in the default zone without one' => [
                $local,
                ['2026-12-16T09:00:00+00:00', '2026-12-16T10:00:00+00:00'],
            ],
            'an offset of their own wins' => [
                $offset + ['timezone' => 'Asia/Tbilisi'],
                ['2026-12-16T09:00:00+02:00', '2026-12-16T10:00:00+02:00'],
            ],
            'across the end of summer time' => [
                // 25 hours long: the clocks go back at 03:00.
                ['from' => '2026-10-25T00:00', 'to' => '2026-10-26T00:00', 'timezone' => 'Europe/Berlin'],
                ['2026-10-23T23:00:00+02:00', '2026-10-25T00:00:00+02:00'],
            ],
        ];
    }

    public function test_the_trend_interval_coarsens_long_hourly_windows(): void
    {
        $week    = ['from' => '2026-12-01T00:00:00+00:00', 'to' => '2026-12-08T00:00:00+00:00', 'interval' => '1h'];
        $quarter = ['from' => '2026-09-01T00:00:00+00:00', 'to' => '2026-12-01T00:00:00+00:00', 'interval' => '1h'];

        $this->assertSame('1h', FunctionComparison::trendInterval($week, 50));      // 169 × 50
        $this->assertSame('1d', FunctionComparison::trendInterval($quarter, 50));   // 2,185 × 50
        $this->assertSame('1d', FunctionComparison::trendInterval(['interval' => '1d'] + $week, 50));
        $this->assertSame('1d', FunctionComparison::trendInterval(['interval' => '1h'], 50)); // open window: length unknown, so the coarser interval
        $this->assertSame('1d', FunctionComparison::trendInterval(['from' => $week['from'], 'interval' => '1h'], 50));
        $this->assertSame('1d', FunctionComparison::trendInterval(['to' => 'not a date'] + $week, 50));
    }

    public function test_hourly_points_may_reach_the_limit_but_not_pass_it(): void
    {
        // 999 hours is 1,000 hourly points; times 50 functions is exactly MAX_TREND_POINTS.
        $window = ['from' => '2026-01-01T00:00:00+00:00', 'to' => '2026-02-11T15:00:00+00:00'];

        $this->assertSame('1h', FunctionComparison::trendInterval($window, 50));
        $this->assertSame('1d', FunctionComparison::trendInterval($window, 51));
        $this->assertSame('1d', FunctionComparison::trendInterval(['to' => '2026-02-11T16:00:00+00:00'] + $window, 50));
    }

    /** @return array{count: int, avg_ms: float, p75_ms: float, p95_ms: float, max_ms: float, total_ms: float, self_ms: float, exact: bool, trend: list<array{at: string, p75_ms: ?float, count: int}>} */
    private static function stats(int $count, float $avg): array
    {
        return [
            'count'    => $count, 'avg_ms' => $avg, 'p75_ms' => 0.0, 'p95_ms' => 0.0, 'max_ms' => 0.0,
            'total_ms' => 0.0, 'self_ms' => 0.0, 'exact' => true, 'trend' => [],
        ];
    }
}
