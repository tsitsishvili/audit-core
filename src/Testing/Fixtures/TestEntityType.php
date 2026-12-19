<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Testing\Fixtures;

use Tsitsishvili\ElasticAudit\Contracts\EntityTypeContract;

enum TestEntityType: string implements EntityTypeContract
{
    case Order = 'order';
    case None  = 'none';
}
