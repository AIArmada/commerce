<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Pricing\Actions\SavePrice;
use AIArmada\Pricing\Actions\SavePriceTier;
use AIArmada\Pricing\Models\Price;
use AIArmada\Pricing\Models\PriceList;
use AIArmada\Pricing\Models\PriceTier;
use AIArmada\Pricing\Tests\Concerns\EnsuresPricingSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use OwenIt\Auditing\Contracts\Auditable;

uses(EnsuresPricingSchema::class);

beforeEach(function (): void {
    $this->ensurePricingSchema();
});

describe('PriceList Model - Extended Tests', function (): void {
    it('is auditable using commerce audit trait', function (): void {
        $traits = class_uses_recursive(PriceList::class);

        expect($traits)->toContain(HasCommerceAudit::class)
            ->and(in_array(Auditable::class, class_implements(PriceList::class), true))->toBeTrue();
    });

    describe('getTable', function (): void {
        it('returns configured table name', function (): void {
            $priceList = new PriceList;

            expect($priceList->getTable())->toBe(config('pricing.database.tables.price_lists', 'price_lists'));
        });
    });

    describe('isActive', function (): void {
        it('returns false when is_active is false', function (): void {
            $priceList = PriceList::create([
                'name' => 'Inactive List',
                'slug' => 'inactive-' . uniqid(),
                'currency' => 'MYR',
                'is_active' => false,
            ]);

            expect($priceList->isActive())->toBeFalse();
        });

        it('returns true when is_active is true and no date restrictions', function (): void {
            $priceList = PriceList::create([
                'name' => 'Active List',
                'slug' => 'active-' . uniqid(),
                'currency' => 'MYR',
                'is_active' => true,
            ]);

            expect($priceList->isActive())->toBeTrue();
        });

        it('returns true when within date range', function (): void {
            $priceList = PriceList::create([
                'name' => 'Scheduled List',
                'slug' => 'scheduled-' . uniqid(),
                'currency' => 'MYR',
                'is_active' => true,
                'starts_at' => Carbon::now()->subDay(),
                'ends_at' => Carbon::now()->addDay(),
            ]);

            expect($priceList->isActive())->toBeTrue();
        });

        it('returns false when before start date', function (): void {
            $priceList = PriceList::create([
                'name' => 'Future List',
                'slug' => 'future-' . uniqid(),
                'currency' => 'MYR',
                'is_active' => true,
                'starts_at' => Carbon::now()->addWeek(),
            ]);

            expect($priceList->isActive())->toBeFalse();
        });

        it('returns false when after end date', function (): void {
            $priceList = PriceList::create([
                'name' => 'Expired List',
                'slug' => 'expired-' . uniqid(),
                'currency' => 'MYR',
                'is_active' => true,
                'starts_at' => Carbon::now()->subWeek(),
                'ends_at' => Carbon::now()->subDay(),
            ]);

            expect($priceList->isActive())->toBeFalse();
        });
    });

    describe('scopes', function (): void {
        it('filters active price lists', function (): void {
            $prefix = uniqid();

            PriceList::create([
                'name' => 'Active',
                'slug' => "active-scope-{$prefix}",
                'currency' => 'MYR',
                'is_active' => true,
            ]);

            PriceList::create([
                'name' => 'Inactive',
                'slug' => "inactive-scope-{$prefix}",
                'currency' => 'MYR',
                'is_active' => false,
            ]);

            PriceList::create([
                'name' => 'Future',
                'slug' => "future-scope-{$prefix}",
                'currency' => 'MYR',
                'is_active' => true,
                'starts_at' => Carbon::now()->addWeek(),
            ]);

            $active = PriceList::where('slug', 'like', "%-scope-{$prefix}")->active()->get();

            expect($active)->toHaveCount(1)
                ->and($active->first()->name)->toBe('Active');
        });

        it('filters default price lists', function (): void {
            $prefix = uniqid();

            PriceList::create([
                'name' => 'Default',
                'slug' => "default-scope-{$prefix}",
                'currency' => 'MYR',
                'is_default' => true,
                'is_active' => true,
            ]);

            PriceList::create([
                'name' => 'Non-Default',
                'slug' => "non-default-scope-{$prefix}",
                'currency' => 'MYR',
                'is_default' => false,
                'is_active' => true,
            ]);

            $defaults = PriceList::where('slug', 'like', "%-scope-{$prefix}")->default()->get();

            expect($defaults)->toHaveCount(1)
                ->and($defaults->first()->name)->toBe('Default');
        });

    });

    describe('relationships', function (): void {
        it('has many prices', function (): void {
            $priceList = PriceList::create([
                'name' => 'List With Prices',
                'slug' => 'with-prices-' . uniqid(),
                'currency' => 'MYR',
                'is_active' => true,
            ]);

            Price::create([
                'price_list_id' => $priceList->id,
                'priceable_type' => 'TestProduct',
                'priceable_id' => 'prod-1-' . uniqid(),
                'amount' => 5000,
                'currency' => 'MYR',
            ]);

            Price::create([
                'price_list_id' => $priceList->id,
                'priceable_type' => 'TestProduct',
                'priceable_id' => 'prod-2-' . uniqid(),
                'amount' => 6000,
                'currency' => 'MYR',
            ]);

            expect($priceList->prices)->toHaveCount(2);
        });

        it('has many tiers', function (): void {
            $priceList = PriceList::create([
                'name' => 'List With Tiers',
                'slug' => 'with-tiers-' . uniqid(),
                'currency' => 'MYR',
                'is_active' => true,
            ]);

            PriceTier::create([
                'price_list_id' => $priceList->id,
                'tierable_type' => 'TestProduct',
                'tierable_id' => 'prod-tier-' . uniqid(),
                'min_quantity' => 10,
                'amount' => 900,
                'currency' => 'MYR',
            ]);

            expect($priceList->tiers)->toHaveCount(1);
        });
    });

    describe('cascades', function (): void {
        it('deletes related prices and tiers on delete', function (): void {
            $priceList = PriceList::create([
                'name' => 'To Delete',
                'slug' => 'to-delete-' . uniqid(),
                'currency' => 'MYR',
                'is_active' => true,
            ]);

            $priceId = Price::create([
                'price_list_id' => $priceList->id,
                'priceable_type' => 'TestProduct',
                'priceable_id' => 'del-prod-' . uniqid(),
                'amount' => 5000,
                'currency' => 'MYR',
            ])->id;

            $tierId = PriceTier::create([
                'price_list_id' => $priceList->id,
                'tierable_type' => 'TestProduct',
                'tierable_id' => 'del-tier-' . uniqid(),
                'min_quantity' => 10,
                'amount' => 900,
                'currency' => 'MYR',
            ])->id;

            $priceList->delete();

            expect(Price::find($priceId))->toBeNull()
                ->and(PriceTier::find($tierId))->toBeNull();
        });
    });

    describe('default attributes', function (): void {
        it('has default priority of 0', function (): void {
            $priceList = new PriceList;

            expect($priceList->priority)->toBe(0);
        });

        it('has default is_default of false', function (): void {
            $priceList = new PriceList;

            expect($priceList->is_default)->toBeFalse();
        });

        it('has default is_active of true', function (): void {
            $priceList = new PriceList;

            expect($priceList->is_active)->toBeTrue();
        });
    });

    describe('forOwner scope', function (): void {
        it('returns all records when owner feature is disabled', function (): void {
            config(['pricing.features.owner.enabled' => false]);

            $prefix = uniqid();

            PriceList::create([
                'name' => 'Test List 1',
                'slug' => "test1-{$prefix}",
                'currency' => 'MYR',
                'is_active' => true,
            ]);

            PriceList::create([
                'name' => 'Test List 2',
                'slug' => "test2-{$prefix}",
                'currency' => 'MYR',
                'is_active' => true,
            ]);

            $lists = PriceList::where('slug', 'like', "test%-{$prefix}")->forOwner(null)->get();

            expect($lists)->toHaveCount(2);
        });

        it('returns global records when no owner provided and feature enabled', function (): void {
            config(['pricing.features.owner.enabled' => true]);

            $prefix = uniqid();

            // Global record (no owner)
            OwnerContext::withOwner(null, static fn () => PriceList::query()->create([
                'name' => 'Global List',
                'slug' => "global-{$prefix}",
                'currency' => 'MYR',
                'is_active' => true,
            ]));

            // Owned record
            $otherOwner = new class extends Model
            {
                public $incrementing = false;

                protected $keyType = 'string';
            };
            $otherOwner->id = 'store-123';
            $otherOwner->setTable('stores');

            OwnerContext::withOwner($otherOwner, static fn () => PriceList::query()->create([
                'name' => 'Owned List',
                'slug' => "owned-{$prefix}",
                'currency' => 'MYR',
                'is_active' => true,
            ]));

            $lists = PriceList::where('slug', 'like', "%-{$prefix}")->forOwner(null)->get();

            expect($lists)->toHaveCount(1)
                ->and($lists->first()->name)->toBe('Global List');
        });

        it('returns owned and global records when owner provided with includeGlobal true', function (): void {
            config(['pricing.features.owner.enabled' => true]);
            config(['pricing.features.owner.include_global' => true]);

            $prefix = uniqid();
            $ownerId = 'owner-' . uniqid();

            // Create a mock owner model
            $owner = new class extends Model
            {
                public $incrementing = false;

                protected $keyType = 'string';
            };
            $owner->id = $ownerId;
            $owner->setTable('stores');

            // Global record
            OwnerContext::withOwner(null, static fn () => PriceList::query()->create([
                'name' => 'Global List',
                'slug' => "global-{$prefix}",
                'currency' => 'MYR',
                'is_active' => true,
            ]));

            // Owned record matching owner
            OwnerContext::withOwner($owner, static fn () => PriceList::query()->create([
                'name' => 'Owned List',
                'slug' => "owned-{$prefix}",
                'currency' => 'MYR',
                'is_active' => true,
            ]));

            // Different owner
            $otherOwner = new class extends Model
            {
                public $incrementing = false;

                protected $keyType = 'string';
            };
            $otherOwner->id = 'other-store-' . uniqid();
            $otherOwner->setTable('stores');

            OwnerContext::withOwner($otherOwner, static fn () => PriceList::query()->create([
                'name' => 'Other Owner List',
                'slug' => "other-{$prefix}",
                'currency' => 'MYR',
                'is_active' => true,
            ]));

            $lists = PriceList::where('slug', 'like', "%-{$prefix}")->forOwner($owner, true)->get();

            expect($lists)->toHaveCount(2);
        });

        it('returns only owned records when includeGlobal is false', function (): void {
            config(['pricing.features.owner.enabled' => true]);

            $prefix = uniqid();
            $ownerId = 'owner-' . uniqid();

            // Create a mock owner model
            $owner = new class extends Model
            {
                public $incrementing = false;

                protected $keyType = 'string';
            };
            $owner->id = $ownerId;
            $owner->setTable('stores');

            // Global record
            OwnerContext::withOwner(null, static fn () => PriceList::query()->create([
                'name' => 'Global List',
                'slug' => "global-{$prefix}",
                'currency' => 'MYR',
                'is_active' => true,
            ]));

            // Owned record matching owner
            OwnerContext::withOwner($owner, static fn () => PriceList::query()->create([
                'name' => 'Owned List',
                'slug' => "owned-{$prefix}",
                'currency' => 'MYR',
                'is_active' => true,
            ]));

            $lists = PriceList::where('slug', 'like', "%-{$prefix}")->forOwner($owner, false)->get();

            expect($lists)->toHaveCount(1)
                ->and($lists->first()->name)->toBe('Owned List');
        });

        it('returns only global records when no owner provided and includeGlobal false', function (): void {
            config(['pricing.features.owner.enabled' => true]);

            $prefix = uniqid();

            // Global record
            OwnerContext::withOwner(null, static fn () => PriceList::query()->create([
                'name' => 'Global List',
                'slug' => "global-{$prefix}",
                'currency' => 'MYR',
                'is_active' => true,
            ]));

            // Owned record
            $otherOwner = new class extends Model
            {
                public $incrementing = false;

                protected $keyType = 'string';
            };
            $otherOwner->id = 'store-' . uniqid();
            $otherOwner->setTable('stores');

            OwnerContext::withOwner($otherOwner, static fn () => PriceList::query()->create([
                'name' => 'Owned List',
                'slug' => "owned-{$prefix}",
                'currency' => 'MYR',
                'is_active' => true,
            ]));

            $lists = PriceList::where('slug', 'like', "%-{$prefix}")->forOwner(null, false)->get();

            expect($lists)->toHaveCount(1)
                ->and($lists->first()->name)->toBe('Global List');
        });
    });
});

