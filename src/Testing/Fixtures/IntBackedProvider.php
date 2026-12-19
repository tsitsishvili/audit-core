<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Testing\Fixtures;

use Tsitsishvili\ElasticAudit\Contracts\ProviderContract;

enum IntBackedProvider: int implements ProviderContract
{
    case Delivery = 1;
}
