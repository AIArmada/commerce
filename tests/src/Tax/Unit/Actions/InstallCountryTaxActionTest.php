<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Tax\Actions\InstallCountryTaxAction;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Services\TaxCalculator;

it('installs starter presets without replacing merchant edits', function (): void {
    $installer = app(InstallCountryTaxAction::class);

    foreach (['MY', 'SG', 'GB', 'CA'] as $country) {
        $first = $installer->execute($country);
        $second = $installer->execute($country);

        expect($first->zonesCreated)->toBeGreaterThan(0)
            ->and($first->ratesCreated)->toBeGreaterThan(0)
            ->and($second->classesCreated)->toBe(0)
            ->and($second->zonesCreated)->toBe(0)
            ->and($second->ratesCreated)->toBe(0);
    }

    $zone = TaxZone::query()->where('code', 'SG')->firstOrFail();
    $rate = TaxRate::query()->where('zone_id', $zone->id)->where('tax_class', 'standard')->firstOrFail();
    $rate->update(['rate' => 750]);

    $installer->execute('SG');

    expect($rate->refresh()->rate)->toBe(750);
});

it('isolates preset installation to the active owner even with global reads enabled', function (): void {
    config(['tax.features.owner.enabled' => true, 'tax.features.owner.include_global' => true]);

    $owner = User::query()->create([
        'name' => 'Tax owner',
        'email' => 'country-tax-owner@example.com',
        'password' => 'secret',
    ]);

    $installer = app(InstallCountryTaxAction::class);
    OwnerContext::withOwner(null, fn () => $installer->execute('SG', setAsDefault: true));

    OwnerContext::withOwner($owner, function () use ($installer): void {
        expect($installer->execute('SG', setAsDefault: true)->zonesCreated)->toBe(1)
            ->and($installer->execute('SG')->zonesCreated)->toBe(0)
            ->and(TaxZone::query()->forOwner()->where('code', 'SG')->count())->toBe(1);

        $zone = TaxZone::query()->forOwner()->where('code', 'SG')->firstOrFail();
        $calculator = app(TaxCalculator::class);

        expect($calculator->calculateTax(10000, context: ['address' => ['country' => 'SG']])->zoneId)->toBe($zone->id)
            ->and($calculator->calculateTax(10000)->zoneId)->toBe($zone->id);
    });

    expect(TaxZone::query()->withoutOwnerScope()->where('code', 'SG')->count())->toBe(2);
});

it('lists and installs countries using Artisan', function (): void {
    $this->artisan('tax:install-country', ['--list' => true])->assertSuccessful();
    $this->artisan('tax:install-country', ['country' => 'SG'])->assertSuccessful();

    expect(TaxZone::query()->where('code', 'SG')->exists())->toBeTrue();
});
