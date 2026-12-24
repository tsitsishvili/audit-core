<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Mcp\Tools;

use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Tsitsishvili\ElasticAudit\Mcp\SummaryWindow;

/**
 * Counts one log over a bounded time window instead of listing it.
 *
 * @internal Base class of the summary tools; not part of the package API.
 */
abstract class SummaryTool extends AuditTool
{
    final public function schema(JsonSchema $schema): array
    {
        return $this->filterSchema($schema) + [
            'timeline' => $schema->boolean()->description('Pass true to add counts over time: per hour for a window of up to 48 hours, per day beyond. Needs a window of at most 92 days.'),
        ];
    }

    final protected function rules(): array
    {
        return $this->filterRules() + ['timeline' => 'nullable|boolean'];
    }

    final protected function refusals(array $arguments): array
    {
        // The `date` rule accepts dates past the year 9999, which cannot be read back once formatted.
        try {
            $window = $this->window($arguments);
        } catch (InvalidFormatException) {
            return ['from' => 'The from/to range cannot be read. Use dates between the years 1 and 9999.'];
        }

        return $window->refusals($this->wantsTimeline($arguments));
    }

    final protected function answer(array $arguments, array $allowed): array
    {
        $window = $this->window($arguments);

        [$summary, $buckets] = $this->summarise($this->storeFilters($arguments) + $window->filters());

        $result = ['window' => $window->toArray()] + $summary;

        if ($this->wantsTimeline($arguments)) {
            $result['timeline'] = ['interval' => $window->unit(), 'buckets' => $buckets];
        }

        // Counts are not documents, so the audit record's result_count stays 0.
        return ['result' => $result, 'count' => 0, 'hidden' => []];
    }

    /** @return array<string, mixed> the tool's filter arguments, from and to included */
    abstract protected function filterSchema(JsonSchema $schema): array;

    /** @return array<string, mixed> the rules of the tool's filters, from and to included */
    abstract protected function filterRules(): array;

    /**
     * @param  array<string, mixed>  $arguments  validated arguments
     * @return array<string, mixed> the store filters, without the window
     */
    abstract protected function storeFilters(array $arguments): array;

    /**
     * @param  array<string, mixed>  $filters  storeFilters() + SummaryWindow::filters()
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>} the summary, then one row per bucket
     */
    abstract protected function summarise(array $filters): array;

    /** A latency in milliseconds to one decimal place; null stays null. */
    protected static function ms(?float $value): ?float
    {
        return $value === null ? null : round($value, 1);
    }

    /** @param  array<string, mixed>  $arguments  validated arguments */
    private function window(array $arguments): SummaryWindow
    {
        $range = $this->dateRange($arguments);

        return SummaryWindow::resolve($range['from'] ?? null, $range['to'] ?? null, (string) (config('app.timezone') ?: 'UTC'));
    }

    /** @param  array<string, mixed>  $arguments  validated arguments */
    private function wantsTimeline(array $arguments): bool
    {
        return filter_var($arguments['timeline'] ?? false, FILTER_VALIDATE_BOOL);
    }
}
