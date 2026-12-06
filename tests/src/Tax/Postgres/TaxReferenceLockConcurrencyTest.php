<?php

declare(strict_types=1);

use AIArmada\Addressing\Features\Geography\Models\AddressArea;
use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\Addressing\Features\Geography\Models\State;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Support\PostgresTestDatabase;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Tax\Actions\DeleteTaxClassesAction;
use AIArmada\Tax\Actions\SaveTaxRateAction;
use AIArmada\Tax\Models\TaxClass;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * @return array{0: Connection, 1: Connection, 2: string}
 */
function taxPostgresSetup(): array
{
    $original = DB::getDefaultConnection();
    $configuration = PostgresTestDatabase::isolatedConfiguration();

    config([
        'database.connections.tax_pg_first' => $configuration,
        'database.connections.tax_pg_second' => $configuration,
        'tax.owner.enabled' => false,
        'tax.owner.include_global' => false,
        'tax.owner.auto_assign_on_create' => true,
        'activitylog.enabled' => false,
        'audit.enabled' => false,
    ]);

    $first = DB::connection('tax_pg_first');
    $second = DB::connection('tax_pg_second');
    $context = [$first, $second, $original];

    try {
        DB::setDefaultConnection('tax_pg_first');
        Schema::clearResolvedInstance('db.schema');
        $root = dirname(__DIR__, 4);

        foreach ([
            'packages/addressing/database/migrations/2000_01_01_000001_create_address_countries_table.php',
            'packages/addressing/database/migrations/2000_01_01_000002_create_address_states_table.php',
            'packages/addressing/database/migrations/2000_01_01_000004_create_address_areas_table.php',
            'packages/tax/database/migrations/2001_05_01_000001_create_tax_zones_table.php',
            'packages/tax/database/migrations/2001_05_01_000002_create_tax_classes_table.php',
            'packages/tax/database/migrations/2001_05_01_000003_create_tax_rates_table.php',
            'packages/tax/database/migrations/2001_05_01_000004_create_tax_exemptions_table.php',
        ] as $path) {
            (require $root . '/' . $path)->up();
        }

        return $context;
    } catch (Throwable $exception) {
        taxPostgresTeardown($context);

        throw $exception;
    }
}

/**
 * @param  array{0: Connection, 1: Connection, 2: string}  $context
 */
function taxPostgresTeardown(array $context): void
{
    [$first, $second, $original] = $context;

    foreach ([$first, $second] as $connection) {
        while ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
    }

    DB::setDefaultConnection($original);
    Schema::clearResolvedInstance('db.schema');
    DB::purge('tax_pg_second');
    DB::purge('tax_pg_first');
}

it('holds tax reference locks until the outer transaction commits', function (): void {
    $context = taxPostgresSetup();

    try {
        [$first, $second] = $context;

        $zone = TaxZone::query()->create([
            'name' => 'Commit Zone',
            'code' => 'PG-COMMIT-ZONE',
            'is_active' => true,
        ]);

        $class = TaxClass::query()->create([
            'name' => 'Commit Class',
            'slug' => 'pg-commit-class',
            'is_active' => true,
        ]);

        $rate = TaxRate::query()->create([
            'zone_id' => $zone->id,
            'name' => 'Commit Rate',
            'rate' => 600,
            'tax_class' => TaxClass::DEFAULT_SLUG,
            'is_active' => true,
        ]);

        $second->statement("SET lock_timeout = '500ms'");
        $first->beginTransaction();

        $rate = TaxRate::query()->whereKey($rate->id)->firstOrFail();
        expect($rate->update(['tax_class' => $class->slug]))->toBeTrue();

        DB::setDefaultConnection('tax_pg_second');

        expect(fn () => TaxClass::query()->whereKey($class->id)->lockForUpdate()->first())
            ->toThrow(QueryException::class, '55P03');

        DB::setDefaultConnection('tax_pg_first');
        $first->commit();

        DB::setDefaultConnection('tax_pg_second');

        expect(TaxClass::query()->whereKey($class->id)->lockForUpdate()->first()?->getKey())
            ->toBe($class->id)
            ->and(TaxRate::query()->whereKey($rate->id)->firstOrFail()->tax_class)
            ->toBe($class->slug);
    } finally {
        taxPostgresTeardown($context);
    }
});

