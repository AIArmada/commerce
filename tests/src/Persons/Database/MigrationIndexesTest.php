<?php

declare(strict_types=1);

use AIArmada\Persons\Enums\PersonNameType;
use AIArmada\Persons\Features\Identity\Actions\SavePersonName;
use AIArmada\Persons\Features\Identity\Models\PersonName;
use AIArmada\Persons\Models\Person;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('keeps primary application guards and rejects direct duplicate writes', function (): void {
    $person = Person::create([
        'name' => 'Indexed Identity',
        'slug' => 'indexed-identity',
    ]);

    $first = app(SavePersonName::class)->create($person, [
        'name_type' => PersonNameType::Display,
        'full_name' => 'First Display Name',
        'language_code' => 'en',
        'is_primary' => true,
    ]);
    $second = app(SavePersonName::class)->create($person, [
        'name_type' => PersonNameType::Display,
        'full_name' => 'Second Display Name',
        'language_code' => 'en',
        'is_primary' => true,
    ]);

    expect($first->fresh()?->is_primary)->toBeFalse()
        ->and($second->fresh()?->is_primary)->toBeTrue();

    expect(fn () => DB::transaction(fn () => DB::table((new Person)->getTable())->insert([
        'id' => (string) Str::uuid(),
        'name' => 'Direct duplicate slug',
        'slug' => $person->slug,
        'searchable_name' => 'direct duplicate slug',
        'status' => 'active',
        'created_at' => now(),
        'updated_at' => now(),
    ])))->toThrow(UniqueConstraintViolationException::class);

    expect(fn () => DB::transaction(fn () => DB::table((new PersonName)->getTable())->insert([
        'id' => (string) Str::uuid(),
        'person_id' => $person->getKey(),
        'name_type' => PersonNameType::Display->value,
        'full_name' => 'Direct duplicate primary',
        'language_code' => 'en',
        'is_primary' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ])))->toThrow(UniqueConstraintViolationException::class);

    expect($person->fresh())->not->toBeNull()
        ->and($second->fresh()?->is_primary)->toBeTrue();
});

it('generates affiliation UUIDs directly in PostgreSQL and enforces primary uniqueness', function (): void {
    $table = (string) config('persons.database.tables.affiliations', 'affiliations');
    $attributes = [
        'affiliatable_type' => (new Person)->getMorphClass(),
        'affiliatable_id' => (string) Str::uuid(),
        'is_primary' => true,
    ];

    DB::table($table)->insert($attributes);

    $id = DB::table($table)->where('affiliatable_id', $attributes['affiliatable_id'])->value('id');

    expect(Str::isUuid((string) $id))->toBeTrue();

    expect(fn () => DB::transaction(fn () => DB::table($table)->insert($attributes)))->toThrow(UniqueConstraintViolationException::class);

    expect(DB::table($table)->where('affiliatable_id', $attributes['affiliatable_id'])->count())->toBe(1);
});
