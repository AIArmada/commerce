<?php

declare(strict_types=1);

use AIArmada\Tax\Models\TaxClass;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Queries\TaxReferenceLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

it('locks multiple zones in one ordered query', function (): void {
    $first = TaxZone::factory()->create();
    $second = TaxZone::factory()->create();

    DB::flushQueryLog();
    DB::enableQueryLog();

    TaxReferenceLock::lockZones([$second->id, $first->id]);

    $queries = collect(DB::getQueryLog());

    DB::disableQueryLog();

    expect($queries)->toHaveCount(1)
        ->and($queries->first()['query'])->toContain('order by "tax_zones"."id" asc');
});

it('locks every requested class in one deterministic query', function (): void {
    TaxClass::query()->create(['name' => 'First', 'slug' => 'locked-class-one', 'position' => 2]);
    TaxClass::query()->create(['name' => 'Second', 'slug' => 'locked-class-two', 'position' => 1]);

    DB::flushQueryLog();
    DB::enableQueryLog();

    TaxReferenceLock::lockClasses(['locked-class-two', 'locked-class-one']);

    $queries = collect(DB::getQueryLog());

    DB::disableQueryLog();

    expect($queries)->toHaveCount(1)
        ->and($queries->first()['query'])
        ->toContain('order by "is_default" desc, "position" asc, "id" asc');
});

it('rejects a non-reserved class slug with no accessible row', function (): void {
    expect(fn () => TaxReferenceLock::lockClasses(['missing-locked-class']))
        ->toThrow(ValidationException::class);
});

it('accepts reserved built-in slugs without a class row', function (): void {
    expect(fn () => TaxReferenceLock::lockClasses(['standard', 'reduced', 'zero', 'exempt']))
        ->not->toThrow(Throwable::class);
});
