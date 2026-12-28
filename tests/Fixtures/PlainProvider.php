<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Fixtures;

/** An application's own backed enum, which implements none of the package contracts. */
enum PlainProvider: string
{
    case Courier = 'courier';
}
