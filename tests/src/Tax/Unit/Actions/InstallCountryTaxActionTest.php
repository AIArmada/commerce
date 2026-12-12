<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\Tax\Actions\InstallCountryTaxAction;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Queries\ResolvePresetGeography;
use AIArmada\Tax\Services\TaxCalculator;
use AIArmada\Tax\Services\ZoneResolver\TaxZoneResolverInterface;
use Illuminate\Support\Facades\DB;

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
    config(['tax.owner.enabled' => true, 'tax.owner.include_global' => true]);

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

it('replaces only the active owner default when installing a new primary zone', function (): void {
    config(['tax.owner.enabled' => true, 'tax.owner.include_global' => true]);
    $owner = User::factory()->create();
    $installer = app(InstallCountryTaxAction::class);
    OwnerContext::withOwner(null, fn () => $installer->execute('MY', setAsDefault: true));

    OwnerContext::withOwner($owner, function () use ($installer): void {
        $installer->execute('MY', setAsDefault: true);
        $installer->execute('SG', setAsDefault: true);

        expect(TaxZone::query()->forOwner()->where('is_default', true)->pluck('code')->all())->toBe(['SG'])
            ->and(app(TaxCalculator::class)->calculateTax(10900)->taxAmount)->toBe(900);
    });

    expect(OwnerContext::withOwner(null, fn () => TaxZone::query()->forOwner(null)->where('is_default', true)->pluck('code')->all()))->toBe(['MY']);
});

it('requires explicit scope for CLI installation with owner scoping enabled', function (): void {
    config(['tax.owner.enabled' => true]);
    $owner = User::factory()->create();
    OwnerContext::flushState();
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver(null));

    expect(OwnerContext::resolve())->toBeNull()
        ->and(OwnerContext::isExplicitGlobal())->toBeFalse();

    $this->artisan('tax:install-country', ['country' => 'SG'])->assertFailed();
    $this->artisan('tax:install-country', ['country' => 'SG', '--owner-type' => $owner->getMorphClass()])->assertFailed();
    $this->artisan('tax:install-country', ['country' => 'SG', '--global' => true, '--owner-type' => $owner->getMorphClass(), '--owner-id' => (string) $owner->getKey()])->assertFailed();
    expect(TaxZone::query()->withoutOwnerScope()->count())->toBe(0);

    $this->artisan('tax:install-country', ['country' => 'SG', '--owner-type' => $owner->getMorphClass(), '--owner-id' => (string) $owner->getKey()])->assertSuccessful();
    $this->artisan('tax:install-country', ['country' => 'SG', '--global' => true])->assertSuccessful();
    expect(OwnerContext::resolve())->toBeNull()
        ->and(OwnerContext::isExplicitGlobal())->toBeFalse();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));
    $this->artisan('tax:install-country', ['country' => 'GB'])->assertSuccessful();
    expect(TaxZone::query()->withoutOwnerScope()->where('owner_id', $owner->getKey())->where('code', 'GB')->count())->toBe(1);

    expect(TaxZone::query()->withoutOwnerScope()->where('owner_id', $owner->getKey())->where('code', 'SG')->count())->toBe(1)
        ->and(TaxZone::query()->withoutOwnerScope()->whereNull('owner_id')->where('code', 'SG')->count())->toBe(1);
});

it('installs each new international preset idempotently', function (string $country): void {
    $installer = app(InstallCountryTaxAction::class);
    $first = $installer->execute($country);
    $second = $installer->execute($country);

    expect($first->zonesCreated)->toBe(1)
        ->and($first->ratesCreated)->toBeGreaterThan(0)
        ->and($second->zonesCreated)->toBe(0)
        ->and($second->ratesCreated)->toBe(0);
})->with(['KR', 'TW', 'KH', 'LA', 'AE', 'SA', 'BH', 'OM', 'CH', 'NO', 'ZA', 'MX', 'CL', 'CO', 'PE', 'UY', 'AR']);

it('batch resolves national and regional preset references without country or state N plus one queries', function (): void {
    $definitions = [
        'US' => ['country_code' => 'US'],
        'US-CA' => ['country_code' => 'US', 'state_code' => 'CA'],
        'US-TX' => ['country_code' => 'US', 'state_code' => 'TX'],
    ];

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $coverage = app(ResolvePresetGeography::class)->executeMany($definitions);
        expect(count(DB::getQueryLog()))->toBe(2)
            ->and($coverage['US']['state_id'])->toBeNull()
            ->and($coverage['US-CA']['state_id'])->not->toBeNull()
            ->and($coverage['US-TX']['state_id'])->not->toBe($coverage['US-CA']['state_id']);
    } finally {
        DB::disableQueryLog();
    }
});

it('does not require custom zone resolvers to implement cache invalidation', function (): void {
    $resolver = new class implements TaxZoneResolverInterface
    {
        public function resolve(?string $zoneId, array $context): ?TaxZone
        {
            return null;
        }
    };

    app()->instance(TaxZoneResolverInterface::class, $resolver);

    $installer = app(InstallCountryTaxAction::class);
    $result = $installer->execute('SG');
    $zone = TaxZone::query()->where('code', 'SG')->firstOrFail();
    $repeat = $installer->execute('SG');

    expect($result->zonesCreated)->toBe(1)
        ->and($result->ratesCreated)->toBeGreaterThan(0)
        ->and(TaxRate::query()->where('zone_id', $zone->id)->where('tax_class', 'standard')->exists())->toBeTrue()
        ->and($repeat->zonesCreated)->toBe(0)
        ->and($repeat->ratesCreated)->toBe(0)
        ->and(app(TaxZoneResolverInterface::class))->toBe($resolver);
});
