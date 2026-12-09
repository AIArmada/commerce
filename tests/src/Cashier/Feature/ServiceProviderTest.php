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

        $migrationsPath = InstalledVersions::getInstallPath('laravel/cashier') . '/database/migrations';
        $isInstalled = class_exists(InstalledVersions::class)
            && InstalledVersions::isInstalled('laravel/cashier');

        $this->assertTrue($isInstalled && is_dir($migrationsPath), 'laravel/cashier must be installed with its migrations directory available.');

        $pathsToPublish = ServiceProvider::pathsToPublish(CashierServiceProvider::class, 'cashier-stripe-migrations');
        $migratorPaths = collect(app('migrator')->paths());

        expect($pathsToPublish)->toBeArray()->not()->toBeEmpty();

        if (glob(database_path('migrations/*_create_customer_columns.php')) === []) {
            $expectedMigration = realpath($migrationsPath . '/2019_05_03_000001_create_customer_columns.php');
            $loadedMigrations = $migratorPaths->map(static fn (string $path): string => realpath($path) ?: $path)->all();

            expect($expectedMigration !== false && in_array($expectedMigration, $loadedMigrations, true))
                ->toBeTrue();
        }
    });
});
