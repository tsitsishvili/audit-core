<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\DataTransferObjects;

use BackedEnum;
use Illuminate\Support\Str;
use Tsitsishvili\ElasticAudit\Enums\HttpDirection;
use Tsitsishvili\ElasticAudit\Support\AuditSourceResolver;
use Tsitsishvili\ElasticAudit\Support\EnumValue;
use Tsitsishvili\ElasticAudit\Support\TraceContext;

final readonly class HttpLogData
{
    public const SCHEMA_VERSION = 6;

    /**
     * Held as strings, so a queued job names none of the application's enum classes:
     * a worker can read it whichever cases its own copy of the code knows.
     */
    public string $provider;

    public string $eventType;

    public function __construct(
        public string $eventId,
        public string $timestamp,
        public string $requestId,
        BackedEnum|string $provider,
        BackedEnum|string $eventType,
        public HttpDirection $direction,
        public string $httpMethod,
        public string $httpUrl,
        public string $httpHost,
        public string $httpPath,
        public ?int $httpStatusCode,
        public ?string $httpStatusClass,
        public int $latencyMs,
        public string $entityType,
        public string $entityId,
        public ?string $externalId,
        public int|string|null $userId,
        public int $attempt,
        public bool $success,
        public ?int $retentionDays,
        public RedactedHttpPayload $request,
        public RedactedHttpPayload $response,
        public ?string $errorClass,
        public ?string $errorMessage,
        public bool $timedOut = false,
        public ?string $traceId = null,
        public ?string $spanId = null,
        public ?string $traceParent = null,
        public ?AuditSource $source = null,
    ) {
        $this->provider  = EnumValue::string($provider);
        $this->eventType = EnumValue::string($eventType);
    }

    /**
     * Jobs queued before the provider and the event type became strings carry them as
     * enum cases. A property the payload lacks stays unset, as it does without this method.
     *
     * @param  array<string, mixed>  $data
     */
    public function __unserialize(array $data): void
    {
        foreach ($data as $property => $value) {
            if (! property_exists($this, $property)) {
                continue;
            }

            if (in_array($property, ['provider', 'eventType'], true) && $value instanceof BackedEnum) {
                $value = EnumValue::string($value);
            }

            $this->{$property} = $value;
        }
    }

    public static function make(
        BackedEnum|string $provider,
        BackedEnum|string $eventType,
        HttpDirection $direction,
        string $httpMethod,
        string $httpUrl,
        int $latencyMs,
        HttpLogContext $context,
        RedactedHttpPayload $request,
        RedactedHttpPayload $response,
        ?int $httpStatusCode = null,
        bool $success = true,
        int $attempt = 1,
        ?string $errorClass = null,
        ?string $errorMessage = null,
        bool $timedOut = false,
        ?string $traceParent = null,
        ?AuditSource $source = null,
    ): self {
        $parsed = parse_url($httpUrl);
        $host   = $parsed['host'] ?? $httpUrl;
        $path   = $parsed['path'] ?? '/';
        $trace  = TraceContext::merge(
            traceId: $context->traceId,
            spanId: $context->spanId,
            traceParent: $context->traceParent ?? $traceParent,
            active: TraceContext::active(),
        );

        $statusClass = $httpStatusCode !== null
            ? (string) (intdiv($httpStatusCode, 100)).'xx'
            : null;

        return new self(
            eventId: (string) Str::ulid(),
            timestamp: now()->toIso8601ZuluString('millisecond'),
            requestId: $context->requestId,
            provider: $provider,
            eventType: $eventType,
            direction: $direction,
            httpMethod: strtoupper($httpMethod),
            httpUrl: $httpUrl,
            httpHost: $host,
            httpPath: $path,
            httpStatusCode: $httpStatusCode,
            httpStatusClass: $statusClass,
            latencyMs: $latencyMs,
            entityType: EnumValue::string($context->entityType),
            entityId: $context->entityId,
            externalId: $context->externalId,
            userId: $context->userId,
            attempt: $attempt,
            success: $success,
            retentionDays: $context->retentionDays,
            request: $request,
            response: $response,
            errorClass: $errorClass,
            errorMessage: $errorMessage,
            timedOut: $timedOut,
            traceId: $trace->traceId,
            spanId: $trace->spanId,
            traceParent: $trace->traceParent,
            source: $source ?? AuditSourceResolver::fromContainer()->resolve($context->executionOrigin),
        );
    }
}
