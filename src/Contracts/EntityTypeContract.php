<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Contracts;

/**
 * Marks an enum that can be registered under http_logs.enums.entity_type as the closed list of
 * entity types IncomingHttpLogMiddleware logs. The logging APIs themselves take a string or a case
 * of any backed enum, so an enum only passed to them need not implement this.
 */
interface EntityTypeContract extends \BackedEnum {}
