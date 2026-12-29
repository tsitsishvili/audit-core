<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Testing\Contracts;

use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tsitsishvili\ElasticAudit\Contracts\Storage\MetricsStore;
use Tsitsishvili\ElasticAudit\DataTransferObjects\MetricData;
use Tsitsishvili\ElasticAudit\Records\MetricRecord;
use Tsitsishvili\ElasticAudit\Storage\MetricsOverview;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Testing\TestCase;

/**
 * The behaviour every MetricsStore driver shares. A driver's runner extends this suite, returns its store from
 * store(), and makes written or deleted records visible to reads in afterWrite().
 */
abstract class MetricsStoreContractTest extends TestCase
{
    public function test_spans_read_back_by_trace_in_time_order(): void
    {
        $traceId     = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        $transaction = LogDataFactory::metric(['traceId' => $traceId, 'timestamp' => '2026-12-16T10:00:00.000Z']);
        $first       = $this->span($traceId, 'bbbbbbbbbbbbbbb1', '2026-12-16T10:00:01.000Z');
        $second      = $this->span($traceId, 'bbbbbbbbbbbbbbb2', '2026-12-16T10:00:02.000Z');

        // Written out of order: the read, not the write, decides the order.
        $this->writeAll($second, $transaction, $first);

        $result = $this->store()->trace($traceId);

        $this->assertSame(3, $result['total']);
        $this->assertSame(
            ['2026-12-16T10:00:00.000Z', '2026-12-16T10:00:01.000Z', '2026-12-16T10:00:02.000Z'],
            array_column($result['hits'], '@timestamp'),
        );

        foreach ([$transaction, $first, $second] as $index => $data) {
            $this->assertEquals(MetricRecord::fromData($data), array_diff_key($result['hits'][$index], ['_id' => true]));
            $this->assertSame($data->eventId, $result['hits'][$index]['_id']);
        }
    }

    public function test_transactions_lists_only_transactions_newest_first_and_pages(): void
    {
        $traceId = 'cccccccccccccccccccccccccccccccc';
        $oldest  = LogDataFactory::metric(['timestamp' => '2026-12-16T10:00:00.000Z', 'spanId' => 'dddddddddddddd01']);
        $middle  = LogDataFactory::metric(['timestamp' => '2026-12-16T10:10:00.000Z', 'spanId' => 'dddddddddddddd02']);
        $newest  = LogDataFactory::metric(['timestamp' => '2026-12-16T10:20:00.000Z', 'spanId' => 'dddddddddddddd03']);

        $this->writeAll($oldest, $this->span($traceId, 'dddddddddddddd04', '2026-12-16T10:30:00.000Z'), $middle, $newest);

        $page = $this->store()->transactions([], 1, 2);

        $this->assertSame(3, $page['total']);
        $this->assertCount(2, $page['hits']);
        $this->assertSame([$newest->eventId, $middle->eventId], array_column($page['hits'], 'event_id'));

        $second = $this->store()->transactions([], 2, 2);

        $this->assertSame(3, $second['total']);
        $this->assertSame([$oldest->eventId], array_column($second['hits'], 'event_id'));
    }