it('rolls back default demotion when a later saving listener cancels a price list write', function (): void {
    config(['pricing.features.owner.enabled' => false]);

    $default = PriceList::query()->create([
        'name' => 'Existing Default',
        'slug' => 'existing-default-' . uniqid(),
        'currency' => 'MYR',
        'is_default' => true,
    ]);

    $candidate = PriceList::query()->create([
        'name' => 'Candidate Default',
        'slug' => 'candidate-default-' . uniqid(),
        'currency' => 'MYR',
    ]);

    PriceList::saving(static fn (PriceList $list): ?bool => $list->is($candidate) ? false : null);

    $candidate->is_default = true;

    expect($candidate->save())->toBeFalse()
        ->and($default->fresh()->is_default)->toBeTrue()
        ->and($candidate->fresh()->is_default)->toBeFalse();
});

it('rolls back child deletion when a later deleting listener cancels a price list write', function (): void {
    config(['pricing.features.owner.enabled' => false]);

    $list = PriceList::query()->create([
        'name' => 'Protected List',
        'slug' => 'protected-list-' . uniqid(),
    ]);

    $price = Price::query()->create([
        'price_list_id' => $list->id,
        'priceable_type' => 'TestProduct',
        'priceable_id' => 'protected-price-' . uniqid(),
        'amount' => 5000,
    ]);

    $tier = PriceTier::query()->create([
        'price_list_id' => $list->id,
        'tierable_type' => 'TestProduct',
        'tierable_id' => 'protected-tier-' . uniqid(),
        'amount' => 4000,
        'min_quantity' => 10,
    ]);

    PriceList::deleting(static fn (PriceList $record): ?bool => $record->is($list) ? false : null);

    expect($list->delete())->toBeFalse()
        ->and(PriceList::query()->find($list->id))->not->toBeNull()
        ->and(Price::query()->find($price->id))->not->toBeNull()
        ->and(PriceTier::query()->find($tier->id))->not->toBeNull();
});

