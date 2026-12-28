<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Support;

use Throwable;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;

/**
 * APM is available only when metrics are enabled and a store is registered for the metrics driver.
 * Without one there is nowhere to write, so nothing is captured and no trace is propagated.
 *
 * Decided in core's boot(), so a driver must register its store during register()
 * (see AuditStores::extend()).
 */
final class Apm
{
    public static function available(): bool
    {
        try {
            if (! (bool) app('config')->get('elastic_audit_metrics.enabled', false)) {
                return false;
            }

            $stores = app(AuditStores::class);

            return $stores->has(AuditStores::METRICS, $stores->driver(AuditStores::METRICS));
        } catch (Throwable) {
            return false;
        }
    }
}
