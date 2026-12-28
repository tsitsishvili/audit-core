<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit;

use BackedEnum;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Tsitsishvili\ElasticAudit\DataTransferObjects\HttpLogContext;
use Tsitsishvili\ElasticAudit\Http\HttpLogClientFactory;
use Tsitsishvili\ElasticAudit\Services\HttpLogger;

class HttpLogManager
{
    public function __construct(
        private readonly HttpLogClientFactory $factory,
        private readonly HttpLogger $logger,
    ) {}

    public function make(
        BackedEnum|string $provider,
        BackedEnum|string $eventType,
        HttpLogContext $context,
    ): PendingRequest {
        return $this->factory->make($provider, $eventType, $context);
    }

    public function logIncoming(
        Request $request,
        BackedEnum|string $provider,
        BackedEnum|string $eventType,
        HttpLogContext $context,
        int $latencyMs = 0,
        int $httpStatusCode = 200,
        bool $success = true,
        ?Response $response = null,
        ?Throwable $exception = null,
    ): void {
        $this->logger->logIncoming($request, $provider, $eventType, $context, $latencyMs, $httpStatusCode, $success, $response, $exception);
    }
}
