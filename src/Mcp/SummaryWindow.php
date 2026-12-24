<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Mcp;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The time window a summary tool counts over: always bounded, and bucketed by the hour when it is
 * short enough, by the day otherwise. Both ends are stated in the application timezone.
 *
 * @internal Used by the summary tools; not part of the package API.
 */
final readonly class SummaryWindow
{
    public const DEFAULT_HOURS = 24;

    public const HOURLY_UP_TO_HOURS = 48;

    public const MAX_DAYS = 3660;

    public const MAX_TIMELINE_DAYS = 92;

    private function __construct(
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public string $timezone,
    ) {}

    /**
     * @param  ?string  $from  ISO 8601 with an offset, as AuditTool::dateRange() returns it, or null
     * @param  ?string  $to  the same
     * @param  ?CarbonInterface  $now  defaults to Carbon::now()
     */
    public static function resolve(?string $from, ?string $to, string $timezone, ?CarbonInterface $now = null): self
    {
        $end = $to !== null ? CarbonImmutable::parse($to) : CarbonImmutable::instance($now ?? CarbonImmutable::now());

        // Subtracted in UTC, so the default window is 24 elapsed hours across a clock change too.
        $start = $from !== null ? CarbonImmutable::parse($from) : $end->utc()->subHours(self::DEFAULT_HOURS);

        return new self($start->setTimezone($timezone), $end->setTimezone($timezone), $timezone);
    }

    /** '1h' when to minus from is at most 48 hours of elapsed time, else '1d'. */
    public function interval(): string
    {
        $elapsed = $this->to->getTimestampMs() - $this->from->getTimestampMs();

        return $elapsed <= self::HOURLY_UP_TO_HOURS * 3_600_000 ? '1h' : '1d';
    }

    /** 'hour' or 'day': what the answer calls interval(). */
    public function unit(): string
    {
        return $this->interval() === '1h' ? 'hour' : 'day';
    }

    /** @return array<string, string> [argument => message]; empty when the window can be summarised. Never throws. */
    public function refusals(bool $timeline): array
    {
        if ($this->from->greaterThan($this->to)) {
            return ['from' => sprintf(
                'The window starts after it ends: from %s is after to %s. Without a to, the window ends now.',
                $this->from->toRfc3339String(true),
                $this->to->toRfc3339String(true),
            )];
        }

        if ($this->to->greaterThan($this->from->addDays(self::MAX_DAYS))) {
            return ['from' => sprintf('A summary covers at most %d days. Shorten the from/to range.', self::MAX_DAYS)];
        }

        if ($timeline && $this->to->greaterThan($this->from->addDays(self::MAX_TIMELINE_DAYS))) {
            return ['timeline' => sprintf(
                'A timeline covers at most %d days. Shorten the from/to range, or leave timeline out to get the totals.',
                self::MAX_TIMELINE_DAYS,
            )];
        }

        return [];
    }

    /** @return array{from: string, to: string, interval: string, timezone: string} what overview() is given */
    public function filters(): array
    {
        return [
            'from'     => $this->from->toRfc3339String(true),
            'to'       => $this->to->toRfc3339String(true),
            'interval' => $this->interval(),
            'timezone' => $this->timezone,
        ];
    }

    /** @return array{from: string, to: string, timezone: string} the answer's `window` */
    public function toArray(): array
    {
        return [
            'from'     => $this->from->toRfc3339String(true),
            'to'       => $this->to->toRfc3339String(true),
            'timezone' => $this->timezone,
        ];
    }
}
