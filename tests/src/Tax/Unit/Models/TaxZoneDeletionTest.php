<?php

declare(strict_types=1);

use AIArmada\Addressing\Features\Geography\Models\AddressArea;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Fixtures\TaxGeography;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Tax\Actions\DeleteTaxZonesAction;
use AIArmada\Tax\Actions\SaveTaxZoneAction;
use AIArmada\Tax\Contracts\TaxZoneResolverCacheInterface;
use AIArmada\Tax\Models\TaxExemption;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Services\ZoneResolver\TaxZoneResolverInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

$bindOwner = function (?Model $owner): void {
    app()->bind(OwnerResolverInterface::class, fn () => new class($owner) implements OwnerResolverInterface
    {
        public function __construct(private ?Model $owner) {}

        public function resolve(): ?RecordReference
        {
            return EloquentRecordReference::fromModel($this->owner);
        }
    });
};

describe('TaxZoneDeletion', function () use ($bindOwner): void {
    it('deleting zone cascades to rates without owner scoping', function (): void {
        config(['tax.owner.enabled' => false]);

        $zone = TaxZone::create([
            'name' => 'Cascade Test',
            'code' => 'CASCADE',
            'is_active' => true,
        ]);

        TaxRate::create([
            'zone_id' => $zone->id,
            'name' => 'Rate 1',
            'rate' => 600,
            'tax_class' => 'standard',
            'is_active' => true,
        ]);

        TaxRate::create([
            'zone_id' => $zone->id,
            'name' => 'Rate 2',
            'rate' => 800,
            'tax_class' => 'reduced',
            'is_active' => true,
        ]);

        $this->assertCount(2, TaxRate::where('zone_id', $zone->id)->get());

        $zone->delete();

        $this->assertCount(0, TaxRate::where('zone_id', $zone->id)->get());
    });

    it('preserves zones referenced by exemptions and does not delete their rates', function (): void {
        config(['tax.owner.enabled' => false]);

        $zone = TaxZone::factory()->create();
        $rate = TaxRate::factory()->create(['zone_id' => $zone->id]);
        $subject = User::factory()->create();
        $exemption = TaxExemption::factory()->forCustomer((string) $subject->getKey(), $subject->getMorphClass())->create(['tax_zone_id' => $zone->id]);

        expect(fn () => app(DeleteTaxZonesAction::class)->execute([$zone->id]))
            ->toThrow(ValidationException::class);

        expect($zone->fresh())->not->toBeNull()
            ->and($rate->fresh())->not->toBeNull()
            ->and($exemption->fresh()->tax_zone_id)->toBe($zone->id);
    });

    it('deleting owned zone deletes owned rates only', function () use ($bindOwner): void {
        config(['tax.owner.enabled' => true]);

        $owner = User::query()->create([
            'name' => 'Tax Owner',
            'email' => 'tax-zone-owner@example.com',
            'password' => 'secret',
        ]);

        $bindOwner($owner);

        $zone = TaxZone::create([
            'name' => 'Owned Zone',
            'code' => 'OWNED',
            'is_active' => true,
        ]);

        TaxRate::create([
            'zone_id' => $zone->id,
            'name' => 'Owned Rate',
            'rate' => 600,
            'tax_class' => 'standard',
            'is_active' => true,
        ]);

        $this->assertCount(1, TaxRate::withoutOwnerScope()->where('zone_id', $zone->id)->get());

        $zone->delete();

        $this->assertCount(0, TaxRate::withoutOwnerScope()->where('zone_id', $zone->id)->get());
    });

    it('deleting global zone with owned rates throws', function () use ($bindOwner): void {
        config(['tax.owner.enabled' => true]);

        $owner = User::query()->create([
            'name' => 'Rate Owner',
            'email' => 'rate-owner@example.com',
            'password' => 'secret',
        ]);

        $bindOwner(null);

        $globalZone = OwnerContext::withOwner(null, fn () => TaxZone::create([
            'name' => 'Global Zone',
            'code' => 'GLOBAL',
            'is_active' => true,
        ]));

        DB::table((new TaxRate)->getTable())->insert([
            'id' => (string) Str::uuid(),
            'zone_id' => $globalZone->id,
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => $owner->getKey(),
            'name' => 'Owned Rate',
            'rate' => 600,
            'tax_class' => 'standard',
            'is_compound' => false,
            'is_shipping' => false,
            'priority' => 0,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        OwnerContext::withOwner(null, fn () => $globalZone->delete());
    })->throws(AuthorizationException::class, 'Cannot delete a global tax zone while owned rates exist.');

    it('deleting global zone deletes global rates only', function () use ($bindOwner): void {
        config(['tax.owner.enabled' => true]);

        $bindOwner(null);

        $globalZone = OwnerContext::withOwner(null, fn () => TaxZone::create([
            'name' => 'Global Zone',
            'code' => 'GLOBAL-DEL',
            'is_active' => true,
        ]));

        OwnerContext::withOwner(null, fn () => TaxRate::create([
            'zone_id' => $globalZone->id,
            'name' => 'Global Rate',
            'rate' => 500,
            'tax_class' => 'standard',
            'is_active' => true,
        ]));

        $this->assertCount(1, TaxRate::withoutOwnerScope()->where('zone_id', $globalZone->id)->get());

        OwnerContext::withOwner(null, fn () => $globalZone->delete());

        $this->assertCount(0, TaxRate::withoutOwnerScope()->where('zone_id', $globalZone->id)->get());
    });

    it('deleting owned zone without owner context throws', function () use ($bindOwner): void {
        config(['tax.owner.enabled' => true]);

        $owner = User::query()->create([
            'name' => 'Zone Owner',
            'email' => 'zone-owner-del@example.com',
            'password' => 'secret',
        ]);

        $bindOwner($owner);

        $zone = TaxZone::create([
            'name' => 'Owned Zone',
            'code' => 'OWNED-DEL',
            'is_active' => true,
        ]);

        $bindOwner(null);

        $freshZone = TaxZone::withoutOwnerScope()->find($zone->id);
        $freshZone->delete();
    })->throws(AuthorizationException::class, 'A matching owner context is required to delete owned AIArmada\Tax\Models\TaxZone records.');

    it('deleting zone outside owner scope throws', function () use ($bindOwner): void {
        config(['tax.owner.enabled' => true]);

        $ownerA = User::query()->create([
            'name' => 'Owner A',
            'email' => 'owner-a-del@example.com',
            'password' => 'secret',
        ]);

        $ownerB = User::query()->create([
            'name' => 'Owner B',
            'email' => 'owner-b-del@example.com',
            'password' => 'secret',
        ]);

        $bindOwner($ownerA);

        $zoneA = TaxZone::create([
            'name' => 'Owner A Zone',
            'code' => 'OWNER-A',
            'is_active' => true,
        ]);

        $bindOwner($ownerB);

        $freshZone = TaxZone::withoutOwnerScope()->find($zoneA->id);
        $freshZone->delete();
    })->throws(AuthorizationException::class, 'Cross-owner delete blocked for AIArmada\Tax\Models\TaxZone.');
});

it('rolls back dependent rate deletion when a tax zone deletion is cancelled', function (): void {
    config(['tax.owner.enabled' => false]);
    $zone = TaxZone::factory()->create();
    $rate = TaxRate::factory()->create(['zone_id' => $zone->id]);

    TaxZone::deleting(fn (TaxZone $record): ?bool => $record->is($zone) ? false : null);

    expect($zone->delete())->toBeFalse()
        ->and($zone->fresh())->not->toBeNull()
        ->and($rate->fresh())->not->toBeNull();
});

it('rolls back the entire bulk zone deletion when a later deletion is cancelled', function (): void {
    config(['tax.owner.enabled' => false]);
    $zones = collect([TaxZone::factory()->create(), TaxZone::factory()->create()])->sortBy('id')->values();
    $first = $zones[0];
    $last = $zones[1];
    $rate = TaxRate::factory()->create(['zone_id' => $first->id]);

    TaxZone::deleting(fn (TaxZone $record): ?bool => $record->is($last) ? false : null);

    expect(fn () => app(DeleteTaxZonesAction::class)->execute([$first->id, $last->id]))
        ->toThrow(RuntimeException::class, 'Tax zone deletion was cancelled.');

    expect($first->fresh())->not->toBeNull()
        ->and($last->fresh())->not->toBeNull()
        ->and($rate->fresh())->not->toBeNull();
});

it('cleans only the deleted zone area associations without a database cascade', function (): void {
    config(['tax.owner.enabled' => false]);
    $table = (string) config('tax.database.tables.tax_zone_areas', 'tax_zone_areas');

    $area = AddressArea::query()->where('source_id', 'my:district:kedah:langkawi')->firstOrFail();
    $country = TaxGeography::country('MY');
    $action = app(SaveTaxZoneAction::class);
    $zone = $action->execute(['name' => 'Delete area coverage', 'code' => 'DELETE-COVERAGE', 'country_id' => $country->id, 'area_ids' => [$area->id]]);
    $retained = $action->execute(['name' => 'Retain area coverage', 'code' => 'KEEP-COVERAGE', 'country_id' => $country->id, 'area_ids' => [$area->id]]);
    $rate = TaxRate::factory()->create(['zone_id' => $zone->id]);

    app(DeleteTaxZonesAction::class)->execute([$zone->id]);

    expect($zone->fresh())->toBeNull()
        ->and($rate->fresh())->toBeNull()
        ->and(DB::table($table)->where('tax_zone_id', $zone->id)->exists())->toBeFalse()
        ->and(DB::table($table)->where('tax_zone_id', $retained->id)->where('address_area_id', $area->id)->exists())->toBeTrue()
        ->and($area->fresh())->not->toBeNull();
});

it('restores tax zone area associations when deletion is cancelled without a database cascade', function (): void {
    config(['tax.owner.enabled' => false]);
    $table = (string) config('tax.database.tables.tax_zone_areas', 'tax_zone_areas');

    $area = AddressArea::query()->where('source_id', 'my:district:kedah:langkawi')->firstOrFail();
    $zone = app(SaveTaxZoneAction::class)->execute(['name' => 'Cancel area deletion', 'code' => 'CANCEL-COVERAGE', 'country_id' => TaxGeography::country('MY')->id, 'area_ids' => [$area->id]]);
    $rate = TaxRate::factory()->create(['zone_id' => $zone->id]);

    TaxZone::deleting(fn (TaxZone $record): ?bool => $record->is($zone) ? false : null);

    expect($zone->delete())->toBeFalse()
        ->and($zone->fresh())->not->toBeNull()
        ->and($rate->fresh())->not->toBeNull()
        ->and(DB::table($table)->where('tax_zone_id', $zone->id)->where('address_area_id', $area->id)->exists())->toBeTrue();
});

it('cleans area associations and rates when zone deletion is quiet', function (): void {
    config(['tax.owner.enabled' => false]);
    $table = (string) config('tax.database.tables.tax_zone_areas', 'tax_zone_areas');

    $area = AddressArea::query()->where('source_id', 'my:district:kedah:langkawi')->firstOrFail();
    $zone = app(SaveTaxZoneAction::class)->execute(['name' => 'Quiet zone', 'code' => 'QUIET-ZONE', 'country_id' => TaxGeography::country('MY')->id, 'area_ids' => [$area->id]]);
    $rate = TaxRate::factory()->create(['zone_id' => $zone->id]);

    expect($zone->deleteQuietly())->toBeTrue()
        ->and($zone->fresh())->toBeNull()
        ->and($rate->fresh())->toBeNull()
        ->and(DB::table($table)->where('tax_zone_id', $zone->id)->exists())->toBeFalse();
});

it('preserves exempted zones even when deletion is quiet', function (): void {
    config(['tax.owner.enabled' => false]);
    $zone = TaxZone::factory()->create();
    $rate = TaxRate::factory()->create(['zone_id' => $zone->id]);
    $subject = User::factory()->create();
    $exemption = TaxExemption::factory()->forCustomer((string) $subject->getKey(), $subject->getMorphClass())->create(['tax_zone_id' => $zone->id]);

    expect(fn () => $zone->deleteQuietly())->toThrow(ValidationException::class)
        ->and($zone->fresh())->not->toBeNull()
        ->and($rate->fresh())->not->toBeNull()
        ->and($exemption->fresh()->tax_zone_id)->toBe($zone->id);
});

it('rejects quiet zone deletion outside the current owner context', function () use ($bindOwner): void {
    config(['tax.owner.enabled' => true]);
    $owner = User::query()->create(['name' => 'Quiet Owner', 'email' => 'quiet-zone-owner@example.com', 'password' => 'secret']);
    $other = User::query()->create(['name' => 'Other Owner', 'email' => 'quiet-zone-other@example.com', 'password' => 'secret']);

    $bindOwner($owner);
    $zone = TaxZone::factory()->create();
    $rate = TaxRate::factory()->create(['zone_id' => $zone->id]);

    $bindOwner($other);

    expect(fn () => $zone->deleteQuietly())->toThrow(AuthorizationException::class)
        ->and(TaxZone::withoutOwnerScope()->whereKey($zone->id)->exists())->toBeTrue()
        ->and(TaxRate::withoutOwnerScope()->whereKey($rate->id)->exists())->toBeTrue();
});

it('requires explicit global context for quiet global zone deletion', function () use ($bindOwner): void {
    config(['tax.owner.enabled' => true]);
    $bindOwner(null);
    $zone = OwnerContext::withOwner(null, fn () => TaxZone::factory()->create());

    expect(fn () => $zone->deleteQuietly())->toThrow(AuthorizationException::class)
        ->and(TaxZone::withoutOwnerScope()->whereKey($zone->id)->exists())->toBeTrue();

    expect(OwnerContext::withOwner(null, fn () => $zone->deleteQuietly()))->toBeTrue();
});

it('rejects changed zone deletion identity without removing either record', function (): void {
    config(['tax.owner.enabled' => false]);
    $zone = TaxZone::factory()->create();
    $other = TaxZone::factory()->create();
    $originalId = $zone->id;
    $zone->id = $other->id;

    expect(fn () => $zone->deleteQuietly())->toThrow(AuthorizationException::class)
        ->and(TaxZone::query()->whereKey($originalId)->exists())->toBeTrue()
        ->and(TaxZone::query()->whereKey($other->id)->exists())->toBeTrue();
});

it('rejects event-bypassing zone builder deletion while allowing model destruction', function (): void {
    config(['tax.owner.enabled' => false]);
    $table = (string) config('tax.database.tables.tax_zone_areas', 'tax_zone_areas');

    $area = AddressArea::query()->where('source_id', 'my:district:kedah:langkawi')->firstOrFail();
    $zone = app(SaveTaxZoneAction::class)->execute(['name' => 'Bulk deletion guard', 'code' => 'BULK-ZONE-GUARD', 'country_id' => TaxGeography::country('MY')->id, 'area_ids' => [$area->id]]);
    $rate = TaxRate::factory()->create(['zone_id' => $zone->id]);

    expect(fn () => TaxZone::query()->whereKey($zone->id)->delete())->toThrow(LogicException::class)
        ->and(fn () => TaxZone::query()->whereKey($zone->id)->forceDelete())->toThrow(LogicException::class)
        ->and(fn () => TaxZone::query()->truncate())->toThrow(LogicException::class)
        ->and($zone->fresh())->not->toBeNull()
        ->and($rate->fresh())->not->toBeNull()
        ->and(DB::table($table)->where('tax_zone_id', $zone->id)->exists())->toBeTrue();

    expect(TaxZone::destroy($zone->id))->toBe(1)
        ->and($zone->fresh())->toBeNull()
        ->and($rate->fresh())->toBeNull()
        ->and(DB::table($table)->where('tax_zone_id', $zone->id)->exists())->toBeFalse();
});

it('preserves an owned zone and all rates when another owner references it', function () use ($bindOwner): void {
    config(['tax.owner.enabled' => true]);
    $owner = User::query()->create(['name' => 'Zone Owner', 'email' => 'foreign-rate-zone@example.com', 'password' => 'secret']);
    $other = User::query()->create(['name' => 'Rate Owner', 'email' => 'foreign-rate-owner@example.com', 'password' => 'secret']);

    $bindOwner($owner);
    $zone = TaxZone::factory()->create();
    $rate = TaxRate::factory()->create(['zone_id' => $zone->id]);
    $foreignId = (string) Str::uuid();

    DB::table($rate->getTable())->insert([
        ...$rate->getAttributes(),
        'id' => $foreignId,
        'owner_type' => $other->getMorphClass(),
        'owner_id' => $other->getKey(),
    ]);

    expect(fn () => $zone->deleteQuietly())->toThrow(AuthorizationException::class, 'Cannot delete an owned tax zone while rates outside its owner scope exist.')
        ->and($zone->fresh())->not->toBeNull()
        ->and($rate->fresh())->not->toBeNull()
        ->and(TaxRate::withoutOwnerScope()->whereKey($foreignId)->exists())->toBeTrue();
});

it('protects tax geography from normal and quiet addressing deletion without database restrict constraints', function (bool $quiet): void {
    config(['tax.owner.enabled' => false]);

    $zoneTable = (new TaxZone)->getTable();
    $areaTable = (string) config('tax.database.tables.tax_zone_areas', 'tax_zone_areas');

    expect(Schema::getForeignKeys($zoneTable))->toBe([])
        ->and(Schema::getForeignKeys($areaTable))->toBe([]);

    $country = TaxGeography::country('MY');
    $state = TaxGeography::state('MY', '15');
    $area = AddressArea::query()->where('source_id', 'my:state:wilayah-persekutuan-labuan')->firstOrFail();

    $zone = app(SaveTaxZoneAction::class)->execute([
        'name' => 'Protected geography',
        'code' => 'PROTECTED-GEOGRAPHY',
        'country_id' => $country->id,
        'state_id' => $state->id,
        'area_ids' => [$area->id],
    ]);

    foreach ([$country, $state, $area] as $reference) {
        expect(fn () => $quiet ? $reference->deleteQuietly() : $reference->delete())
            ->toThrow(ValidationException::class, 'Geography referenced by a tax jurisdiction cannot be deleted.')
            ->and($reference->fresh())->not->toBeNull();
    }

    expect($zone->fresh())->not->toBeNull()
        ->and($zone->areas()->whereKey($area->id)->exists())->toBeTrue();
})->with([false, true]);

it('rejects missing country and state references on normal and quiet tax zone saves without foreign keys', function (bool $quiet): void {
    config(['tax.owner.enabled' => false]);

    $zone = new TaxZone([
        'name' => 'Invalid country',
        'code' => 'INVALID-GEOGRAPHY',
        'country_id' => (string) Str::uuid(),
    ]);

    expect(fn () => $quiet ? $zone->saveQuietly() : $zone->save())->toThrow(ValidationException::class);

    $zone->country_id = TaxGeography::country('MY')->id;
    $zone->state_id = (string) Str::uuid();

    expect(fn () => $quiet ? $zone->saveQuietly() : $zone->save())->toThrow(ValidationException::class)
        ->and(TaxZone::query()->where('code', 'INVALID-GEOGRAPHY')->exists())->toBeFalse();
})->with([false, true]);

it('guards direct tax area attachment after geography or zone deletion without database foreign keys', function (): void {
    config(['tax.owner.enabled' => false]);

    $areaTable = (string) config('tax.database.tables.tax_zone_areas', 'tax_zone_areas');

    $country = TaxGeography::country('MY');
    $area = AddressArea::query()->where('source_id', 'my:district:kedah:langkawi')->firstOrFail();
    $zone = TaxZone::factory()->create(['country_id' => $country->id]);
    $other = TaxZone::factory()->create(['country_id' => $country->id]);

    expect(fn () => $zone->areas()->attach((string) Str::uuid()))->toThrow(ValidationException::class)
        ->and(fn () => $zone->areas()->attach($area->id, ['tax_zone_id' => $other->id]))->toThrow(AuthorizationException::class);

    $zone->areas()->attach($area->id);

    expect($zone->areas()->whereKey($area->id)->exists())->toBeTrue()
        ->and($other->areas()->exists())->toBeFalse()
        ->and($zone->deleteQuietly())->toBeTrue();

    expect(fn () => $zone->areas()->attach($area->id))->toThrow(AuthorizationException::class)
        ->and(DB::table($areaTable)->where('tax_zone_id', $zone->id)->exists())->toBeFalse();
});

it('blocks bulk geography deletion and preserves model deletion protections', function (): void {
    config(['tax.owner.enabled' => false]);

    $country = TaxGeography::country('MY');
    $state = TaxGeography::state('MY', '15');
    $area = AddressArea::query()->where('source_id', 'my:state:wilayah-persekutuan-labuan')->firstOrFail();

    $zone = app(SaveTaxZoneAction::class)->execute([
        'name' => 'Protected references',
        'code' => 'PROTECTED-BULK',
        'country_id' => $country->id,
        'state_id' => $state->id,
        'area_ids' => [$area->id],
    ]);

    foreach ([$country, $state, $area] as $reference) {
        expect(fn () => $reference->newQuery()->whereKey($reference->getKey())->delete())->toThrow(LogicException::class)
            ->and(fn () => $reference->newQuery()->whereKey($reference->getKey())->forceDelete())->toThrow(LogicException::class)
            ->and(fn () => $reference->newQuery()->truncate())->toThrow(LogicException::class)
            ->and($reference->fresh())->not->toBeNull();
    }

    expect($zone->fresh())->not->toBeNull()
        ->and($zone->areas()->whereKey($area->id)->exists())->toBeTrue();
});

it('guards quiet tax zone saves against cross-owner writes and changed record identity', function () use ($bindOwner): void {
    config(['tax.owner.enabled' => true]);
    $owner = User::factory()->create();
    $other = User::factory()->create();

    $bindOwner($owner);
    $zone = TaxZone::factory()->create();
    $second = TaxZone::factory()->create();

    $bindOwner($other);
    $zone->name = 'Unauthorized edit';

    expect(fn () => $zone->saveQuietly())->toThrow(AuthorizationException::class);

    $bindOwner($owner);
    $zone->id = $second->id;

    expect(fn () => $zone->saveQuietly())->toThrow(AuthorizationException::class)
        ->and($second->fresh()->name)->not->toBe('Unauthorized edit');
});

it('rejects quiet jurisdiction country changes while coverage exists', function (): void {
    config(['tax.owner.enabled' => false]);

    $area = AddressArea::query()->where('source_id', 'my:district:kedah:langkawi')->firstOrFail();
    $zone = app(SaveTaxZoneAction::class)->execute([
        'name' => 'Protected jurisdiction',
        'code' => 'PROTECTED-QUIET-COUNTRY',
        'country_id' => TaxGeography::country('MY')->id,
        'area_ids' => [$area->id],
    ]);

    $zone->country_id = TaxGeography::country('US')->id;

    expect(fn () => $zone->saveQuietly())->toThrow(ValidationException::class)
        ->and($zone->fresh()->country_id)->toBe(TaxGeography::country('MY')->id)
        ->and($zone->areas()->whereKey($area->id)->exists())->toBeTrue();
});

it('rejects stale jurisdiction geography after another model changes the zone', function (): void {
    config(['tax.owner.enabled' => false]);

    $zone = TaxZone::factory()->create(['country_id' => TaxGeography::country('MY')->id]);
    $stale = TaxZone::query()->findOrFail($zone->id);

    $zone->update(['country_id' => TaxGeography::country('US')->id]);
    $stale->state_id = TaxGeography::state('MY', '15')->id;

    expect(fn () => $stale->saveQuietly())->toThrow(ValidationException::class)
        ->and($zone->fresh()->country_id)->toBe(TaxGeography::country('US')->id)
        ->and($zone->fresh()->state_id)->toBeNull();
});

it('does not create an unowned tax zone inside an owner context when automatic assignment is disabled', function (bool $quiet) use ($bindOwner): void {
    config(['tax.owner.enabled' => true, 'tax.owner.auto_assign_on_create' => false]);
    $owner = User::factory()->create();
    $bindOwner($owner);

    $zone = TaxZone::factory()->make(['code' => 'UNASSIGNED-ZONE']);

    expect(fn () => $quiet ? $zone->saveQuietly() : $zone->save())->toThrow(AuthorizationException::class)
        ->and(TaxZone::query()->withoutOwnerScope()->where('code', 'UNASSIGNED-ZONE')->exists())->toBeFalse();
})->with([false, true]);

it('clears the tax zone resolver only after the outer deletion transaction commits', function (bool $commit): void {
    config(['tax.owner.enabled' => false]);

    $zone = TaxZone::factory()->create();
    $invalidations = 0;
    $resolver = Mockery::mock(TaxZoneResolverInterface::class, TaxZoneResolverCacheInterface::class);
    $resolver->shouldReceive('clearCache')->times($commit ? 1 : 0)
        ->andReturnUsing(function () use (&$invalidations): void {
            $invalidations++;
        });
    app()->instance(TaxZoneResolverInterface::class, $resolver);

    $connection = $zone->getConnection();
    $connection->beginTransaction();

    expect($zone->deleteQuietly())->toBeTrue()
        ->and($invalidations)->toBe(0);

    if ($commit) {
        $connection->commit();
    } else {
        $connection->rollBack();
    }

    expect($invalidations)->toBe($commit ? 1 : 0)
        ->and(TaxZone::query()->whereKey($zone->id)->exists())->toBe(! $commit);
})->with([true, false]);