it('rejects an inverted price-list schedule without demoting the current default', function (): void {
    config(['pricing.features.owner.enabled' => false]);

    $existing = PriceList::query()->create([
        'name' => 'Existing Default',
        'slug' => 'existing-schedule-default',
        'currency' => 'MYR',
        'is_default' => true,
    ]);

    expect(fn () => PriceList::query()->create([
        'name' => 'Invalid Default',
        'slug' => 'invalid-schedule-default',
        'currency' => 'MYR',
        'is_default' => true,
        'starts_at' => Carbon::now()->addDay(),
        'ends_at' => Carbon::now()->subDay(),
    ]))->toThrow(InvalidArgumentException::class, 'Price list starts_at must not be after ends_at.');

    expect($existing->fresh()->is_default)->toBeTrue()
        ->and(PriceList::query()->where('slug', 'invalid-schedule-default')->exists())->toBeFalse();
});

it('rolls back side effects when a price or tier deletion is cancelled', function (string $type): void {
    config(['pricing.features.owner.enabled' => false]);

    $list = PriceList::query()->create(['name' => 'Protected List', 'slug' => 'protected-deletion-list']);
    $price = Price::query()->create([
        'price_list_id' => $list->id,
        'priceable_type' => 'TestProduct',
        'priceable_id' => 'protected-deletion-price',
        'amount' => 5000,
    ]);
    $tier = PriceTier::query()->create([
        'price_list_id' => $list->id,
        'tierable_type' => 'TestProduct',
        'tierable_id' => 'protected-deletion-tier',
        'amount' => 4000,
        'min_quantity' => 10,
    ]);

    $record = $type === 'price' ? $price : $tier;

    $record::deleting(static function (Model $candidate) use ($record, $list): ?bool {
        if (! $candidate->is($record)) {
            return null;
        }

        DB::table($list->getTable())->where('id', $list->id)->update(['name' => 'Cancelled change']);

        return false;
    });

    expect(fn () => $type === 'price'
        ? app(SavePrice::class)->delete($price)
        : app(SavePriceTier::class)->delete($tier))
        ->toThrow(RuntimeException::class, 'Pricing record deletion was cancelled.');

    expect($record->fresh())->not->toBeNull()
        ->and($list->fresh()->name)->toBe('Protected List');
})->with(['price', 'tier']);
