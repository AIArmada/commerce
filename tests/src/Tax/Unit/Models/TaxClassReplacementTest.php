<?php

declare(strict_types=1);

use AIArmada\Tax\Models\TaxClass;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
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
