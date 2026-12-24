<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature\Concerns;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Testing\TestResponse;

trait ReadsDashboardPages
{
    /**
     * Asserts the page links to $path with exactly this query string, in any order.
     *
     * @param  array<string, string>  $query
     */
    protected function assertLinksTo(TestResponse $response, string $path, array $query = []): void
    {
        $queries = [];

        foreach ($this->page($response)->query('//a[@href]') ?: [] as $link) {
            if (! $link instanceof DOMElement) {
                continue;
            }

            $parts = parse_url($link->getAttribute('href'));

            if (! is_array($parts) || ($parts['path'] ?? null) !== $path) {
                continue;
            }

            parse_str($parts['query'] ?? '', $actual);
            $queries[] = $actual;
        }

        $this->assertContainsEquals(
            $query,
            $queries,
            "No link to {$path} with the query ".json_encode($query).'. Its links carry: '.json_encode($queries),
        );
    }

    /**
     * The stat card with this label: where it links, and the value and the line under it.
     *
     * @return array{query: array<array-key, mixed>, value: string, sub: string}
     */
    protected function statCard(TestResponse $response, string $label): array
    {
        $cards = $this->page($response)->query('//a[div[1][normalize-space()="'.$label.'"]]') ?: [];
        $card  = $cards[0] ?? null;

        $this->assertInstanceOf(DOMElement::class, $card, "No stat card is labelled \"{$label}\".");

        $lines = [];

        foreach ($card->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $lines[] = trim((string) preg_replace('/\s+/', ' ', $child->textContent));
            }
        }

        parse_str((string) parse_url($card->getAttribute('href'), PHP_URL_QUERY), $query);

        return ['query' => $query, 'value' => $lines[1] ?? '', 'sub' => $lines[2] ?? ''];
    }

    private function page(TestResponse $response): DOMXPath
    {
        $document = new DOMDocument;
        // The pages carry Alpine attributes (@click, :class) that libxml reports and then reads past.
        $document->loadHTML('<?xml encoding="utf-8"?>'.$response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($document);
    }
}
