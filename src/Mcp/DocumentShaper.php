<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Mcp;

use Illuminate\Support\Arr;

/**
 * Reduces stored log documents to the fields an AI client may see. Every shape is a list of
 * fields, so one that a driver or a later schema adds stays out until it is listed here. No
 * internal IDs or SQL statements, no headers or bodies unless asked, and the full URL only in
 * the detail of one HTTP entry.
 */
final class DocumentShaper
{
    public const TRUNCATED = '…[truncated]';

    /** What get_event returns of an HTTP entry: these fields and, of each object, these members. */
    private const HTTP_DETAIL = [
        '@timestamp'     => true,
        'event_id'       => true,
        'schema_version' => true,
        'request_id'     => true,
        'service'        => ['name', 'environment'],
        'execution'      => ['type', 'name', 'action'],
        'source'         => ['app', 'runtime', 'name'],
        'provider'       => true,
        'event_type'     => true,
        'direction'      => true,
        'user_id'        => true,
        'attempt'        => true,
        'success'        => true,
        'retention_days' => true,
        'trace'          => ['id', 'span_id', 'traceparent'],
        'http'           => ['method', 'url', 'host', 'path', 'status_code', 'status_class', 'latency_ms', 'timed_out'],
        'entity'         => ['type', 'id'],
        'external'       => ['id'],
        'error'          => ['class', 'message'],
    ];

    /** The headers and bodies, as stored after redaction: added only when elastic_audit_mcp.include_http_bodies is on. */
    private const HTTP_BODIES = [
        'request'  => ['headers', 'body', 'body_preview', 'body_hash', 'body_truncated'],
        'response' => ['headers', 'body', 'body_preview', 'body_hash', 'body_truncated'],
    ];

    /** @param array<string, mixed> $doc */
    public static function activity(array $doc): array
    {
        return Arr::only($doc, [
            'event_id', '@timestamp', 'actor', 'action', 'entity', 'changes', 'metadata', 'success', 'error', 'execution', 'source',
        ]) + ['trace_id' => data_get($doc, 'trace.id')];
    }

    /** @param array<string, mixed> $doc */
    public static function httpSummary(array $doc): array
    {
        return Arr::only($doc, [
            'event_id', '@timestamp', 'provider', 'event_type', 'direction', 'entity', 'external', 'success', 'error', 'execution', 'source',
        ]) + [
            'trace_id' => data_get($doc, 'trace.id'),
            'http'     => Arr::only((array) ($doc['http'] ?? []), ['method', 'host', 'path', 'status_code', 'latency_ms', 'timed_out']),
        ];
    }

    /** @param array<string, mixed> $doc */
    public static function httpDetail(array $doc, bool $withBodies): array
    {
        $listed = self::HTTP_DETAIL + ($withBodies ? self::HTTP_BODIES : []);
        $detail = [];

        // In the stored order. A field that is not listed is left out, whoever added it.
        foreach ($doc as $field => $value) {
            $members = $listed[$field] ?? null;

            if ($members !== null) {
                $detail[$field] = is_array($members) ? Arr::only(is_array($value) ? $value : [], $members) : $value;
            }
        }

        return $detail;
    }

    /** @param array<string, mixed> $row a TraceTimeline row */
    public static function span(array $row): array
    {
        return [
            'kind'        => $row['kind'] ?? null,
            'type'        => $row['type'] ?? null,
            'name'        => $row['doc']['name'] ?? null,
            'outcome'     => $row['doc']['outcome'] ?? null,
            'offset_ms'   => $row['offset_ms'] ?? null,
            'duration_ms' => $row['duration_ms'] ?? null,
            'children'    => array_map(self::span(...), $row['children'] ?? []),
        ];
    }

    public static function truncate(array $value, int $bytes = 2048): array
    {
        array_walk_recursive($value, function (mixed &$item) use ($bytes): void {
            if (is_string($item) && strlen($item) > $bytes) {
                $item = mb_strcut($item, 0, $bytes, 'UTF-8').self::TRUNCATED;
            }
        });

        return $value;
    }
}
