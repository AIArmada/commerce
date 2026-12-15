<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Signals;

use AIArmada\Commerce\Tests\Support\FreshPostgresSchema;

abstract class SignalsTransactionTestCase extends SignalsTestCase
{
    use FreshPostgresSchema;

    protected function connectionsToTransact(): array
    {
        return [];
    }
}
