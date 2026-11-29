<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Tax\Actions\DeleteTaxClassesAction;
use AIArmada\Tax\Models\TaxClass;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

it('reassigns deleted class rates to the default retained class deterministically', function (): void {
    $zone = TaxZone::factory()->create();

    $deleted = TaxClass::query()->create(['name' => 'Deleted', 'slug' => 'deleted-class', 'position' => 1]);
    TaxClass::query()->create(['name' => 'Position First', 'slug' => 'position-first', 'position' => 0]);
    TaxClass::query()->create(['name' => 'Default Last', 'slug' => 'default-last', 'is_default' => true, 'position' => 9]);

    $rate = TaxRate::factory()->create([
        'zone_id' => $zone->id,
        'tax_class' => 'deleted-class',
    ]);

    $deleted->delete();

    expect($rate->fresh()?->tax_class)->toBe('default-last')
        ->and(TaxClass::query()->where('slug', 'deleted-class')->exists())->toBeFalse();
});

it('rejects new rates that reference an unknown custom tax class', function (): void {
    $zone = TaxZone::factory()->create();

    expect(fn () => TaxRate::factory()->create([
        'zone_id' => $zone->id,
        'tax_class' => 'missing-class',
    ]))->toThrow(ValidationException::class);
});

it('allows built-in tax class slugs without a tax class row', function (): void {
    $zone = TaxZone::factory()->create();

    $rate = TaxRate::factory()->create([
        'zone_id' => $zone->id,
        'tax_class' => 'reduced',
    ]);

    expect($rate->fresh()?->tax_class)->toBe('reduced');
});

it('rejects creating a rate for a class after that class is deleted', function (): void {
    $zone = TaxZone::factory()->create();
    $class = TaxClass::query()->create(['name' => 'Retired', 'slug' => 'retired-class']);

    $class->delete();

    expect(fn () => TaxRate::factory()->create([
        'zone_id' => $zone->id,
        'tax_class' => 'retired-class',
    ]))->toThrow(ValidationException::class);
});

it('never reassigns a bulk-deleted class to another class in the same deletion', function (): void {
    $zone = TaxZone::factory()->create();

    $deleted = TaxClass::query()->create(['name' => 'Deleted', 'slug' => 'bulk-deleted', 'position' => 1]);
    $alsoDeleted = TaxClass::query()->create([
        'name' => 'Deleted Default',
        'slug' => 'bulk-deleted-default',
        'is_default' => true,
        'position' => 2,
    ]);
    TaxClass::query()->create(['name' => 'Retained', 'slug' => 'bulk-retained', 'position' => 3]);

    $rate = TaxRate::factory()->create([
        'zone_id' => $zone->id,
        'tax_class' => 'bulk-deleted',
    ]);

    app(DeleteTaxClassesAction::class)->execute([$deleted->id, $alsoDeleted->id]);

    expect($rate->fresh()?->tax_class)->toBe('bulk-retained')
        ->and(TaxClass::query()->whereKey([$deleted->id, $alsoDeleted->id])->exists())->toBeFalse();
});

it('locks a bulk class deletion set once in deterministic order', function (): void {
    foreach (['lock-one', 'lock-two', 'lock-three'] as $position => $slug) {
        TaxClass::query()->create([
            'name' => $slug,
            'slug' => $slug,
            'is_default' => $position === 2,
            'position' => $position,
        ]);
    }

    DB::flushQueryLog();
    DB::enableQueryLog();

    app(DeleteTaxClassesAction::class)->execute(
        TaxClass::query()->whereIn('slug', ['lock-one', 'lock-two', 'lock-three'])->pluck('id')->all(),
    );

    $lockQueries = collect(DB::getQueryLog())
        ->pluck('query')
        ->filter(fn (string $query): bool => str_contains($query, '"tax_classes"')
            && str_contains($query, 'order by "is_default" desc'));

    DB::disableQueryLog();

    expect($lockQueries)->toHaveCount(1);
});

it('reassigns owned rates that reference a deleted global class to the built-in default', function (): void {
    config()->set('tax.features.owner.enabled', true);
    config()->set('tax.features.owner.include_global', true);

    $firstOwner = User::factory()->create();
    $secondOwner = User::factory()->create();

    [, $globalClass] = OwnerContext::withOwner(null, function (): array {
        $zone = TaxZone::query()->create([
            'name' => 'Global Zone',
            'code' => 'GLOBAL-CLASS-ZONE',
            'is_active' => true,
        ]);

        $class = TaxClass::query()->create([
            'name' => 'Global Shared Class',
            'slug' => 'global-shared-class',
            'is_active' => true,
        ]);

        return [$zone, $class];
    });

    $rates = [];

    foreach ([$firstOwner, $secondOwner] as $owner) {
        $rates[] = OwnerContext::withOwner($owner, function () use ($owner, $globalClass): TaxRate {
            $zone = TaxZone::query()->create([
                'name' => 'Owner Zone',
                'code' => 'OWNER-CLASS-ZONE-' . $owner->getKey(),
                'is_active' => true,
            ]);

            return TaxRate::query()->create([
                'zone_id' => $zone->id,
                'name' => 'Global Reference Rate',
                'rate' => 800,
                'tax_class' => $globalClass->slug,
                'is_active' => true,
            ]);
        });
    }

    OwnerContext::withOwner(null, function () use ($globalClass): void {
        app(DeleteTaxClassesAction::class)->execute([$globalClass->id]);
    });

    foreach ($rates as $rate) {
        expect(TaxRate::query()->withoutOwnerScope()->whereKey($rate->id)->firstOrFail()->tax_class)
            ->toBe(TaxClass::DEFAULT_SLUG);
    }

    expect(TaxClass::query()->withoutOwnerScope()->whereKey($globalClass->id)->exists())->toBeFalse();
});

it('canonicalizes reserved class slugs on rate writes', function (): void {
    $zone = TaxZone::factory()->create();

    $rate = TaxRate::factory()->create([
        'zone_id' => $zone->id,
        'tax_class' => '  STANDARD  ',
    ]);

    expect($rate->fresh()?->tax_class)->toBe(TaxClass::DEFAULT_SLUG);
});
