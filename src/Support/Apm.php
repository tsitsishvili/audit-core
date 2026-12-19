<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Support;

use Throwable;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;

/**
 * APM is available only when metrics are enabled and a store is registered for the metrics driver.
 * Without one there is nowhere to write, so nothing is captured and no trace is propagated.
 */
final class Apm
{
    public static function available(): bool
    {
        try {
            if (! (bool) config('elastic_audit_metrics.enabled', false)) {
                return false;
            }

            $stores = app(AuditStores::class);

            return $stores->has(AuditStores::METRICS, $stores->driver(AuditStores::METRICS));
        } catch (Throwable) {
            return false;
        }
    }
}
