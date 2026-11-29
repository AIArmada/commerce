<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Tests\Fixtures\TestOwner;
use AIArmada\Products\Actions\SaveAttributeSet;
use AIArmada\Products\Actions\SetDefaultAttributeSet;
use AIArmada\Products\Models\AttributeSet;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

describe('AttributeSet Model', function (): void {
    beforeEach(function (): void {
        Schema::dropIfExists('test_owners');

        Schema::create('test_owners', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->timestamps();
        });

        config()->set('products.features.owner.enabled', true);
        config()->set('products.features.owner.auto_assign_on_create', false);

        app()->instance(OwnerResolverInterface::class, new class implements OwnerResolverInterface
        {
            public function resolve(): ?RecordReference
            {
                return null;
            }
        });
    });

    it('scopes SetDefaultAttributeSet updates to the same owner', function (): void {
        $ownerA = TestOwner::query()->create(['name' => 'Owner A']);
        $ownerB = TestOwner::query()->create(['name' => 'Owner B']);

        $ownerASet1 = OwnerContext::withOwner($ownerA, static function () use ($ownerA): AttributeSet {
            return AttributeSet::create([
                'owner_type' => $ownerA->getMorphClass(),
                'owner_id' => $ownerA->getKey(),
                'name' => 'Owner A Default',
                'code' => 'owner-a-default-' . Str::uuid(),
                'is_default' => true,
            ]);
        });

        $ownerASet2 = OwnerContext::withOwner($ownerA, static function () use ($ownerA): AttributeSet {
            return AttributeSet::create([
                'owner_type' => $ownerA->getMorphClass(),
                'owner_id' => $ownerA->getKey(),
                'name' => 'Owner A New Default',
                'code' => 'owner-a-new-default-' . Str::uuid(),
                'is_default' => false,
            ]);
        });

        $ownerBSet = OwnerContext::withOwner($ownerB, static function () use ($ownerB): AttributeSet {
            return AttributeSet::create([
                'owner_type' => $ownerB->getMorphClass(),
                'owner_id' => $ownerB->getKey(),
                'name' => 'Owner B Default',
                'code' => 'owner-b-default-' . Str::uuid(),
                'is_default' => true,
            ]);
        });

        OwnerContext::withOwner($ownerA, fn () => app(SetDefaultAttributeSet::class)->execute($ownerASet2));

        $ownerASet1 = OwnerContext::withOwner($ownerA, fn (): ?AttributeSet => $ownerASet1->refresh());
        $ownerASet2 = OwnerContext::withOwner($ownerA, fn (): ?AttributeSet => $ownerASet2->refresh());
        $ownerBSet = OwnerContext::withOwner($ownerB, fn (): ?AttributeSet => $ownerBSet->refresh());

        expect($ownerASet1?->is_default)->toBeFalse()
            ->and($ownerASet2?->is_default)->toBeTrue()
            ->and($ownerBSet?->is_default)->toBeTrue();
    });

    it('scopes SetDefaultAttributeSet updates to global sets when owner is null', function (): void {
        $owner = TestOwner::query()->create(['name' => 'Owned Owner']);

        $globalSet1 = OwnerContext::withOwner(null, static function (): AttributeSet {
            return AttributeSet::create([
                'name' => 'Global Default',
                'code' => 'global-default-' . Str::uuid(),
                'is_default' => true,
            ]);
        });

        $globalSet2 = OwnerContext::withOwner(null, static function (): AttributeSet {
            return AttributeSet::create([
                'name' => 'Global New Default',
                'code' => 'global-new-default-' . Str::uuid(),
                'is_default' => false,
            ]);
        });

        $ownedSet = OwnerContext::withOwner($owner, static function () use ($owner): AttributeSet {
            return AttributeSet::create([
                'owner_type' => $owner->getMorphClass(),
                'owner_id' => $owner->getKey(),
                'name' => 'Owned Default',
                'code' => 'owned-default-' . Str::uuid(),
                'is_default' => true,
            ]);
        });

        OwnerContext::withOwner(null, fn () => app(SetDefaultAttributeSet::class)->execute($globalSet2));

        $globalSet1 = OwnerContext::withOwner(null, fn (): ?AttributeSet => $globalSet1->refresh());
        $globalSet2 = OwnerContext::withOwner(null, fn (): ?AttributeSet => $globalSet2->refresh());
        $ownedSet = OwnerContext::withOwner($owner, fn (): ?AttributeSet => $ownedSet->refresh());

        expect($globalSet1?->is_default)->toBeFalse()
            ->and($globalSet2?->is_default)->toBeTrue()
            ->and($ownedSet?->is_default)->toBeTrue();
    });
});

it('preserves the existing default when the replacement update is cancelled', function (): void {
    config(['products.features.owner.enabled' => false]);

    $default = AttributeSet::query()->create([
        'name' => 'Current Default',
        'code' => 'current-default-' . Str::uuid(),
        'is_default' => true,
    ]);

    $candidate = AttributeSet::query()->create([
        'name' => 'Replacement Default',
        'code' => 'replacement-default-' . Str::uuid(),
        'is_default' => false,
    ]);

    AttributeSet::updating(static fn (AttributeSet $set): ?bool => $set->is($candidate) ? false : null);

    expect(fn () => app(SetDefaultAttributeSet::class)->execute($candidate))
        ->toThrow(RuntimeException::class, 'Default attribute set update was cancelled.');

    expect($default->fresh()->is_default)->toBeTrue()
        ->and($candidate->fresh()->is_default)->toBeFalse();
});

it('selects exactly one default through attribute set creation and editing', function (): void {
    config(['products.features.owner.enabled' => false]);

    $save = app(SaveAttributeSet::class);
    $first = $save->create(['name' => 'First', 'code' => 'first', 'is_default' => true]);
    $second = $save->create(['name' => 'Second', 'code' => 'second', 'is_default' => true]);

    expect($first->fresh()->is_default)->toBeFalse()
        ->and($second->is_default)->toBeTrue()
        ->and(AttributeSet::query()->default()->count())->toBe(1);

    $updated = $save->update($first, ['name' => 'Updated first', 'is_default' => true]);

    expect($updated->is_default)->toBeTrue()
        ->and($updated->name)->toBe('Updated first')
        ->and($second->fresh()->is_default)->toBeFalse()
        ->and(AttributeSet::query()->default()->count())->toBe(1);
});

it('rejects duplicate defaults at the database boundary', function (): void {
    config(['products.features.owner.enabled' => false]);

    AttributeSet::query()->create(['name' => 'First', 'code' => 'first', 'is_default' => true]);

    expect(fn () => AttributeSet::query()->create(['name' => 'Second', 'code' => 'second', 'is_default' => true]))
        ->toThrow(UniqueConstraintViolationException::class);
});
