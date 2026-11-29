<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\CashierChip;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Cashier\CashierServiceProvider;

abstract class CashierChipWithStripeTestCase extends CashierChipTestCase
{
    protected function getPackageProviders($app): array
    {
        return [
            ...parent::getPackageProviders($app),
            CashierServiceProvider::class,
        ];
    }

    protected function defineDatabaseMigrations(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->string('name');
            $table->string('email')->unique();
            $table->string('phone')->nullable();
            $table->timestamps();
        });

        if (! Schema::hasTable('webhook_calls')) {
            (require dirname(__DIR__, 3) . '/packages/commerce-support/database/migrations/1970_01_01_000003_create_webhook_calls_table.php.stub')->up();
            (require dirname(__DIR__, 3) . '/packages/chip/database/migrations/2000_04_01_000003_add_chip_webhook_columns_to_webhook_calls_table.php')->up();
        }

        $this->loadMigrationsFrom(__DIR__ . '/../../../vendor/laravel/cashier/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/cashier-chip/database/migrations');
    }
}
