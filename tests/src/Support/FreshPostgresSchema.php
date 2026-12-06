<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Support;

trait FreshPostgresSchema
{
    /** @return array<string, mixed> */
    protected function postgresConfiguration(): array
    {
        return PostgresTestDatabase::freshConfiguration();
    }
}