    public function test_transaction_filters_narrow_the_list(): void
    {
        $traceId = str_repeat('e', 32);
        $a       = LogDataFactory::metric([
            'timestamp' => '2026-12-16T10:00:00.000Z',
            'name'      => 'GET orders.index',
        ]);
        $b = LogDataFactory::metric([
            'timestamp'  => '2026-12-16T10:10:00.000Z',
            'traceId'    => $traceId,
            'type'       => MetricData::TYPE_CONSOLE_COMMAND,
            'name'       => 'reports:Build',
            'outcome'    => MetricData::OUTCOME_FAILURE,
            'durationMs' => 900.0,
            'source'     => LogDataFactory::source(serviceName: 'billing-api'),
        ]);
        $c = LogDataFactory::metric([
            'timestamp'  => '2026-12-16T12:00:00.000Z',
            'name'       => 'POST orders.store',
            'durationMs' => 40.0,
        ]);

        $this->writeAll($a, $b, $c);

        $this->assertSame([$b->eventId], $this->ids(['type' => MetricData::TYPE_CONSOLE_COMMAND]));
        $this->assertSame([$b->eventId], $this->ids(['outcome' => MetricData::OUTCOME_FAILURE]));
        $this->assertSame([$b->eventId], $this->ids(['service' => 'billing-api']));
        $this->assertSame([$b->eventId], $this->ids(['trace_id' => $traceId]));

        // A name is matched as a fragment in any case, and no character of it is a wildcard.
        $this->assertSame([$c->eventId, $a->eventId], $this->ids(['name' => 'ORDERS']));
        $this->assertSame([], $this->ids(['name' => 'orders.%']));
        $this->assertSame([], $this->ids(['name' => 'orders_index']));
        $this->assertSame([], $this->ids(['name' => '!']));

        $this->assertSame([$b->eventId, $a->eventId], $this->ids(['min_duration' => '100']));
        $this->assertSame([$b->eventId], $this->ids([
            'from'     => '2026-12-16T10:05',
            'to'       => '2026-12-16T11:00',
            'timezone' => 'UTC',
        ]));
    }

    public function test_transactions_sort_by_a_field_and_fall_back_to_newest_first(): void
    {
        $a = LogDataFactory::metric(['timestamp' => '2026-12-16T10:00:00.000Z', 'durationMs' => 120.0]);
        $b = LogDataFactory::metric(['timestamp' => '2026-12-16T10:10:00.000Z', 'durationMs' => 900.0]);
        $c = LogDataFactory::metric(['timestamp' => '2026-12-16T12:00:00.000Z', 'durationMs' => 40.0]);

        $this->writeAll($a, $b, $c);

        $ids = fn (string $field, string $direction): array => array_column(
            $this->store()->transactions([], 1, 10, $field, $direction)['hits'],
            'event_id',
        );

        $this->assertSame([$c->eventId, $a->eventId, $b->eventId], $ids('duration_ms', 'asc'));
        $this->assertSame([$b->eventId, $a->eventId, $c->eventId], $ids('duration_ms', 'desc'));
        $this->assertSame([$c->eventId, $b->eventId, $a->eventId], $ids('unknown', 'desc'));
    }

    public function test_a_trace_stops_at_the_document_limit(): void
    {
        $traceId = str_repeat('f', 32);
        $start   = CarbonImmutable::parse('2026-12-16T10:00:00.000Z');
        $spans   = [];

        for ($i = 0; $i <= MetricsStore::TRACE_DOCUMENT_LIMIT; $i++) {
            $spans[] = $this->span($traceId, sprintf('%016x', $i + 1), $start->addMilliseconds($i)->format('Y-m-d\TH:i:s.v\Z'));
        }

        // Written newest first, so the limit cannot keep the oldest by accident of write order.
        $this->writeAll(...array_reverse($spans));

        $result = $this->store()->trace($traceId);

        $this->assertCount(MetricsStore::TRACE_DOCUMENT_LIMIT, $result['hits']);
        $this->assertSame(1001, $result['total']);
        $this->assertSame($spans[0]->eventId, $result['hits'][0]['event_id']);
    }

    public function test_functions_rank_measured_code_by_total_time(): void
    {
        $at = '2026-12-16T10:00:00.000Z';

        $this->writeAll(
            $this->functionSpan('App\Billing::charge', $at, 100.0),
            $this->functionSpan('App\Billing::charge', $at, 300.0),
            $this->functionSpan('App\Cart::total', $at, 50.0, type: MetricData::TYPE_APP_FUNCTION_PROFILED),
            $this->functionSpan('App\Cart::total', $at, 30.0),
            $this->span(str_repeat('a', 32), 'bbbbbbbbbbbbbbb1', $at),
            LogDataFactory::metric(['timestamp' => $at]),
        );

        $this->assertEquals([
            ['key' => 'App\Billing::charge', 'count' => 2, 'avg_ms' => 200.0, 'max_ms' => 300.0, 'total_ms' => 400.0, 'exact' => true],
            ['key' => 'App\Cart::total', 'count' => 2, 'avg_ms' => 40.0, 'max_ms' => 50.0, 'total_ms' => 80.0, 'exact' => false],
        ], $this->store()->functions([
            'from'     => '2026-12-16T09:00',
            'to'       => '2026-12-16T11:59',
            'timezone' => 'UTC',
        ]));
    }

