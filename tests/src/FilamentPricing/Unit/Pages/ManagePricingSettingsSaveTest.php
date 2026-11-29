<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\TestCase;
use AIArmada\FilamentPricing\Pages\ManagePricingSettings;
use AIArmada\Pricing\Settings\PricingSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Spatie\LaravelSettings\Exceptions\MissingSettings;
use Spatie\LaravelSettings\SettingsRepositories\DatabaseSettingsRepository;

uses(TestCase::class);

it('hydrates data from PricingSettings on mount and fills the form', function (): void {
    $settings = Mockery::mock(PricingSettings::class);
    $settings->defaultCurrency = 'USD';
    $settings->decimalPlaces = 3;
    $settings->roundingMode = 'down';
    $settings->pricesIncludeTax = true;
    $settings->minimumOrderValue = 100;
    $settings->maximumOrderValue = 500;
    $settings->promotionalPricingEnabled = false;
    $settings->tieredPricingEnabled = true;
    $settings->customerGroupPricingEnabled = true;

    // Mount should not persist.
    $settings->shouldNotReceive('save');

    app()->instance(PricingSettings::class, $settings);

    $page = app(ManagePricingSettings::class);

    $page->mount();

    expect($page->data['defaultCurrency'])->toBe('USD');
    expect($page->data['decimalPlaces'])->toEqual(3);
    expect($page->data['pricesIncludeTax'])->toBeTrue();
});

it('persists settings from page data when saving', function (): void {
    $settings = Mockery::mock(PricingSettings::class);
    $settings->shouldReceive('save')->once();
    app()->instance(PricingSettings::class, $settings);

    $page = app(ManagePricingSettings::class);

    $page->data = [
        'defaultCurrency' => 'SGD',
        'decimalPlaces' => 2,
        'roundingMode' => 'half_up',
        'pricesIncludeTax' => false,
        'minimumOrderValue' => 123,
        'maximumOrderValue' => 456,
        'promotionalPricingEnabled' => true,
        'tieredPricingEnabled' => false,
        'customerGroupPricingEnabled' => true,
    ];

    config()->set('filament-pricing.authorization.settings_ability', 'pricing.manage-settings');
    Gate::define('pricing.manage-settings', fn (): bool => true);
    $this->actingAs(User::factory()->create());

    $page->save();

    expect($settings->defaultCurrency)->toBe('SGD');
    expect($settings->decimalPlaces)->toBe(2);
    expect($settings->roundingMode)->toBe('half_up');
    expect($settings->pricesIncludeTax)->toBeFalse();
    expect($settings->minimumOrderValue)->toBe(123);
    expect($settings->maximumOrderValue)->toBe(456);
    expect($settings->promotionalPricingEnabled)->toBeTrue();
    expect($settings->tieredPricingEnabled)->toBeFalse();
    expect($settings->customerGroupPricingEnabled)->toBeTrue();
});

it('exposes a save header action', function (): void {
    $page = app(ManagePricingSettings::class);

    $method = new ReflectionMethod(ManagePricingSettings::class, 'getHeaderActions');

    /** @var array<int, object> $actions */
    $actions = $method->invoke($page);

    expect($actions)->toHaveCount(1);
});

it('does not recreate missing settings during a read', function (): void {
    config()->set('settings.repositories.database', [
        'type' => DatabaseSettingsRepository::class,
        'model' => 'Spatie\\LaravelSettings\\Models\\SettingsProperty',
        'table' => 'settings',
        'connection' => 'testing',
    ]);
    config()->set('settings.default_repository', 'database');
    config()->set('settings.repositories', [
        'database' => [
            'type' => DatabaseSettingsRepository::class,
            'model' => 'Spatie\\LaravelSettings\\Models\\SettingsProperty',
            'table' => 'settings',
            'connection' => 'testing',
        ],
    ]);

    DB::table((string) config('settings.stores.database.table', 'settings'))
        ->where('group', 'pricing')
        ->delete();

    $page = app(ManagePricingSettings::class);

    expect(fn () => $page->mount())->toThrow(MissingSettings::class);

    expect(DB::table((string) config('settings.stores.database.table', 'settings'))
        ->where('group', 'pricing')->count())->toBe(0);
});

it('fails explicitly instead of recreating missing settings during save', function (): void {
    config()->set('settings.repositories.database', [
        'type' => DatabaseSettingsRepository::class,
        'model' => 'Spatie\\LaravelSettings\\Models\\SettingsProperty',
        'table' => 'settings',
        'connection' => 'testing',
    ]);
    config()->set('settings.default_repository', 'database');
    config()->set('settings.repositories', [
        'database' => [
            'type' => DatabaseSettingsRepository::class,
            'model' => 'Spatie\\LaravelSettings\\Models\\SettingsProperty',
            'table' => 'settings',
            'connection' => 'testing',
        ],
    ]);

    DB::table((string) config('settings.stores.database.table', 'settings'))
        ->where('group', 'pricing')
        ->delete();

    config()->set('filament-pricing.authorization.settings_ability', 'pricing.manage-settings');
    Gate::define('pricing.manage-settings', fn (): bool => true);
    $this->actingAs(User::factory()->create());

    $page = app(ManagePricingSettings::class);
    $page->data = [
        'defaultCurrency' => 'MYR',
        'decimalPlaces' => 2,
        'roundingMode' => 'half_up',
        'pricesIncludeTax' => false,
        'minimumOrderValue' => 0,
        'maximumOrderValue' => 0,
        'promotionalPricingEnabled' => true,
        'tieredPricingEnabled' => true,
        'customerGroupPricingEnabled' => false,
    ];

    expect(fn () => $page->save())->toThrow(MissingSettings::class);

    expect(DB::table((string) config('settings.stores.database.table', 'settings'))
        ->where('group', 'pricing')->count())->toBe(0);
});

it('maps validation errors to the data state path', function (): void {
    config()->set('filament-pricing.authorization.settings_ability', 'pricing.manage-settings');
    Gate::define('pricing.manage-settings', fn (): bool => true);
    $this->actingAs(User::factory()->create());

    $page = app(ManagePricingSettings::class);
    $page->data = [
        'defaultCurrency' => 'MYR',
        'decimalPlaces' => 9,
        'roundingMode' => 'half_up',
        'pricesIncludeTax' => false,
        'minimumOrderValue' => 0,
        'maximumOrderValue' => 0,
        'promotionalPricingEnabled' => true,
        'tieredPricingEnabled' => true,
        'customerGroupPricingEnabled' => false,
    ];

    try {
        $page->save();
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('data.decimalPlaces');

        return;
    }

    $this->fail('Expected a validation exception.');
});