it('releases reference locks when the outer transaction rolls back', function (): void {
    $context = taxPostgresSetup();

    try {
        [$first, $second] = $context;

        $zone = TaxZone::query()->create([
            'name' => 'Rollback Zone',
            'code' => 'PG-ROLLBACK-ZONE',
            'is_active' => true,
        ]);

        $class = TaxClass::query()->create([
            'name' => 'Rollback Class',
            'slug' => 'pg-rollback-class',
            'is_active' => true,
        ]);

        $rate = TaxRate::query()->create([
            'zone_id' => $zone->id,
            'name' => 'Rollback Rate',
            'rate' => 600,
            'tax_class' => TaxClass::DEFAULT_SLUG,
            'is_active' => true,
        ]);

        $second->statement("SET lock_timeout = '500ms'");
        $first->beginTransaction();

        $rate = TaxRate::query()->whereKey($rate->id)->firstOrFail();
        $rate->update(['tax_class' => $class->slug]);
        $first->rollBack();

        DB::setDefaultConnection('tax_pg_second');

        expect(TaxClass::query()->whereKey($class->id)->lockForUpdate()->first()?->getKey())
            ->toBe($class->id)
            ->and(TaxRate::query()->whereKey($rate->id)->firstOrFail()->tax_class)
            ->toBe(TaxClass::DEFAULT_SLUG);
    } finally {
        taxPostgresTeardown($context);
    }
});

it('reparents a rate without locking the class it is leaving', function (): void {
    $context = taxPostgresSetup();

    try {
        [$first, $second] = $context;

        $zone = TaxZone::query()->create([
            'name' => 'Reparent Zone',
            'code' => 'PG-REPARENT-ZONE',
            'is_active' => true,
        ]);

        $oldClass = TaxClass::query()->create([
            'name' => 'Old Class',
            'slug' => 'pg-old-class',
            'is_active' => true,
        ]);

        $newClass = TaxClass::query()->create([
            'name' => 'New Class',
            'slug' => 'pg-new-class',
            'is_active' => true,
        ]);

        $rate = TaxRate::query()->create([
            'zone_id' => $zone->id,
            'name' => 'Reparent Rate',
            'rate' => 600,
            'tax_class' => $oldClass->slug,
            'is_active' => true,
        ]);

        $second->statement("SET lock_timeout = '500ms'");
        $first->beginTransaction();
        TaxClass::query()->whereKey($oldClass->id)->lockForUpdate()->first();

        DB::setDefaultConnection('tax_pg_second');

        expect(app(SaveTaxRateAction::class)->execute(['tax_class' => $newClass->slug], $rate->id))
            ->toBeInstanceOf(TaxRate::class);

        DB::setDefaultConnection('tax_pg_first');
        $first->rollBack();

        expect(TaxRate::query()->whereKey($rate->id)->firstOrFail()->tax_class)
            ->toBe($newClass->slug);
    } finally {
        taxPostgresTeardown($context);
    }
});

it('waits for an in-flight rate write before deleting a referenced class', function (): void {
    $context = taxPostgresSetup();

    try {
        [$first, $second] = $context;

        $zone = TaxZone::query()->create([
            'name' => 'Deletion Zone',
            'code' => 'PG-DELETION-ZONE',
            'is_active' => true,
        ]);

        $class = TaxClass::query()->create([
            'name' => 'Deletion Class',
            'slug' => 'pg-deletion-class',
            'is_active' => true,
        ]);

        $rate = TaxRate::query()->create([
            'zone_id' => $zone->id,
            'name' => 'Deletion Rate',
            'rate' => 600,
            'tax_class' => TaxClass::DEFAULT_SLUG,
            'is_active' => true,
        ]);

        $second->statement("SET lock_timeout = '500ms'");
        $first->beginTransaction();

        $rate = TaxRate::query()->whereKey($rate->id)->firstOrFail();
        $rate->update(['tax_class' => $class->slug]);

        DB::setDefaultConnection('tax_pg_second');

        expect(fn () => app(DeleteTaxClassesAction::class)->execute([$class->id]))
            ->toThrow(QueryException::class, '55P03');

        DB::setDefaultConnection('tax_pg_first');
        $first->commit();

        DB::setDefaultConnection('tax_pg_second');
        app(DeleteTaxClassesAction::class)->execute([$class->id]);

        expect(TaxRate::query()->whereKey($rate->id)->firstOrFail()->tax_class)
            ->toBe(TaxClass::DEFAULT_SLUG)
            ->and(TaxClass::query()->whereKey($class->id)->exists())
            ->toBeFalse();
    } finally {
        taxPostgresTeardown($context);
    }
});

