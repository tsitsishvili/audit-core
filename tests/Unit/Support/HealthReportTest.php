<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use Tsitsishvili\ElasticAudit\Support\HealthReport;

class HealthReportTest extends TestCase
{
    public function test_a_repeated_success_is_recorded_and_printed_once(): void
    {
        $printed = [];
        $report  = new HealthReport(function (string $status, string $message) use (&$printed): void {
            $printed[] = [$status, $message];
        });

        $report->success('Metrics: queue=default.');
        $report->success('Metrics: queue=default.');

        $this->assertSame([['status' => 'ok', 'message' => 'Metrics: queue=default.']], $report->checks());
        $this->assertSame([['ok', 'Metrics: queue=default.']], $printed);
        $this->assertFalse($report->failed());
    }

    public function test_a_repeated_error_is_recorded_once_and_still_fails_the_report(): void
    {
        $report = new HealthReport;

        $report->error('Metrics: queue name is empty.');
        $report->error('Metrics: queue name is empty.');

        $this->assertSame([['status' => 'error', 'message' => 'Metrics: queue name is empty.']], $report->checks());
        $this->assertTrue($report->failed());
    }

    public function test_the_same_message_with_another_status_is_recorded(): void
    {
        $report = new HealthReport;

        $report->success('Profiles: disabled.');
        $report->info('Profiles: disabled.');

        $this->assertSame(['ok', 'info'], array_column($report->checks(), 'status'));
    }

    public function test_different_messages_are_both_recorded(): void
    {
        $report = new HealthReport;

        $report->success('Metrics: queue=default.');
        $report->success('Profiles: queue=default.');

        $this->assertSame(
            ['Metrics: queue=default.', 'Profiles: queue=default.'],
            array_column($report->checks(), 'message'),
        );
    }
}
