<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Promotions\Enums\PromotionType;
use AIArmada\Promotions\Models\Promotion;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

describe('Promotion Model - Extended Tests', function (): void {

    describe('isActive', function (): void {
        it('returns false when is_active is false', function (): void {
            $promotion = Promotion::create([
                'name' => 'Inactive Promo',
                'type' => PromotionType::Percentage,
                'discount_value' => 20,
                'is_active' => false,
            ]);

            expect($promotion->isActive())->toBeFalse();
        });

        it('returns true when is_active is true and no restrictions', function (): void {
            $promotion = Promotion::create([
                'name' => 'Active Promo',
                'type' => PromotionType::Percentage,
                'discount_value' => 20,
                'is_active' => true,
            ]);

            expect($promotion->isActive())->toBeTrue();
        });

        it('returns false when before start date', function (): void {
            $promotion = Promotion::create([
                'name' => 'Future Promo',
                'type' => PromotionType::Percentage,
                'discount_value' => 20,
                'is_active' => true,
                'starts_at' => Carbon::now()->addWeek(),
            ]);

            expect($promotion->isActive())->toBeFalse();
        });

        it('returns false when after end date', function (): void {
            $promotion = Promotion::create([
                'name' => 'Expired Promo',
                'type' => PromotionType::Percentage,
                'discount_value' => 20,
                'is_active' => true,
                'starts_at' => Carbon::now()->subWeek(),
                'ends_at' => Carbon::now()->subDay(),
            ]);

            expect($promotion->isActive())->toBeFalse();
        });

        it('returns true when within date range', function (): void {
            $promotion = Promotion::create([
                'name' => 'Current Promo',
                'type' => PromotionType::Percentage,
                'discount_value' => 20,
                'is_active' => true,
                'starts_at' => Carbon::now()->subDay(),
                'ends_at' => Carbon::now()->addDay(),
            ]);

            expect($promotion->isActive())->toBeTrue();
        });

        it('returns false when usage limit reached', function (): void {
            $promotion = Promotion::create([
                'name' => 'Limited Promo',
                'type' => PromotionType::Percentage,
                'discount_value' => 20,
                'is_active' => true,
                'usage_limit' => 10,
            ]);

            $promotion->forceFill(['usage_count' => 10])->save();

            expect($promotion->isActive())->toBeFalse();
        });

        it('returns true when usage limit not reached', function (): void {
            $promotion = Promotion::create([
                'name' => 'Available Promo',
                'type' => PromotionType::Percentage,
                'discount_value' => 20,
                'is_active' => true,
                'usage_limit' => 10,
            ]);

            $promotion->forceFill(['usage_count' => 5])->save();

            expect($promotion->isActive())->toBeTrue();
        });
    });

    describe('calculateDiscount', function (): void {
        it('calculates percentage discount correctly', function (): void {
            $promotion = new Promotion([
                'type' => PromotionType::Percentage,
                'discount_value' => 20,
            ]);

            expect($promotion->calculateDiscount(10000))->toBe(2000);
            expect($promotion->calculateDiscount(5000))->toBe(1000);
            expect($promotion->calculateDiscount(1))->toBe(0);
        });

        it('caps percentage discounts at the price', function (): void {
            $promotion = new Promotion([
                'type' => PromotionType::Percentage,
                'discount_value' => 150,
            ]);

            expect($promotion->calculateDiscount(10000))->toBe(10000);
        });

        it('rounds percentage discounts with integer half-up math', function (): void {
            $promotion = new Promotion([
                'type' => PromotionType::Percentage,
                'discount_value' => 10,
            ]);

            expect($promotion->calculateDiscount(5))->toBe(1)
                ->and($promotion->calculateDiscount(999))->toBe(100);
        });

        it('calculates fixed discount correctly', function (): void {
            $promotion = new Promotion([
                'type' => PromotionType::Fixed,
                'discount_value' => 1500,
            ]);

            expect($promotion->calculateDiscount(10000))->toBe(1500);
            expect($promotion->calculateDiscount(20000))->toBe(1500);
            expect($promotion->calculateDiscount(1000))->toBe(1000);
        });
    });

    describe('incrementUsage', function (): void {
        it('increments usage count', function (): void {
            $promotion = Promotion::create([
                'name' => 'Usage Test',
                'type' => PromotionType::Percentage,
                'discount_value' => 10,
                'is_active' => true,
                'usage_count' => 0,
            ]);

            expect($promotion->incrementUsage())->toBe($promotion)
                ->and($promotion->fresh()->usage_count)->toBe(1);
        });
    });

    describe('hasRemainingUsage', function (): void {
        it('returns true when no usage limit', function (): void {
            $promotion = new Promotion([
                'type' => PromotionType::Percentage,
                'discount_value' => 10,
                'usage_limit' => null,
            ]);

            $promotion->usage_count = 1000;

            expect($promotion->hasRemainingUsage())->toBeTrue();
        });

        it('returns true when under limit', function (): void {
            $promotion = new Promotion([
                'type' => PromotionType::Percentage,
                'discount_value' => 10,
                'usage_limit' => 100,
            ]);

            $promotion->usage_count = 50;

            expect($promotion->hasRemainingUsage())->toBeTrue();
        });

        it('returns false when at limit', function (): void {
            $promotion = new Promotion([
                'type' => PromotionType::Percentage,
                'discount_value' => 10,
                'usage_limit' => 100,
            ]);

            $promotion->usage_count = 100;

            expect($promotion->hasRemainingUsage())->toBeFalse();
        });

        it('returns false when over limit', function (): void {
            $promotion = new Promotion([
                'type' => PromotionType::Percentage,
                'discount_value' => 10,
                'usage_limit' => 100,
            ]);

            $promotion->usage_count = 101;

            expect($promotion->hasRemainingUsage())->toBeFalse();
        });
    });

    describe('scopes', function (): void {
        it('filters active promotions', function (): void {
            $prefix = uniqid();

            Promotion::create([
                'name' => "Active-{$prefix}",
                'type' => PromotionType::Percentage,
                'discount_value' => 10,
                'is_active' => true,
            ]);

            Promotion::create([
                'name' => "Inactive-{$prefix}",
                'type' => PromotionType::Percentage,
                'discount_value' => 10,
                'is_active' => false,
            ]);

            Promotion::create([
                'name' => "Future-{$prefix}",
                'type' => PromotionType::Percentage,
                'discount_value' => 10,
                'is_active' => true,
                'starts_at' => Carbon::now()->addWeek(),
            ]);

            Promotion::create([
                'name' => "Expired-{$prefix}",
                'type' => PromotionType::Percentage,
                'discount_value' => 10,
                'is_active' => true,
                'ends_at' => Carbon::now()->subDay(),
            ]);

            $limitReached = Promotion::create([
                'name' => "LimitReached-{$prefix}",
                'type' => PromotionType::Percentage,
                'discount_value' => 10,
                'is_active' => true,
                'usage_limit' => 10,
            ]);

            $limitReached->forceFill(['usage_count' => 10])->save();

            $active = Promotion::where('name', 'like', "%-{$prefix}")->active()->get();

            expect($active)->toHaveCount(1)
                ->and($active->first()->name)->toBe("Active-{$prefix}");
        });
    });

    it('has the expected promotion defaults', function (): void {
        $promotion = new Promotion;

        expect($promotion->type)->toBe(PromotionType::Percentage)
            ->and($promotion->priority)->toBe(0)
            ->and($promotion->is_stackable)->toBeFalse()
            ->and($promotion->is_active)->toBeTrue()
            ->and($promotion->usage_count)->toBe(0)
            ->and($promotion->getTable())->toBe(config('promotions.database.tables.promotions', 'promotions'));
    });

    describe('casts', function (): void {

        it('casts conditions to array', function (): void {
            $conditions = [
                'mode' => 'all',
                'rules' => [
                    [
                        'type' => 'cart_value',
                        'operator' => '>=',
                        'value' => 5000,
                    ],
                ],
            ];

            $promotion = Promotion::create([
                'name' => 'Conditions Test',
                'type' => 'percentage',
                'discount_value' => 10,
                'is_active' => true,
                'conditions' => $conditions,
            ]);

            $promotion->refresh();

            expect($promotion->type)->toBe(PromotionType::Percentage)
                ->and($promotion->conditions)->toEqual($conditions);
        });

        it('rejects invalid targeting conditions payload', function (): void {
            expect(
                fn () => Promotion::create([
                    'name' => 'Invalid Conditions Test',
                    'type' => PromotionType::Percentage,
                    'discount_value' => 10,
                    'is_active' => true,
                    'conditions' => ['min_quantity' => 5],
                ])
            )->toThrow(InvalidArgumentException::class, 'Invalid promotion conditions');
        });

        it('casts dates correctly', function (): void {
            $promotion = Promotion::create([
                'name' => 'Date Cast Test',
                'type' => PromotionType::Percentage,
                'discount_value' => 10,
                'is_active' => true,
                'starts_at' => '2024-01-01 00:00:00',
                'ends_at' => '2024-12-31 23:59:59',
            ]);

            expect($promotion->starts_at)->toBeInstanceOf(CarbonImmutable::class)
                ->and($promotion->ends_at)->toBeInstanceOf(CarbonImmutable::class);
        });
    });

    describe('forOwner scope', function (): void {
        it('returns all records when owner feature is disabled', function (): void {
            config(['promotions.owner.enabled' => false]);

            $prefix = uniqid();

            Promotion::create([
                'name' => "Test1-{$prefix}",
                'type' => PromotionType::Percentage,
                'discount_value' => 10,
                'is_active' => true,
            ]);

            Promotion::create([
                'name' => "Test2-{$prefix}",
                'type' => PromotionType::Percentage,
                'discount_value' => 10,
                'is_active' => true,
            ]);

            $promotions = Promotion::where('name', 'like', "Test%-{$prefix}")->forOwner(null)->get();

            expect($promotions)->toHaveCount(2);
        });

        it('returns global records when no owner provided and feature enabled', function (): void {
            config(['promotions.owner.enabled' => true]);

            $prefix = uniqid();

            OwnerContext::withOwner(null, static fn () => Promotion::query()->create([
                'name' => "Global-{$prefix}",
                'type' => PromotionType::Percentage,
                'discount_value' => 10,
                'is_active' => true,
            ]));

            $otherOwner = new class extends Model
            {
                public $incrementing = false;

                protected $keyType = 'string';
            };
            $otherOwner->id = '11111111-1111-4111-8111-000000000001';
            $otherOwner->setTable('stores');

            OwnerContext::withOwner($otherOwner, static fn () => Promotion::query()->create([
                'name' => "Owned-{$prefix}",
                'type' => PromotionType::Percentage,
                'discount_value' => 10,
                'is_active' => true,
            ]));

            $promotions = Promotion::where('name', 'like', "%-{$prefix}")->forOwner(null)->get();

            expect($promotions)->toHaveCount(1)
                ->and($promotions->first()->name)->toBe("Global-{$prefix}");
        });

        it('returns owned and global records when owner provided with includeGlobal true', function (): void {
            config(['promotions.owner.enabled' => true]);
            config(['promotions.owner.include_global' => true]);

            $prefix = uniqid();
            $ownerId = (string) Str::uuid();

            $owner = new class extends Model
            {
                public $incrementing = false;

                protected $keyType = 'string';
            };
            $owner->id = $ownerId;
            $owner->setTable('stores');

            OwnerContext::withOwner(null, static fn () => Promotion::query()->create([
                'name' => "Global-{$prefix}",
                'type' => PromotionType::Percentage,
                'discount_value' => 10,
                'is_active' => true,
            ]));

            OwnerContext::withOwner($owner, static fn () => Promotion::query()->create([
                'name' => "Owned-{$prefix}",
                'type' => PromotionType::Percentage,
                'discount_value' => 10,
                'is_active' => true,
            ]));

            $otherOwner = new class extends Model
            {
                public $incrementing = false;

                protected $keyType = 'string';
            };
            $otherOwner->id = (string) Str::uuid();
            $otherOwner->setTable('stores');

            OwnerContext::withOwner($otherOwner, static fn () => Promotion::query()->create([
                'name' => "Other-{$prefix}",
                'type' => PromotionType::Percentage,
                'discount_value' => 10,
                'is_active' => true,
            ]));

            $promotions = Promotion::where('name', 'like', "%-{$prefix}")->forOwner($owner, true)->get();

            expect($promotions)->toHaveCount(2);
        });

        it('returns only owned records when includeGlobal is false', function (): void {
            config(['promotions.owner.enabled' => true]);

            $prefix = uniqid();
            $ownerId = (string) Str::uuid();

            $owner = new class extends Model
            {
                public $incrementing = false;

                protected $keyType = 'string';
            };
            $owner->id = $ownerId;
            $owner->setTable('stores');

            OwnerContext::withOwner(null, static fn () => Promotion::query()->create([
                'name' => "Global-{$prefix}",
                'type' => PromotionType::Percentage,
                'discount_value' => 10,
                'is_active' => true,
            ]));

            OwnerContext::withOwner($owner, static fn () => Promotion::query()->create([
                'name' => "Owned-{$prefix}",
                'type' => PromotionType::Percentage,
                'discount_value' => 10,
                'is_active' => true,
            ]));

            $promotions = Promotion::where('name', 'like', "%-{$prefix}")->forOwner($owner, false)->get();

            expect($promotions)->toHaveCount(1)
                ->and($promotions->first()->name)->toBe("Owned-{$prefix}");
        });

        it('returns only global records when no owner provided and includeGlobal false', function (): void {
            config(['promotions.owner.enabled' => true]);

            $prefix = uniqid();

            OwnerContext::withOwner(null, static fn () => Promotion::query()->create([
                'name' => "Global-{$prefix}",
                'type' => PromotionType::Percentage,
                'discount_value' => 10,
                'is_active' => true,
            ]));

            $otherOwner = new class extends Model
            {
                public $incrementing = false;

                protected $keyType = 'string';
            };
            $otherOwner->id = (string) Str::uuid();
            $otherOwner->setTable('stores');

            OwnerContext::withOwner($otherOwner, static fn () => Promotion::query()->create([
                'name' => "Owned-{$prefix}",
                'type' => PromotionType::Percentage,
                'discount_value' => 10,
                'is_active' => true,
            ]));

            $promotions = Promotion::where('name', 'like', "%-{$prefix}")->forOwner(null, false)->get();

            expect($promotions)->toHaveCount(1)
                ->and($promotions->first()->name)->toBe("Global-{$prefix}");
        });
    });
});
