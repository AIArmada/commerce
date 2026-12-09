<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentTax\Resources\TaxExemptionResource;
use AIArmada\FilamentTax\Widgets\ExpiringExemptionsWidget;
use AIArmada\Tax\Models\TaxClass;
use AIArmada\Tax\Models\TaxExemption;
use Illuminate\Support\Facades\DB;

uses(FilamentTestCase::class);

it('uses the same expiring exemption scope for the widget and cached navigation badge', function (): void {
    config()->set('tax.owner.enabled', false);
    config()->set('tax.features.exemptions.entities.' . TaxClass::class, ['label' => 'Tax class']);

    TaxExemption::query()->delete();
    TaxClass::query()->delete();

    $class = TaxClass::create([
        'name' => 'Standard',
        'slug' => 'standard',
        'is_active' => true,
    ]);

    $expiringSoon = TaxExemption::create([
        'exemptable_type' => TaxClass::class,
        'exemptable_id' => $class->id,
        'reason' => 'Soon',
        'status' => 'approved',
        'expires_at' => now()->addDays(10),
    ]);

    TaxExemption::create([
        'exemptable_type' => TaxClass::class,
        'exemptable_id' => $class->id,
        'reason' => 'Later',
        'status' => 'approved',
        'expires_at' => now()->addDays(40),
    ]);

    TaxExemption::create([
        'exemptable_type' => TaxClass::class,
        'exemptable_id' => $class->id,
        'reason' => 'Pending',
        'status' => 'pending',
        'expires_at' => now()->addDays(10),
    ]);

    foreach (['rejected', 'revoked', 'expired'] as $status) {
        TaxExemption::create([
            'exemptable_type' => TaxClass::class,
            'exemptable_id' => $class->id,
            'reason' => 'Not renewable',
            'status' => $status,
            'expires_at' => now()->addDays(10),
        ]);
    }

    $subject = User::factory()->create();
    TaxExemption::factory()->forCustomer((string) $subject->getKey(), $subject->getMorphClass())->approved()->create(['expires_at' => now()->addDays(10)]);

    $widget = app(ExpiringExemptionsWidget::class);

    $ref = new ReflectionClass($widget);
    $method = $ref->getMethod('getTableQuery');

    $query = $method->invoke($widget);

    expect($query->getEagerLoads())->toHaveKey('exemptable');

    $results = $query->get();

    expect($results)
        ->toHaveCount(1)
        ->and($results->first()?->id)->toBe($expiringSoon->id);

    OwnerCache::forget(OwnerContext::resolve(), 'filament-tax.nav-badge.expiring-exemptions');

    try {
        expect(TaxExemptionResource::getNavigationBadge())->toBe('1')
            ->and(TaxExemptionResource::getNavigationBadgeColor())->toBe('warning');

        DB::enableQueryLog();
        DB::flushQueryLog();

        expect(TaxExemptionResource::getNavigationBadge())->toBe('1')
            ->and(DB::getQueryLog())->toBeEmpty();
    } finally {
        DB::disableQueryLog();
        OwnerCache::forget(OwnerContext::resolve(), 'filament-tax.nav-badge.expiring-exemptions');
    }
});
