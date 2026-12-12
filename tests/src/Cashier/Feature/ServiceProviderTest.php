<?php

declare(strict_types=1);

use AIArmada\Cashier\CashierServiceProvider;
use AIArmada\Cashier\GatewayManager;
use AIArmada\Cashier\Support\CartIntegrationRegistrar;
use AIArmada\Commerce\Tests\Cashier\CashierTestCase;
use Composer\InstalledVersions;
use Illuminate\Support\ServiceProvider;

uses(CashierTestCase::class);

describe('CashierServiceProvider', function (): void {
    it('registers shared cashier services and exposes their provider bindings', function (): void {
        $manager = app(GatewayManager::class);
        $registrar = app(CartIntegrationRegistrar::class);

        expect(app(GatewayManager::class))->toBe($manager)
            ->and(app(CartIntegrationRegistrar::class))->toBe($registrar)
            ->and((new CashierServiceProvider(app()))->provides())
            ->toContain(GatewayManager::class, CartIntegrationRegistrar::class, 'cashier');
    });

    it('makes Stripe migrations publishable and auto-loads them when unpublished', function (): void {
        $provider = $this->app->getProvider(CashierServiceProvider::class);

        expect($provider)->not()->toBeNull();

        expect(InstalledVersions::isInstalled('laravel/cashier'))->toBeTrue();

        $installPath = InstalledVersions::getInstallPath('laravel/cashier');
        expect($installPath)->not()->toBeNull();

        $migrationsPath = realpath($installPath . '/database/migrations');
        expect($migrationsPath)->not()->toBeFalse()
            ->and(is_dir($migrationsPath))->toBeTrue();

        $pathsToPublish = ServiceProvider::pathsToPublish(CashierServiceProvider::class, 'cashier-stripe-migrations');
        $migratorPaths = collect(app('migrator')->paths());

        expect($pathsToPublish)->toHaveKey($migrationsPath, database_path('migrations'));

        if (glob(database_path('migrations/*_create_customer_columns.php')) === []) {
            expect($migratorPaths->contains($migrationsPath . '/2019_05_03_000001_create_customer_columns.php'))
                ->toBeTrue();
        }
    });
});
