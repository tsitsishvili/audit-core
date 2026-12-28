<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Support;

use BackedEnum;

/**
 * The HTTP logging APIs take a provider, an event type and an entity type as a plain
 * string or as a case of any backed enum. Records, and the queued jobs that carry
 * them, hold the string.
 */
final class EnumValue
{
    public static function string(BackedEnum|string $value): string
    {
        return $value instanceof BackedEnum ? (string) $value->value : $value;
    }
}
