<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Storage;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use Tsitsishvili\ElasticAudit\Contracts\Storage\MetricsStore;

/**
 * The part of MetricsStore::functionStatistics() that does not depend on where
 * metrics are kept: each function's figures for a window, compared against the
 * window of the same length immediately before it. A store only says how one
 * window is aggregated.
 *
 * @phpstan-type FunctionFigures array{count: int, avg_ms: float, p75_ms: float, p95_ms: float, max_ms: float, total_ms: float, self_ms: float, exact: bool, trend: list<array{at: string, p75_ms: ?float, count: int}>}
 */
final class FunctionComparison
{
    /** Every function row carries its own trend, so this caps functions times hourly points. */
    public const MAX_TREND_POINTS = 50_000;

    /**
     * $aggregate returns one window's figures keyed by function name: the top $size by $sort, or exactly the
     * names in $include, which is never an empty list.
     *
     * Two promises let a store build trends only where they are used. The first call is the one for the requested
     * window's top functions: it gets $filters exactly as given here (`===`), and a null $include. `trend` is read
     * from what that call returns and from no other, so every other call may return an empty one.
     *
     * @param  Closure(array<string, string> $filters, int $size, string $sort, ?list<string> $include): array<string, FunctionFigures>  $aggregate
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>> the rows MetricsStore::functionStatistics() documents
     */
    public static function rows(Closure $aggregate, array $filters, int $size, int $minimumCalls, string $sort): array
    {
        // An open-ended window has no preceding window; comparing it against itself would call everything stable.
        $bounded   = self::windowSeconds($filters) !== null;
        $preceding = self::precedingWindow($filters);
        $current   = $aggregate($filters, $size, $sort, null);
        $baseline  = $bounded ? $aggregate($preceding, $size, $sort, null) : [];
        $rows      = [];

        // Each window is cut to its own top N, so a function just outside one
        // cut has not appeared or vanished. Look those up in the other window
        // by name before calling them new or gone.
        $lookUp = static fn (array $window, array $missing): array => $missing === []
            ? []
            // PHP turns a numeric name into an integer when it is an array key.
            : $aggregate($window, $size, $sort, array_map(strval(...), array_keys($missing)));

        $baseline += $bounded ? $lookUp($preceding, array_diff_key($current, $baseline)) : [];
        $stillRunning = $lookUp($filters, array_diff_key($baseline, $current));

        foreach ($current as $name => $stats) {
            $before = $baseline[$name] ?? null;

            // A handful of calls on either side is noise, not a trend.
            $comparable = $before !== null
                && $before['count'] >= $minimumCalls
                && $stats['count'] >= $minimumCalls
                && $before['avg_ms'] > 0;

            $deltaMs  = $comparable ? $stats['avg_ms'] - $before['avg_ms'] : null;
            $deltaPct = $comparable ? ($deltaMs / $before['avg_ms']) * 100 : null;

            $rows[] = [
                'key'             => (string) $name,
                'count'           => $stats['count'],
                'avg_ms'          => $stats['avg_ms'],
                'p75_ms'          => $stats['p75_ms'],
                'p95_ms'          => $stats['p95_ms'],
                'max_ms'          => $stats['max_ms'],
                'total_ms'        => $stats['total_ms'],
                'self_ms'         => $stats['self_ms'],
                'trend'           => $stats['trend'],
                'exact'           => $stats['exact'],
                'baseline_count'  => $before['count'] ?? 0,
                'baseline_avg_ms' => $before['avg_ms'] ?? null,
                'delta_ms'        => $deltaMs,
                'delta_pct'       => $deltaPct,
                'status'          => match (true) {
                    ! $bounded         => 'unknown',
                    $before === null   => 'new',
                    ! $comparable      => 'unknown',
                    $deltaPct >= 10.0  => 'regressed',
                    $deltaPct <= -10.0 => 'improved',
                    default            => 'stable',
                },
            ];
        }

        // Functions that ran before and have since stopped appearing.
        foreach ($baseline as $name => $before) {
            if (isset($current[$name]) || isset($stillRunning[$name]) || $before['count'] < $minimumCalls) {
                continue;
            }

            $rows[] = [
                'key'             => (string) $name,
                'count'           => 0,
                'avg_ms'          => 0.0,
                'p75_ms'          => 0.0,
                'p95_ms'          => 0.0,
                'max_ms'          => 0.0,
                'total_ms'        => 0.0,
                'self_ms'         => 0.0,
                'trend'           => [],
                'exact'           => $before['exact'],
                'baseline_count'  => $before['count'],
                'baseline_avg_ms' => $before['avg_ms'],
                'delta_ms'        => null,
                'delta_pct'       => null,
                'status'          => 'gone',
            ];
        }

        $key = match ($sort) {
            MetricsStore::SORT_TOTAL   => 'total_ms',
            MetricsStore::SORT_AVERAGE => 'avg_ms',
            MetricsStore::SORT_P95     => 'p95_ms',
            MetricsStore::SORT_CALLS   => 'count',
            default                    => 'self_ms',
        };

        usort($rows, static fn (array $a, array $b): int => $b[$key] <=> $a[$key]);

        return $rows;
    }

    /**
     * `1d` when the filters ask for it, when the window is open (its length is unknown), or when hourly points for $functions functions would pass MAX_TREND_POINTS; else `1h`.
     *
     * @param  array<string, string>  $filters
     */
    public static function trendInterval(array $filters, int $functions): string
    {
        if (($filters['interval'] ?? '1h') === '1d') {
            return '1d';
        }

        $length = self::windowSeconds($filters);

        return $length !== null && (intdiv($length, 3600) + 1) * max(1, $functions) <= self::MAX_TREND_POINTS
            ? '1h'
            : '1d';
    }

    /**
     * The window of equal length immediately before the filtered one.
     *
     * @param  array<string, string>  $filters
     * @return array<string, string>
     */
    private static function precedingWindow(array $filters): array
    {
        $length = self::windowSeconds($filters);

        if ($length === null) {
            return $filters;
        }

        $from = self::instant($filters, 'from');

        return [
            ...$filters,
            'from' => $from->modify("-{$length} seconds")->format(DATE_ATOM),
            'to'   => $from->format(DATE_ATOM),
        ];
    }

    /**
     * Null unless both ends are readable and in order.
     *
     * @param  array<string, string>  $filters
     */
    private static function windowSeconds(array $filters): ?int
    {
        if (! isset($filters['from'], $filters['to'])) {
            return null;
        }

        try {
            $length = self::instant($filters, 'to')->getTimestamp() - self::instant($filters, 'from')->getTimestamp();
        } catch (Exception) {
            return null;
        }

        return $length > 0 ? $length : null;
    }

    /**
     * One end of the window. Without an offset of its own it is in the filters' time zone, as the stores read it, else
     * in PHP's default one.
     *
     * @param  array<string, string>  $filters
     *
     * @throws Exception when it, or the time zone, is not readable
     */
    private static function instant(array $filters, string $end): DateTimeImmutable
    {
        $timezone = $filters['timezone'] ?? '';

        return new DateTimeImmutable($filters[$end], $timezone === '' ? null : new DateTimeZone($timezone));
    }
}