it('holds the zone lock across the dependent rate cascade until commit', function (): void {
    $context = taxPostgresSetup();

    try {
        [$first, $second] = $context;

        $zone = TaxZone::query()->create([
            'name' => 'Locked Zone',
            'code' => 'PG-LOCKED-ZONE',
            'is_active' => true,
        ]);

        $rate = TaxRate::query()->create([
            'zone_id' => $zone->id,
            'name' => 'Locked Rate',
            'rate' => 600,
            'tax_class' => TaxClass::DEFAULT_SLUG,
            'is_active' => true,
        ]);

        $second->statement("SET lock_timeout = '500ms'");
        $first->beginTransaction();

        $zone = TaxZone::query()->whereKey($zone->id)->firstOrFail();
        expect($zone->delete())->toBeTrue();

        DB::setDefaultConnection('tax_pg_second');

        expect(fn () => TaxRate::query()->create([
            'zone_id' => $zone->id,
            'name' => 'Blocked Rate',
            'rate' => 700,
            'tax_class' => TaxClass::DEFAULT_SLUG,
            'is_active' => true,
        ]))->toThrow(QueryException::class, '55P03');

        DB::setDefaultConnection('tax_pg_first');
        $first->rollBack();

        expect(TaxZone::query()->whereKey($zone->id)->exists())->toBeTrue()
            ->and(TaxRate::query()->whereKey($rate->id)->exists())->toBeTrue();
    } finally {
        taxPostgresTeardown($context);
    }
});

