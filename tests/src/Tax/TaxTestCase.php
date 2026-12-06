<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Tax;

use AIArmada\Commerce\Tests\Fixtures\TaxGeography;
use AIArmada\Commerce\Tests\PackageDatabaseTestCase;
use AIArmada\Tax\TaxServiceProvider;
use Spatie\LaravelSettings\SettingsRepositories\DatabaseSettingsRepository;

abstract class TaxTestCase extends PackageDatabaseTestCase
{
    protected const array PACKAGES = ['addressing', 'tax'];

    protected function setUp(): void
    {
        parent::setUp();

        TaxGeography::seed();
    }

    protected function getPackageProviders($app): array
    {
        return array_merge(parent::getPackageProviders($app), [
            TaxServiceProvider::class,
        ]);
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('tax.features.enabled', true);
        $app['config']->set('tax.defaults.prices_include_tax', false);
        $app['config']->set('tax.defaults.round_per_rate', true);
        $app['config']->set('tax.defaults.calculate_tax_on_shipping', true);
        $app['config']->set('tax.features.zone_resolution.use_customer_address', true);
        $app['config']->set('tax.features.zone_resolution.address_priority', 'shipping');
        $app['config']->set('tax.features.zone_resolution.unknown_zone_behavior', 'zero');
        $app['config']->set('tax.features.exemptions.enabled', true);
        $app['config']->set('tax.owner.enabled', false);
        $app['config']->set('tax.owner.auto_assign_on_create', true);

        $app['config']->set('tax.database.tables.tax_zones', 'tax_zones');
        $app['config']->set('tax.database.tables.tax_classes', 'tax_classes');
        $app['config']->set('tax.database.tables.tax_rates', 'tax_rates');
        $app['config']->set('tax.database.tables.tax_exemptions', 'tax_exemptions');

        $app['config']->set('settings.default_repository', 'database');
        $app['config']->set('settings.repositories', [
            'database' => [
                'type' => DatabaseSettingsRepository::class,
                'model' => 'Spatie\\LaravelSettings\\Models\\SettingsProperty',
                'table' => 'settings',
                'connection' => 'testing',
            ],
        ]);
    }
}
