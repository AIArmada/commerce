<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentSignals\FilamentSignalsTestCase;
use AIArmada\FilamentSignals\FilamentSignalsPlugin;
use AIArmada\FilamentSignals\FilamentSignalsServiceProvider;
use Illuminate\Support\Facades\Route;
use Mockery\MockInterface;
use Spatie\LaravelPackageTools\Package;

uses(FilamentSignalsTestCase::class);

afterEach(function (): void {
    Mockery::close();
});

it('configures the package name and config file', function (): void {
    /** @var Package&MockInterface $package */
    $package = Mockery::mock(Package::class);
    $package->shouldReceive('name')->once()->with('filament-signals')->andReturnSelf();
    $package->shouldReceive('hasConfigFile')->once()->withNoArgs()->andReturnSelf();
    $package->shouldReceive('hasViews')->once()->withNoArgs()->andReturnSelf();

    $provider = new FilamentSignalsServiceProvider(app());
    $provider->configurePackage($package);
});

it('does not register a global heatmap snapshot route', function (): void {
    app()->register(FilamentSignalsServiceProvider::class);

    expect(Route::getRoutes()->getByName('filament-signals.heatmap-snapshot'))->toBeNull()
        ->and(Route::getRoutes()->getByName('filament.signals-test.filament-signals.heatmap-snapshot'))->toBeNull()
        ->and(file_exists(__DIR__ . '/../../../../packages/filament-signals/routes/web.php'))->toBeFalse();
});

it('registers the filament signals plugin singleton', function (): void {
    app()->register(FilamentSignalsServiceProvider::class);

    expect(app()->bound(FilamentSignalsPlugin::class))->toBeTrue()
        ->and(app(FilamentSignalsPlugin::class))->toBeInstanceOf(FilamentSignalsPlugin::class)
        ->and(app(FilamentSignalsPlugin::class))->toBe(app(FilamentSignalsPlugin::class));
});