    public function test_function_statistics_compare_the_window_with_the_one_before(): void
    {
        $before = ['2026-12-16T09:15:00.000Z', '2026-12-16T09:30:00.000Z', '2026-12-16T09:45:00.000Z'];
        $now    = ['2026-12-16T10:15:00.000Z', '2026-12-16T10:30:00.000Z', '2026-12-16T10:45:00.000Z'];
        $calls  = fn (string $name, array $at, float $durationMs, float $selfMs = 0.0): array => array_map(
            fn (string $timestamp): MetricData => $this->functionSpan($name, $timestamp, $durationMs, $selfMs),
            $at,
        );

        $this->writeAll(
            ...$calls('slower', $before, 100.0),
            ...$calls('slower', $now, 150.0),
            ...$calls('faster', $before, 100.0),
            ...$calls('faster', $now, 50.0),
            ...$calls('steady', $before, 100.0, 10.0),
            ...$calls('steady', $now, 100.0, 10.0),
            ...$calls('fresh', $now, 20.0),
            ...$calls('stopped', $before, 70.0),
            ...$calls('rare', $before, 100.0),
            ...$calls('rare', [$now[0]], 400.0),
        );

        $rows = $this->store()->functionStatistics([
            'from'     => '2026-12-16T10:00:00+00:00',
            'to'       => '2026-12-16T11:00:00+00:00',
            'timezone' => 'UTC',
            'interval' => '1h',
        ], sort: MetricsStore::SORT_TOTAL);

        $this->assertSame('slower', $rows[0]['key']);

        $byKey = array_column($rows, null, 'key');

        $this->assertEquals([
            'slower'  => 'regressed',
            'faster'  => 'improved',
            'steady'  => 'stable',
            'fresh'   => 'new',
            'stopped' => 'gone',
            'rare'    => 'unknown',
        ], array_column($rows, 'status', 'key'));

        $steady = $byKey['steady'];

        $this->assertSame(3, $steady['count']);
        $this->assertSame(100.0, $steady['avg_ms']);
        $this->assertEqualsWithDelta(100.0, $steady['p75_ms'], 0.5);
        $this->assertEqualsWithDelta(100.0, $steady['p95_ms'], 0.5);
        $this->assertSame(100.0, $steady['max_ms']);
        $this->assertSame(300.0, $steady['total_ms']);
        $this->assertSame(30.0, $steady['self_ms']);
        $this->assertSame(3, $steady['baseline_count']);
        $this->assertSame(100.0, $steady['baseline_avg_ms']);
        $this->assertSame(0.0, $steady['delta_ms']);
        $this->assertSame(3, array_sum(array_column($steady['trend'], 'count')));

        foreach ($steady['trend'] as $point) {
            $this->assertContains(get_debug_type($point['p75_ms']), ['null', 'float']);
        }
    }