it('leaves an owner class alone when a global class with the same slug is deleted', function (): void {
    $context = taxPostgresSetup();

    try {
        [$first] = $context;

        config()->set('tax.owner.enabled', true);
        config()->set('tax.owner.include_global', true);

        $first->getSchemaBuilder()->create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->timestamps();
        });

        $ownerWithClass = User::query()->create([
            'name' => 'Owner With Class',
            'email' => 'tax-pg-owner-class@example.com',
            'password' => 'secret',
        ]);

        $ownerUsingGlobal = User::query()->create([
            'name' => 'Owner Using Global',
            'email' => 'tax-pg-owner-global@example.com',
            'password' => 'secret',
        ]);

        [, $globalClass] = OwnerContext::withOwner(null, function (): array {
            $zone = TaxZone::query()->create([
                'name' => 'Global Shared Zone',
                'code' => 'PG-GLOBAL-SHARED-ZONE',
                'is_active' => true,
            ]);

            $class = TaxClass::query()->create([
                'name' => 'Global Shared Class',
                'slug' => 'pg-shared-class',
                'is_active' => true,
            ]);

            return [$zone, $class];
        });

        [$ownedClass, $ownedRate] = OwnerContext::withOwner($ownerWithClass, function (): array {
            $zone = TaxZone::query()->create([
                'name' => 'Owned Shared Zone',
                'code' => 'PG-OWNED-SHARED-ZONE',
                'is_active' => true,
            ]);

            $class = TaxClass::query()->create([
                'name' => 'Owned Shared Class',
                'slug' => 'pg-shared-class',
                'is_active' => true,
            ]);

            $rate = TaxRate::query()->create([
                'zone_id' => $zone->id,
                'name' => 'Owned Shared Rate',
                'rate' => 600,
                'tax_class' => $class->slug,
                'is_active' => true,
            ]);

            return [$class, $rate];
        });

        $globalReferenceRate = OwnerContext::withOwner($ownerUsingGlobal, function () use ($globalClass): TaxRate {
            $zone = TaxZone::query()->create([
                'name' => 'Global Reference Zone',
                'code' => 'PG-GLOBAL-REFERENCE-ZONE',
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

        OwnerContext::withOwner(null, function () use ($globalClass): void {
            app(DeleteTaxClassesAction::class)->execute([$globalClass->id]);
        });

        expect(TaxRate::query()->withoutOwnerScope()->whereKey($ownedRate->id)->firstOrFail()->tax_class)
            ->toBe($ownedClass->slug)
            ->and(TaxRate::query()->withoutOwnerScope()->whereKey($globalReferenceRate->id)->firstOrFail()->tax_class)
            ->toBe(TaxClass::DEFAULT_SLUG)
            ->and(TaxClass::query()->withoutOwnerScope()->whereKey($ownedClass->id)->exists())
            ->toBeTrue()
            ->and(TaxClass::query()->withoutOwnerScope()->whereKey($globalClass->id)->exists())
            ->toBeFalse();
    } finally {
        taxPostgresTeardown($context);
    }
});

it('serializes partial rate updates on the current row while preserving parent lock order', function (): void {
    $context = taxPostgresSetup();

    try {
        [$first, $second] = $context;
        $zone = TaxZone::factory()->create();
        $class = TaxClass::factory()->create();
        $rate = TaxRate::factory()->forZone($zone)->create(['rate' => 600, 'name' => 'Original']);
        $action = app(SaveTaxRateAction::class);

        $first->beginTransaction();
        $action->execute(['name' => 'First update'], $rate->id);

        DB::setDefaultConnection('tax_pg_second');
        $second->statement("SET lock_timeout = '500ms'");

        expect(fn () => $action->execute(['rate' => 750], $rate->id))
            ->toThrow(QueryException::class, '55P03');

        DB::setDefaultConnection('tax_pg_first');
        $first->commit();

        DB::setDefaultConnection('tax_pg_second');
        $second->flushQueryLog();
        $second->enableQueryLog();

        try {
            $updated = $action->execute(['tax_class' => $class->slug, 'rate' => 750], $rate->id);
            $selects = collect($second->getQueryLog())->pluck('query')
                ->filter(fn (string $query): bool => str_starts_with(mb_strtolower($query), 'select'))
                ->values();
        } finally {
            $second->disableQueryLog();
        }

        expect($updated->name)->toBe('First update')
            ->and($updated->rate)->toBe(750)
            ->and($updated->tax_class)->toBe($class->slug)
            ->and($selects->first())->toContain('tax_classes', 'for share')
            ->and($selects->first(fn (string $query): bool => str_contains($query, 'tax_rates')))->toContain('for update');
    } finally {
        taxPostgresTeardown($context);
    }
});

it('rejects rate attachment after a concurrent zone deletion commits', function (): void {
    $context = taxPostgresSetup();

    try {
        [$first, $second] = $context;
        $zone = TaxZone::factory()->create();
        $rate = TaxRate::factory()->forZone($zone)->create();
        $attributes = ['zone_id' => $zone->id, 'name' => 'Stale reference', 'rate' => 600, 'tax_class' => TaxClass::DEFAULT_SLUG];

        $second->statement("SET lock_timeout = '500ms'");
        $first->beginTransaction();
        expect($zone->deleteQuietly())->toBeTrue();

        DB::setDefaultConnection('tax_pg_second');
        expect(fn () => TaxRate::query()->create($attributes))->toThrow(QueryException::class, '55P03');

        $first->commit();

        expect(fn () => TaxRate::query()->create($attributes))->toThrow(AuthorizationException::class)
            ->and(TaxZone::query()->whereKey($zone->id)->exists())->toBeFalse()
            ->and(TaxRate::query()->whereKey($rate->id)->exists())->toBeFalse()
            ->and(TaxRate::query()->where('zone_id', $zone->id)->exists())->toBeFalse();
    } finally {
        taxPostgresTeardown($context);
    }
});

it('holds shared locks on tax geography references until the zone transaction ends', function (): void {
    $context = taxPostgresSetup();

    try {
        [$first, $second] = $context;
        $country = AddressCountry::factory()->create(['iso2' => 'MY']);
        $state = State::factory()->create(['country_id' => $country->id, 'country_code' => 'MY']);

        Schema::table((new TaxZone)->getTable(), function (Blueprint $table): void {
            $table->dropForeign(['country_id']);
            $table->dropForeign(['state_id']);
        });

        $first->beginTransaction();
        $zone = TaxZone::factory()->make(['country_id' => $country->id, 'state_id' => $state->id]);
        expect($zone->saveQuietly())->toBeTrue();

        DB::setDefaultConnection('tax_pg_second');
        $second->statement("SET lock_timeout = '500ms'");

        expect(fn () => AddressCountry::query()->whereKey($country->id)->lockForUpdate()->first())
            ->toThrow(QueryException::class, '55P03')
            ->and(fn () => State::query()->whereKey($state->id)->lockForUpdate()->first())
            ->toThrow(QueryException::class, '55P03');

        $first->commit();

        expect(AddressCountry::query()->whereKey($country->id)->lockForUpdate()->first()?->getKey())->toBe($country->id)
            ->and(State::query()->whereKey($state->id)->lockForUpdate()->first()?->getKey())->toBe($state->id)
            ->and(TaxZone::query()->whereKey($zone->id)->exists())->toBeTrue();
    } finally {
        taxPostgresTeardown($context);
    }
});

it('holds the area lock across a direct tax coverage attachment transaction', function (): void {
    $context = taxPostgresSetup();

    try {
        [$first, $second] = $context;
        $country = AddressCountry::factory()->create(['iso2' => 'MY']);
        $area = AddressArea::factory()->create(['country_id' => $country->id, 'country_code' => 'MY']);
        $zone = TaxZone::factory()->create(['country_id' => $country->id]);
        $areaTable = (string) config('tax.database.tables.tax_zone_areas', 'tax_zone_areas');

        Schema::table($areaTable, function (Blueprint $table): void {
            $table->dropForeign(['tax_zone_id']);
            $table->dropForeign(['address_area_id']);
        });

        $first->beginTransaction();
        $zone->areas()->attach($area->id);
        DB::setDefaultConnection('tax_pg_second');
        $second->statement("SET lock_timeout = '500ms'");

        expect(fn () => AddressArea::query()->whereKey($area->id)->lockForUpdate()->first())
            ->toThrow(QueryException::class, '55P03');

        $first->commit();

        expect(AddressArea::query()->whereKey($area->id)->lockForUpdate()->first()?->getKey())->toBe($area->id)
            ->and($second->table($areaTable)->where('tax_zone_id', $zone->id)->where('address_area_id', $area->id)->exists())->toBeTrue();
    } finally {
        taxPostgresTeardown($context);
    }
});


it('rejects a jurisdiction reference after a competing geography removal commits and accepts rollback', function (string $kind, bool $commit): void {
    $context = taxPostgresSetup();

    try {
        [$first, $second] = $context;
        $country = AddressCountry::factory()->create(['iso2' => 'MY']);
        $state = $kind === 'state'
            ? State::factory()->create(['country_id' => $country->id, 'country_code' => 'MY'])
            : null;
        $area = $kind === 'area'
            ? AddressArea::factory()->create(['country_id' => $country->id, 'country_code' => 'MY'])
            : null;
        $zone = $kind === 'area' ? TaxZone::factory()->create(['country_id' => $country->id]) : null;
        $reference = $state ?? $area ?? $country;

        Schema::table((new TaxZone)->getTable(), function (Blueprint $table): void {
            $table->dropForeign(['country_id']);
            $table->dropForeign(['state_id']);
        });
        Schema::table((string) config('tax.database.tables.tax_zone_areas', 'tax_zone_areas'), function (Blueprint $table): void {
            $table->dropForeign(['address_area_id']);
        });

        $first->beginTransaction();
        $first->table($reference->getTable())->where('id', $reference->getKey())->delete();

        DB::setDefaultConnection('tax_pg_second');
        $second->statement("SET lock_timeout = '500ms'");

        $attach = static function () use ($country, $state, $area, $zone): void {
            if ($zone !== null && $area !== null) {
                TaxZone::query()->findOrFail($zone->id)->areas()->attach($area->id);

                return;
            }

            TaxZone::factory()->create(['country_id' => $country->id, 'state_id' => $state?->id]);
        };

        expect($attach)->toThrow(QueryException::class, '55P03');

        if ($commit) {
            $first->commit();

            expect($attach)->toThrow(ValidationException::class);

            return;
        }

        $first->rollBack();
        $attach();

        if ($zone !== null && $area !== null) {
            expect(TaxZone::query()->findOrFail($zone->id)->areas()->whereKey($area->id)->exists())->toBeTrue();
        } else {
            expect(TaxZone::query()->where('country_id', $country->id)->where('state_id', $state?->id)->exists())->toBeTrue();
        }
    } finally {
        taxPostgresTeardown($context);
    }
})->with([
    'country commit' => ['country', true],
    'country rollback' => ['country', false],
    'state commit' => ['state', true],
    'state rollback' => ['state', false],
    'area commit' => ['area', true],
    'area rollback' => ['area', false],
]);
