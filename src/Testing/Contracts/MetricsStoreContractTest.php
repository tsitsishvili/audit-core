<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Testing\Contracts;

use Carbon\CarbonImmutable;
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