    /**
     * @param  list<string>  $expected  the functions from first to last
     */
    #[DataProvider('everyFunctionSort')]
    public function test_function_statistics_are_sorted_before_they_are_cut_to_size(string $sort, array $expected): void
    {
        $at    = '2026-12-16T10:15:00.000Z';
        $calls = fn (string $name, int $count, float $durationMs, float $selfMs): array => array_map(
            fn (): MetricData => $this->functionSpan($name, $at, $durationMs, $selfMs),
            range(1, $count),
        );

        // Equal durations per function leave a store that approximates percentiles nothing to approximate between.
        $this->writeAll(
            ...$calls('steady', 4, 50.0, 1.0),
            ...$calls('spike', 1, 90.0, 30.0),
            ...$calls('frequent', 8, 20.0, 5.0),
        );

        $keys = fn (int $size): array => array_column($this->store()->functionStatistics([], size: $size, sort: $sort), 'key');

        $this->assertSame($expected, $keys(3));
        $this->assertSame(array_slice($expected, 0, 2), $keys(2));
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function everyFunctionSort(): array
    {
        return [
            'self'    => [MetricsStore::SORT_SELF, ['frequent', 'spike', 'steady']],      // 40, 30 and 4 ms
            'total'   => [MetricsStore::SORT_TOTAL, ['steady', 'frequent', 'spike']],     // 200, 160 and 90 ms
            'average' => [MetricsStore::SORT_AVERAGE, ['spike', 'steady', 'frequent']],   // 90, 50 and 20 ms
            'p95'     => [MetricsStore::SORT_P95, ['spike', 'steady', 'frequent']],       // 90, 50 and 20 ms
            'calls'   => [MetricsStore::SORT_CALLS, ['frequent', 'steady', 'spike']],     // 8, 4 and 1
        ];
    }

    public function test_a_function_just_outside_one_windows_top_is_neither_new_nor_gone(): void
    {
        // Both functions run in both windows, and each window's top one is the other's second.
        $this->writeAll(
            $this->functionSpan('climbed', '2026-12-16T09:30:00.000Z', 10.0),
            $this->functionSpan('dropped', '2026-12-16T09:30:00.000Z', 100.0),
            $this->functionSpan('climbed', '2026-12-16T10:30:00.000Z', 100.0),
            $this->functionSpan('dropped', '2026-12-16T10:30:00.000Z', 10.0),
        );

        $rows = $this->store()->functionStatistics([
            'from'     => '2026-12-16T10:00:00+00:00',
            'to'       => '2026-12-16T11:00:00+00:00',
            'timezone' => 'UTC',
            'interval' => '1h',
        ], size: 1, minimumCalls: 1, sort: MetricsStore::SORT_TOTAL);

        // `climbed` ran before, so it is not new; `dropped` still runs, so it is not listed as gone.
        $this->assertSame(['climbed' => 'regressed'], array_column($rows, 'status', 'key'));
        $this->assertSame(1, $rows[0]['baseline_count']);
        $this->assertSame(10.0, $rows[0]['baseline_avg_ms']);
    }

    public function test_function_statistics_of_an_open_window_have_no_comparison(): void
    {
        // Enough calls to be comparable, so a store that compares the window with itself would answer `stable`.
        $this->writeAll(
            $this->functionSpan('first', '2026-12-16T09:15:00.000Z', 100.0),
            $this->functionSpan('first', '2026-12-16T09:30:00.000Z', 100.0),
            $this->functionSpan('first', '2026-12-16T09:45:00.000Z', 100.0),
            $this->functionSpan('second', '2026-12-16T10:15:00.000Z', 200.0),
            $this->functionSpan('second', '2026-12-16T10:30:00.000Z', 200.0),
            $this->functionSpan('second', '2026-12-16T10:45:00.000Z', 200.0),
        );

        $rows = $this->store()->functionStatistics([]);

        $this->assertEqualsCanonicalizing(['first', 'second'], array_column($rows, 'key'));

        foreach ($rows as $row) {
            $this->assertSame('unknown', $row['status']);
            $this->assertSame(0, $row['baseline_count']);
            $this->assertNull($row['baseline_avg_ms']);
            $this->assertNull($row['delta_ms']);
            $this->assertNull($row['delta_pct']);
        }
    }

    #[Group('overview')]
    public function test_overview_counts(): void
    {
        $this->writeAll(
            LogDataFactory::metric(['timestamp' => '2026-12-16T10:05:00.000Z', 'type' => 'request', 'durationMs' => 100.0, 'profileId' => 'profile-1']),
            LogDataFactory::metric(['timestamp' => '2026-12-16T10:15:00.000Z', 'type' => 'request', 'durationMs' => 200.0]),
            LogDataFactory::metric(['timestamp' => '2026-12-16T10:25:00.000Z', 'type' => 'request', 'durationMs' => 300.0, 'outcome' => MetricData::OUTCOME_FAILURE]),
            LogDataFactory::metric(['timestamp' => '2026-12-16T10:35:00.000Z', 'type' => 'command', 'durationMs' => 400.0]),
        );

        $overview = $this->store()->overview([
            'from'     => '2026-12-16T09:00',
            'to'       => '2026-12-16T11:59',
            'timezone' => 'UTC',
            'interval' => '1h',
        ]);

        $this->assertSame(4, $overview->total);
        $this->assertSame(1, $overview->failures);
        $this->assertSame(1, $overview->profiled);
        $this->assertEqualsWithDelta(250.0, $overview->averageMs, 0.001);
        $this->assertSame(
            [['key' => 'request', 'count' => 3], ['key' => 'command', 'count' => 1]],
            $overview->byType,
        );

        $this->assertSame([
            '2026-12-16T09:00:00.000+00:00' => 0,
            '2026-12-16T10:00:00.000+00:00' => 4,
            '2026-12-16T11:00:00.000+00:00' => 0,
        ], $this->bucketCounts($overview));
        $this->assertSame(1, $overview->buckets[1]->failures);
        $this->assertNull($overview->buckets[0]->p95Ms);
    }

    #[Group('overview')]
    public function test_overview_lists_the_slowest_names(): void
    {
        $this->writeAll(
            LogDataFactory::metric(['name' => 'quick', 'durationMs' => 100.0]),
            LogDataFactory::metric(['name' => 'slow', 'durationMs' => 200.0]),
            LogDataFactory::metric(['name' => 'quick', 'durationMs' => 100.0]),
            LogDataFactory::metric(['name' => 'slow', 'durationMs' => 400.0]),
        );

        $this->assertEquals(
            [['key' => 'slow', 'avg_ms' => 300.0], ['key' => 'quick', 'avg_ms' => 100.0]],
            $this->store()->overview([
                'from'     => '2026-12-16T09:00',
                'to'       => '2026-12-16T11:59',
                'timezone' => 'UTC',
                'interval' => '1h',
            ])->slowest,
        );
    }

    #[Group('overview')]
    public function test_overview_percentiles_of_equal_durations(): void
    {
        $rows = [];

        for ($i = 0; $i < 5; $i++) {
            $rows[] = LogDataFactory::metric(['durationMs' => 200.0]);
        }

        $this->writeAll(...$rows);

        $overview = $this->store()->overview([
            'from'     => '2026-12-16T09:00',
            'to'       => '2026-12-16T11:59',
            'timezone' => 'UTC',
            'interval' => '1h',
        ]);

        // A store may approximate percentiles; equal durations leave it nothing to approximate between.
        $this->assertEqualsWithDelta(200.0, $overview->p50Ms, 0.5);
        $this->assertEqualsWithDelta(200.0, $overview->p95Ms, 0.5);
        $this->assertEqualsWithDelta(200.0, $overview->p99Ms, 0.5);
    }

    #[Group('overview')]
    public function test_an_empty_window_is_empty_everywhere(): void
    {
        $window = [
            'from'     => '2026-12-16T09:00',
            'to'       => '2026-12-16T11:59',
            'timezone' => 'UTC',
            'interval' => '1h',
        ];

        $overview = $this->store()->overview($window);

        $this->assertSame(0, $overview->total);
        $this->assertSame(0, $overview->failures);
        $this->assertSame(0, $overview->profiled);
        $this->assertNull($overview->averageMs);
        $this->assertNull($overview->p50Ms);
        $this->assertNull($overview->p95Ms);
        $this->assertNull($overview->p99Ms);
        $this->assertSame([], $overview->byType);
        $this->assertSame([], $overview->slowest);
        $this->assertSame([
            '2026-12-16T09:00:00.000+00:00' => 0,
            '2026-12-16T10:00:00.000+00:00' => 0,
            '2026-12-16T11:00:00.000+00:00' => 0,
        ], $this->bucketCounts($overview));

        foreach ($overview->buckets as $bucket) {
            $this->assertNull($bucket->p95Ms);
        }

        $this->assertSame([], $this->store()->functions($window));
        $this->assertSame([], $this->store()->functionStatistics($window));
        $this->assertSame(0, $this->store()->transactions($window, 1, 10)['total']);
    }

    public function test_filter_options_list_types_and_services(): void
    {
        $this->writeAll(
            LogDataFactory::metric(),
            LogDataFactory::metric(['type' => MetricData::TYPE_CONSOLE_COMMAND, 'source' => LogDataFactory::source(serviceName: 'billing-api')]),
        );

        $options = $this->store()->filterOptions();

        $this->assertEqualsCanonicalizing([MetricData::TYPE_HTTP_SERVER, MetricData::TYPE_CONSOLE_COMMAND], $options['types']);
        $this->assertEqualsCanonicalizing(['orders-api', 'billing-api'], $options['services']);
    }

    #[Group('prune')]
    public function test_prune_deletes_only_expired_records(): void
    {
        $expired = LogDataFactory::metric([
            'retentionDays' => 1,
            'timestamp'     => CarbonImmutable::now('UTC')->subDays(3)->format('Y-m-d\TH:i:s.v\Z'),
        ]);
        $fresh = LogDataFactory::metric([
            'retentionDays' => 30,
            'timestamp'     => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s.v\Z'),
        ]);

        $this->writeAll($expired, $fresh);

        $this->assertSame(1, $this->store()->prune());

        $this->afterWrite();

        $this->assertSame([$fresh->eventId], array_column($this->store()->transactions([], 1, 10)['hits'], 'event_id'));
    }

    abstract protected function store(): MetricsStore;

    /**
     * Runs after the suite writes or prunes and before it reads. Elasticsearch refreshes its index here.
     */
    protected function afterWrite(): void {}

    private function writeAll(MetricData ...$rows): void
    {
        $this->store()->writeMany($rows);
        $this->afterWrite();
    }

    private function span(string $traceId, string $spanId, string $timestamp): MetricData
    {
        return LogDataFactory::metric([
            'traceId'      => $traceId,
            'spanId'       => $spanId,
            'parentSpanId' => '00f067aa0ba902b7',
            'kind'         => MetricData::KIND_SPAN,
            'type'         => MetricData::TYPE_DB_QUERY,
            'name'         => 'select mysql',
            'timestamp'    => $timestamp,
        ]);
    }

    private function functionSpan(
        string $name,
        string $timestamp,
        float $durationMs,
        float $selfMs = 0.0,
        string $type = MetricData::TYPE_APP_FUNCTION,
    ): MetricData {
        return LogDataFactory::metric([
            'spanId'       => MetricData::randomId(8),
            'parentSpanId' => '00f067aa0ba902b7',
            'kind'         => MetricData::KIND_SPAN,
            'type'         => $type,
            'name'         => $name,
            'timestamp'    => $timestamp,
            'durationMs'   => $durationMs,
            'code'         => ['self_ms' => $selfMs],
        ]);
    }

    /**
     * @param  array<string, string>  $filters
     * @return list<string> the event ids of the matching transactions, newest first
     */
    private function ids(array $filters): array
    {
        return array_column($this->store()->transactions($filters, 1, 50)['hits'], 'event_id');
    }

    /**
     * @return array<string, int> bucket start => count, in bucket order
     */
    private function bucketCounts(MetricsOverview $overview): array
    {
        $counts = [];

        foreach ($overview->buckets as $bucket) {
            $counts[$bucket->start] = $bucket->count;
        }

        return $counts;
    }
}
