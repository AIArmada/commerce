<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Communications;

use AIArmada\Commerce\Tests\Support\FreshPostgresSchema;

abstract class FencingTransactionTestCase extends CommunicationsTestCase
{
    use FreshPostgresSchema;

    protected function connectionsToTransact(): array
    {
        return [];
    }
}
