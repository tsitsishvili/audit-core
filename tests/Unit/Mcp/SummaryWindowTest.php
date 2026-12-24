<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Mcp;

use Carbon\CarbonImmutable;
use Tsitsishvili\ElasticAudit\Mcp\SummaryWindow;
use Tsitsishvili\ElasticAudit\Testing\TestCase;

class SummaryWindowTest extends TestCase
{
    public function test_no_dates_is_the_last_24_hours(): void
    {
        $w = $this->window(null, null);

        $this->assertSame([
            'from'     => '2026-12-23T12:00:00.000+04:00',
            'to'       => '2026-12-24T12:00:00.000+04:00',
            'interval' => '1h',
            'timezone' => 'Asia/Tbilisi',
        ], $w->filters());
        $this->assertSame([
            'from'     => '2026-12-23T12:00:00.000+04:00',
            'to'       => '2026-12-24T12:00:00.000+04:00',
            'timezone' => 'Asia/Tbilisi',
        ], $w->toArray());
        $this->assertSame('hour', $w->unit());
        $this->assertSame([], $w->refusals(true));
    }

    public function test_only_from_ends_now(): void
    {
        $w = $this->window('2026-12-20T00:00:00.000+04:00', null);

        $this->assertSame('2026-12-24T12:00:00.000+04:00', $w->filters()['to']);
        $this->assertSame('1d', $w->interval());
        $this->assertSame('day', $w->unit());
    }

    public function test_only_to_starts_24_hours_before_it(): void
    {
        $w = $this->window(null, '2026-12-20T23:59:59.999+04:00');

        $this->assertSame('2026-12-19T23:59:59.999+04:00', $w->filters()['from']);
        $this->assertSame('1h', $w->interval());
    }

    public function test_48_hours_is_hourly_and_49_is_daily(): void
    {
        $this->assertSame('1h', $this->window('2026-12-22T12:00:00.000+04:00', null)->interval());
        $this->assertSame('1d', $this->window('2026-12-22T11:00:00.000+04:00', null)->interval());
    }

    public function test_a_to_later_than_now_is_kept(): void
    {
        $w = $this->window('2026-12-24T00:00:00.000+04:00', '2026-12-24T23:59:59.999+04:00');

        $this->assertSame([], $w->refusals(true));
        $this->assertSame('2026-12-24T23:59:59.999+04:00', $w->filters()['to']);
    }

    public function test_a_from_after_to_is_refused(): void
    {
        $refusals = $this->window('2026-12-25T00:00:00.000+04:00', null)->refusals(false);

        $this->assertSame(
            ['from' => 'The window starts after it ends: from 2026-12-25T00:00:00.000+04:00 is after to 2026-12-24T12:00:00.000+04:00. Without a to, the window ends now.'],
            $refusals,
        );
    }

    public function test_a_window_over_3660_days_is_refused(): void
    {
        $to  = '2026-12-24T00:00:00.000+04:00';
        $end = CarbonImmutable::parse($to)->setTimezone('Asia/Tbilisi');

        $this->assertSame([], $this->window($end->subDays(3660)->toRfc3339String(true), $to)->refusals(false));

        $refusals = $this->window($end->subDays(3661)->toRfc3339String(true), $to)->refusals(false);

        $this->assertSame(['from'], array_keys($refusals));
        $this->assertStringContainsString('at most 3660 days', $refusals['from']);
    }

    public function test_a_timeline_over_92_days_is_refused(): void
    {
        $to = '2026-12-24T00:00:00.000+04:00';

        $this->assertSame([], $this->window('2026-09-23T00:00:00.000+04:00', $to)->refusals(true));

        $longer   = $this->window('2026-09-22T00:00:00.000+04:00', $to);
        $refusals = $longer->refusals(true);

        $this->assertSame(['timeline'], array_keys($refusals));
        $this->assertStringContainsString('at most 92 days', $refusals['timeline']);
        $this->assertSame([], $longer->refusals(false));
    }

    public function test_days_are_calendar_days_across_a_clock_change(): void
    {
        $w = $this->window('2026-08-01T00:00:00.000+02:00', '2026-10-31T23:59:59.999+01:00', 'Europe/Berlin');

        $this->assertSame([], $w->refusals(true));
    }

    public function test_instants_are_compared_and_stated_in_the_application_timezone(): void
    {
        $w = $this->window('2026-12-02T08:00:00.000+04:00', '2026-12-02T05:00:00.000+00:00');

        $this->assertSame([], $w->refusals(true));
        $this->assertSame('2026-12-02T09:00:00.000+04:00', $w->filters()['to']);
    }

    private function window(?string $from, ?string $to, string $timezone = 'Asia/Tbilisi'): SummaryWindow
    {
        return SummaryWindow::resolve($from, $to, $timezone, CarbonImmutable::parse('2026-12-24T12:00:00+04:00'));
    }
}
