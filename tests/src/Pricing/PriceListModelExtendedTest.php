<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Pricing\Actions\SavePrice;
use AIArmada\Pricing\Actions\SavePriceTier;
use AIArmada\Pricing\Models\Price;
use AIArmada\Pricing\Models\PriceList;
use AIArmada\Pricing\Models\PriceTier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OwenIt\Auditing\Contracts\Auditable;

describe('PriceList Model - Extended Tests', function (): void {
    it('is auditable using commerce audit trait', function (): void {
        $traits = class_uses_recursive(PriceList::class);

        expect($traits)->toContain(HasCommerceAudit::class)
            ->and(in_array(Auditable::class, class_implements(PriceList::class), true))->toBeTrue();
    });

    it('evaluates active flags and schedules on models and in the query scope', function (): void {
        $prefix = uniqid();
        $now = Carbon::now();
        $lists = [];

        foreach ([
            'inactive' => ['is_active' => false],
            'active' => [],
            'scheduled' => ['starts_at' => $now->copy()->subDay(), 'ends_at' => $now->copy()->addDay()],
            'future' => ['starts_at' => $now->copy()->addWeek()],
            'expired' => ['starts_at' => $now->copy()->subWeek(), 'ends_at' => $now->copy()->subDay()],
        ] as $state => $attributes) {
            $lists[$state] = PriceList::create(array_merge([
                'name' => $state,
                'slug' => $state . '-scope-' . $prefix,
                'currency' => 'MYR',
                'is_active' => true,
            ], $attributes));
        }

        expect($lists['inactive']->isActive())->toBeFalse()
            ->and($lists['active']->isActive())->toBeTrue()
            ->and($lists['scheduled']->isActive())->toBeTrue()
            ->and($lists['future']->isActive())->toBeFalse()
            ->and($lists['expired']->isActive())->toBeFalse();

        $activeIds = PriceList::where('slug', 'like', "%-scope-{$prefix}")->active()->pluck('id')->all();

        expect($activeIds)->toHaveCount(2)
            ->toContain($lists['active']->id, $lists['scheduled']->id);
    });

    describe('scopes', function (): void {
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
                ->and($defaults->first()->name)->toBe('Default')
                ->and($defaults->first()->currency)->toBe('MYR')
                ->and($defaults->first()->is_default)->toBeTrue();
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
                'priceable_id' => (string) Str::uuid(),
                'amount' => 5000,
                'currency' => 'MYR',
            ])->id;

            $tierId = PriceTier::create([
                'price_list_id' => $priceList->id,
                'tierable_type' => 'TestProduct',
                'tierable_id' => (string) Str::uuid(),
                'min_quantity' => 10,
                'amount' => 900,
                'currency' => 'MYR',
            ])->id;

            $secondPriceId = Price::create([
                'price_list_id' => $priceList->id,
                'priceable_type' => 'TestProduct',
                'priceable_id' => (string) Str::uuid(),
                'amount' => 6000,
                'currency' => 'MYR',
            ])->id;

            expect($priceList->prices->modelKeys())->toHaveCount(2)->toContain($priceId, $secondPriceId)
                ->and($priceList->tiers->modelKeys())->toBe([$tierId]);

            $priceList->delete();

            expect(Price::find($priceId))->toBeNull()
                ->and(Price::find($secondPriceId))->toBeNull()
                ->and(PriceTier::find($tierId))->toBeNull();
        });
    });

    it('has the expected price list defaults', function (): void {
        $priceList = new PriceList;

        expect($priceList->priority)->toBe(0)
            ->and($priceList->is_default)->toBeFalse()
            ->and($priceList->is_active)->toBeTrue()
            ->and($priceList->getTable())->toBe(config('pricing.database.tables.price_lists', 'price_lists'));
    });

    describe('forOwner scope', function (): void {
        it('returns all records when owner feature is disabled', function (): void {
            config(['pricing.owner.enabled' => false]);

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
            config(['pricing.owner.enabled' => true]);

            $prefix = uniqid();

            OwnerContext::withOwner(null, static fn () => PriceList::query()->create([
                'name' => 'Global List',
                'slug' => "global-{$prefix}",
                'currency' => 'MYR',
                'is_active' => true,
            ]));

            $otherOwner = new class extends Model
            {
                public $incrementing = false;

                protected $keyType = 'string';
            };
            $otherOwner->id = '01920000-0000-7000-8000-000000002201';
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
            config(['pricing.owner.enabled' => true]);
            config(['pricing.owner.include_global' => true]);

            $prefix = uniqid();
            $ownerId = (string) Str::uuid();

            $owner = new class extends Model
            {
                public $incrementing = false;

                protected $keyType = 'string';
            };
            $owner->id = $ownerId;
            $owner->setTable('stores');

            OwnerContext::withOwner(null, static fn () => PriceList::query()->create([
                'name' => 'Global List',
                'slug' => "global-{$prefix}",
                'currency' => 'MYR',
                'is_active' => true,
            ]));

            OwnerContext::withOwner($owner, static fn () => PriceList::query()->create([
                'name' => 'Owned List',
                'slug' => "owned-{$prefix}",
                'currency' => 'MYR',
                'is_active' => true,
            ]));

            $otherOwner = new class extends Model
            {
                public $incrementing = false;

                protected $keyType = 'string';
            };
            $otherOwner->id = (string) Str::uuid();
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
            config(['pricing.owner.enabled' => true]);

            $prefix = uniqid();
            $ownerId = (string) Str::uuid();

            $owner = new class extends Model
            {
                public $incrementing = false;

                protected $keyType = 'string';
            };
            $owner->id = $ownerId;
            $owner->setTable('stores');

            OwnerContext::withOwner(null, static fn () => PriceList::query()->create([
                'name' => 'Global List',
                'slug' => "global-{$prefix}",
                'currency' => 'MYR',
                'is_active' => true,
            ]));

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
            config(['pricing.owner.enabled' => true]);

            $prefix = uniqid();

            OwnerContext::withOwner(null, static fn () => PriceList::query()->create([
                'name' => 'Global List',
                'slug' => "global-{$prefix}",
                'currency' => 'MYR',
                'is_active' => true,
            ]));

            $otherOwner = new class extends Model
            {
                public $incrementing = false;

                protected $keyType = 'string';
            };
            $otherOwner->id = (string) Str::uuid();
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
    config(['pricing.owner.enabled' => false]);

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
    config(['pricing.owner.enabled' => false]);

    $list = PriceList::query()->create([
        'name' => 'Protected List',
        'slug' => 'protected-list-' . uniqid(),
    ]);

    $price = Price::query()->create([
        'price_list_id' => $list->id,
        'priceable_type' => 'TestProduct',
        'priceable_id' => (string) Str::uuid(),
        'amount' => 5000,
    ]);

    $tier = PriceTier::query()->create([
        'price_list_id' => $list->id,
        'tierable_type' => 'TestProduct',
        'tierable_id' => (string) Str::uuid(),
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
    config(['pricing.owner.enabled' => false]);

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
    config(['pricing.owner.enabled' => false]);

    $list = PriceList::query()->create(['name' => 'Protected List', 'slug' => 'protected-deletion-list']);
    $price = Price::query()->create([
        'price_list_id' => $list->id,
        'priceable_type' => 'TestProduct',
        'priceable_id' => '01920000-0000-7000-8000-000000002202',
        'amount' => 5000,
    ]);
    $tier = PriceTier::query()->create([
        'price_list_id' => $list->id,
        'tierable_type' => 'TestProduct',
        'tierable_id' => '01920000-0000-7000-8000-000000002203',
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
