<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Fixtures\TaxGeography;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Tax\Actions\InstallCountryTaxAction;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Queries\ReviewCountryTaxRates;
use Illuminate\Support\Facades\DB;

it('compares installed schedules without mutating rates', function (): void {
    app(InstallCountryTaxAction::class)->execute('SG');
    $reviewer = app(ReviewCountryTaxRates::class);
    $zone = TaxZone::query()->where('code', 'SG')->firstOrFail();

    expect(collect($reviewer->execute('SG'))->pluck('status')->unique()->values()->all())->toBe(['matches']);

    $standard = TaxRate::query()->where('zone_id', $zone->id)->where('tax_class', 'standard')->firstOrFail();
    $standard->update(['rate' => 750]);
    $rows = collect($reviewer->execute('SG'));
    $row = $rows->firstWhere('tax_class', 'standard');

    expect($row['status'])->toBe('different')
        ->and($row['installed'])->toContain('7.5%')
        ->and($row['baseline'])->toContain('9%')
        ->and($standard->refresh()->requiredRate())->toBe(750);
});

it('reports missing zones and explicitly identifies zones without rates', function (): void {
    $reviewer = app(ReviewCountryTaxRates::class);
    expect($reviewer->execute('SG')[0]['status'])->toBe('missing-zone');

    app(InstallCountryTaxAction::class)->execute('US');
    expect($reviewer->execute('US', 'US-CA')[0]['status'])->toBe('no-baseline');
});

it('does not include global or sibling owner rates in a strict owner review', function (): void {
    config(['tax.features.owner.enabled' => true, 'tax.features.owner.include_global' => true]);
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $installer = app(InstallCountryTaxAction::class);
    $reviewer = app(ReviewCountryTaxRates::class);

    OwnerContext::withOwner(null, fn () => $installer->execute('SG'));
    OwnerContext::withOwner($other, fn () => $installer->execute('SG'));

    OwnerContext::withOwner($owner, function () use ($reviewer, $installer): void {
        expect($reviewer->execute('SG')[0]['status'])->toBe('missing-zone');

        $installer->execute('SG');
        expect(collect($reviewer->execute('SG'))->pluck('status')->unique()->values()->all())->toBe(['matches']);
    });
});

it('reviews through Artisan without installing a country', function (): void {
    $this->artisan('tax:install-country', ['country' => 'SG', '--review' => true])->assertSuccessful();
    expect(TaxZone::query()->where('code', 'SG')->exists())->toBeFalse();

    $this->artisan('tax:install-country', ['country' => 'SG', '--review' => true, '--default' => true])->assertFailed();
});

it('compares every scheduled window and detects disabled rates', function (): void {
    app(InstallCountryTaxAction::class)->execute('SE');
    $reviewer = app(ReviewCountryTaxRates::class);
    $zone = TaxZone::query()->where('code', 'SE')->firstOrFail();

    expect(collect($reviewer->execute('SE'))->pluck('status')->unique()->values()->all())->toBe(['matches']);

    $rate = TaxRate::query()->where('zone_id', $zone->id)->where('tax_class', 'food')->where('rate', 600)->firstOrFail();
    $rate->update(['is_active' => false]);

    $row = collect($reviewer->execute('SE'))->firstWhere('tax_class', 'food');

    expect($row['status'])->toBe('different')
        ->and($row['installed'])->toContain('inactive');
});

it('flags changed zone geography and priority rather than treating matching rates as sufficient', function (): void {
    app(InstallCountryTaxAction::class)->execute('SG');
    $zone = TaxZone::query()->where('code', 'SG')->firstOrFail();
    $zone->update(['country_id' => TaxGeography::country('MY')->id, 'priority' => 99]);

    $rows = collect(app(ReviewCountryTaxRates::class)->execute('SG'));
    $difference = $rows->firstWhere('status', 'zone-different');

    expect($difference['installed'])->toContain(TaxGeography::country('MY')->id)
        ->and($difference['baseline'])->toContain(TaxGeography::country('SG')->id)
        ->and($zone->refresh()->priority)->toBe(99);
});

it('reviews existing owned records when owner scoping is disabled', function (): void {
    config(['tax.features.owner.enabled' => true]);
    $owner = User::factory()->create();
    OwnerContext::withOwner($owner, fn () => app(InstallCountryTaxAction::class)->execute('SG'));

    config(['tax.features.owner.enabled' => false]);

    expect(collect(app(ReviewCountryTaxRates::class)->execute('SG'))->pluck('status')->unique()->values()->all())->toBe(['matches'])
        ->and(app(InstallCountryTaxAction::class)->execute('SG')->zonesCreated)->toBe(0);
});

it('does not query installed zones for an unknown preset zone code', function (): void {
    $reviewer = app(ReviewCountryTaxRates::class);
    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        expect($reviewer->execute('SG', 'UNKNOWN'))->toBeEmpty()
            ->and(DB::getQueryLog())->toBeEmpty();
    } finally {
        DB::disableQueryLog();
    }
});
