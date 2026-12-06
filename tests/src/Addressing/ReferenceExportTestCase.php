<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Addressing;

use AIArmada\Commerce\Tests\Support\FreshPostgresSchema;

abstract class ReferenceExportTestCase extends AddressingDatabaseTestCase
{
    use FreshPostgresSchema;

    protected function connectionsToTransact(): array
    {
        return [];
    }
}
