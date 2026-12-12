<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Docs;

use AIArmada\Commerce\Tests\Support\FreshPostgresSchema;

abstract class DocumentDeletionTransactionTestCase extends DocsTestCase
{
    use FreshPostgresSchema;

    protected function connectionsToTransact(): array
    {
        return [];
    }
}
