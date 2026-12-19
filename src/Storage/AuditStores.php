<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Storage;

use Closure;
use Illuminate\Contracts\Container\Container;
use Tsitsishvili\ElasticAudit\Contracts\Storage\ActivityLogStore;
use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;
use Tsitsishvili\ElasticAudit\Contracts\Storage\MetricsStore;
use Tsitsishvili\ElasticAudit\Contracts\Storage\ProfileStore;

final class AuditStores
{
    public const HTTP = 'http_logs';

    public const ACTIVITY = 'activity_logs';

    public const METRICS = 'elastic_audit_metrics';

    /** Profiles are stored by the metrics driver, so they read the metrics driver setting. */
    public const PROFILES = 'elastic_audit_profiles';

    /** @var array<string, array<string, Closure(Container): (HttpLogStore|ActivityLogStore|MetricsStore|ProfileStore)>> */
    private array $factories = [];

    public function __construct(private readonly Container $container) {}

    /**
     * Register a store factory. Call it during the driver package's register() (for example from
     * callAfterResolving(AuditStores::class, ...)), not boot(): whether APM is available is decided
     * in core's boot(), and a store added later is not seen.
     *
     * @param  Closure(Container): (HttpLogStore|ActivityLogStore|MetricsStore|ProfileStore)  $factory
     */
    public function extend(string $subsystem, string $driver, Closure $factory): void
    {
        $this->factories[$subsystem][$driver] = $factory;
    }

    public function driver(string $subsystem): string
    {
        $key = $subsystem === self::PROFILES ? self::METRICS : $subsystem;

        return (string) ($this->container->make('config')->get("{$key}.driver") ?: 'elasticsearch');
    }

    public function has(string $subsystem, string $driver): bool
    {
        return isset($this->factories[$subsystem][$driver]);
    }

    /**
     * @return list<string>
     */
    public function drivers(string $subsystem): array
    {
        return array_keys($this->factories[$subsystem] ?? []);
    }

    public function http(): HttpLogStore
    {
        /** @var HttpLogStore */
        return $this->resolve(self::HTTP);
    }

    public function activity(): ActivityLogStore
    {
        /** @var ActivityLogStore */
        return $this->resolve(self::ACTIVITY);
    }

    public function metrics(): MetricsStore
    {
        /** @var MetricsStore */
        return $this->resolve(self::METRICS);
    }

    public function profiles(): ProfileStore
    {
        /** @var ProfileStore */
        return $this->resolve(self::PROFILES);
    }

    private function resolve(string $subsystem): HttpLogStore|ActivityLogStore|MetricsStore|ProfileStore
    {
        $driver = $this->driver($subsystem);

        if (! $this->has($subsystem, $driver)) {
            throw UnknownStoreDriver::for($subsystem, $driver);
        }

        return $this->factories[$subsystem][$driver]($this->container);
    }
}
