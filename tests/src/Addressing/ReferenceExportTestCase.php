<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Addressing;

abstract class ReferenceExportTestCase extends AddressingDatabaseTestCase
{
    protected function connectionsToTransact(): array
    {
        return [];
    }
}
