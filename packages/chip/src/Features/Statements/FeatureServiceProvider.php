<?php

declare(strict_types=1);

namespace AIArmada\Chip\Features\Statements;

use AIArmada\Chip\Features\Statements\Actions\AccountApi;
use AIArmada\Chip\Features\Statements\Api\AccountOperations;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AccountOperations::class, AccountApi::class);
    }
}
