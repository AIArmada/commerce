<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Exceptions\NoCurrentOwnerException;
use AIArmada\CommerceSupport\Support\CanonicalJson;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Promotions\Actions\IssueVouchersFromPromotion;
use AIArmada\Promotions\Enums\PromotionType;
use AIArmada\Promotions\Models\Promotion;
use AIArmada\Vouchers\Data\VoucherData;
use AIArmada\Vouchers\Data\VoucherType;
use AIArmada\Vouchers\Features\Lifecycle\Api\VoucherCatalog;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Runtime\VoucherServiceInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;

it('issues one-time vouchers linked to the source promotion', function (): void {
    $owner = new class extends Model
    {
        public $incrementing = false;

        protected $keyType = 'string';
    };
    $owner->id = '01920000-0000-7000-8000-000000000805';
    $owner->setTable('stores');

    $promotion = OwnerContext::withOwner($owner, function () use ($owner): Promotion {
        $promotion = new Promotion([
            'name' => 'Launch 10',
            'code' => 'LAUNCH10',
            'type' => PromotionType::Percentage,
            'discount_value' => 10,
            'is_active' => true,
            'conditions' => [
                'mode' => 'all',
                'rules' => [
                    ['type' => 'cart_value', 'operator' => '>=', 'value' => 5000],
                ],
            ],
        ]);

        $promotion->assignOwner($owner);
        $promotion->save();

        return $promotion;
    });

    $issued = OwnerContext::withOwner($owner, fn () => IssueVouchersFromPromotion::run($promotion, count: 2));

    expect($issued)->toHaveCount(2)
        ->and($issued->first())->toBeInstanceOf(VoucherData::class);

    /** @var VoucherData $firstVoucher */
    $firstVoucher = $issued->first();
    $storedVoucher = Voucher::query()->where('code', $firstVoucher->code)->firstOrFail();

    expect($firstVoucher->type)->toBe(VoucherType::Percentage)
        ->and($firstVoucher->promotionId)->toBe($promotion->id)
        ->and($firstVoucher->usageLimit)->toBe(1)
        ->and($storedVoucher->promotion_id)->toBe($promotion->id)
        ->and($storedVoucher->owner_type)->toBe($promotion->owner_type)
        ->and((string) $storedVoucher->owner_id)->toBe((string) $promotion->owner_id)
        ->and($storedVoucher->metadata)->toBeNull()
        ->and($storedVoucher->value)->toBe(1000)
        ->and(CanonicalJson::normalize($storedVoucher->target_definition))->toBe(CanonicalJson::normalize([
            'targeting' => [
                'mode' => 'all',
                'rules' => [
                    ['type' => 'cart_value', 'operator' => '>=', 'value' => 5000],
                ],
            ],
        ]));
});

it('requires explicit global context before issuing vouchers from a global promotion', function (): void {
    $promotion = OwnerContext::withOwner(null, fn (): Promotion => Promotion::create([
        'name' => 'Global Promo',
        'code' => 'GLOBAL10',
        'type' => PromotionType::Fixed,
        'discount_value' => 1500,
        'is_active' => true,
    ]));

    expect(fn () => IssueVouchersFromPromotion::run($promotion))
        ->toThrow(NoCurrentOwnerException::class);

    $issued = OwnerContext::withOwner(null, fn () => IssueVouchersFromPromotion::run($promotion));

    /** @var VoucherData $voucher */
    $voucher = $issued->sole();
    $storedVoucher = Voucher::query()->where('code', $voucher->code)->firstOrFail();

    expect($voucher->promotionId)->toBe($promotion->id)
        ->and($storedVoucher->owner_type)->toBeNull()
        ->and($storedVoucher->owner_id)->toBeNull();
});

it('issues vouchers from a global promotion in single-tenant mode without explicit global context', function (): void {
    config()->set('promotions.owner.enabled', false);
    config()->set('vouchers.owner.enabled', false);

    $promotion = Promotion::create([
        'name' => 'Single tenant promotion',
        'code' => 'SINGLE10',
        'type' => PromotionType::Fixed,
        'discount_value' => 100,
        'is_active' => true,
    ]);

    $issued = IssueVouchersFromPromotion::run($promotion);

    /** @var VoucherData $voucher */
    $voucher = $issued->sole();
    $stored = Voucher::query()->where('code', $voucher->code)->sole();

    expect($stored->owner_type)->toBeNull()
        ->and($stored->owner_id)->toBeNull();
});

it('retries generated codes after a unique collision', function (): void {
    $promotion = OwnerContext::withOwner(null, fn (): Promotion => Promotion::create([
        'name' => 'Retry promotion',
        'code' => 'RETRY10',
        'type' => PromotionType::Fixed,
        'discount_value' => 100,
        'is_active' => true,
    ]));

    $attempts = 0;
    $service = Mockery::mock(VoucherServiceInterface::class);
    $service->shouldReceive('create')->twice()->andReturnUsing(function (array $payload) use (&$attempts): VoucherData {
        $attempts++;

        if ($attempts === 1) {
            $previous = new PDOException('duplicate key');
            $previous->errorInfo = ['23505', 7, 'duplicate key'];

            throw new UniqueConstraintViolationException('testing', 'insert into vouchers', [], $previous);
        }

        return VoucherData::fromArray([
            ...$payload,
            'id' => 'generated-voucher',
            'status' => 'active',
        ]);
    });

    app()->instance(VoucherServiceInterface::class, $service);

    $issued = OwnerContext::withOwner(null, fn () => IssueVouchersFromPromotion::run($promotion));

    expect($issued)->toHaveCount(1)
        ->and($attempts)->toBe(2);
});

it('rejects unbounded promotion voucher issuance before any writes', function (): void {
    expect(fn () => IssueVouchersFromPromotion::run(new Promotion, count: 101))
        ->toThrow(InvalidArgumentException::class, 'between 1 and 100');
});

it('does not impersonate another promotion owner when promotion scoping is disabled', function (): void {
    config()->set('promotions.owner.enabled', false);
    config()->set('vouchers.owner.enabled', true);

    $owner = new class extends Model
    {
        public $incrementing = false;

        protected $keyType = 'string';
    };
    $owner->setAttribute('id', '01920000-0000-7000-8000-000000000825');
    $other = new class extends Model
    {
        public $incrementing = false;

        protected $keyType = 'string';
    };
    $other->setAttribute('id', '01920000-0000-7000-8000-000000000826');

    $promotion = OwnerContext::withOwner($owner, function () use ($owner): Promotion {
        $promotion = new Promotion([
            'name' => 'Owned issuance',
            'type' => PromotionType::Fixed,
            'discount_value' => 100,
        ]);
        $promotion->assignOwner($owner);
        $promotion->save();

        return $promotion;
    });

    expect(fn () => OwnerContext::withOwner($other, fn () => IssueVouchersFromPromotion::run($promotion)))
        ->toThrow(AuthorizationException::class);
});

it('rejects voucher issuance across database connections before writing', function (): void {
    $promotion = OwnerContext::withOwner(null, fn (): Promotion => Promotion::create([
        'name' => 'Connection mismatch',
        'type' => PromotionType::Fixed,
        'discount_value' => 100,
    ]));

    $catalog = Mockery::mock(VoucherCatalog::class);
    $catalog->shouldReceive('connectionName')->once()->andReturn('different-connection');
    app()->instance(VoucherCatalog::class, $catalog);

    expect(fn () => OwnerContext::withOwner(null, fn () => IssueVouchersFromPromotion::run($promotion)))
        ->toThrow(LogicException::class, 'shared database connection');

    expect(Voucher::query()->where('promotion_id', $promotion->id)->exists())->toBeFalse();
});

it('does not retry non-unique integrity violations and rolls back the batch', function (): void {
    $promotion = OwnerContext::withOwner(null, fn (): Promotion => Promotion::create([
        'name' => 'Integrity promotion',
        'code' => 'INTEGRITY10',
        'type' => PromotionType::Fixed,
        'discount_value' => 100,
        'is_active' => true,
    ]));

    $attempts = 0;
    $service = Mockery::mock(VoucherServiceInterface::class);
    $service->shouldReceive('create')->once()->andReturnUsing(function () use (&$attempts): never {
        $attempts++;
        $previous = new PDOException('foreign key violation');
        $previous->errorInfo = ['23503', 7, 'foreign key constraint fails'];

        throw new QueryException('testing', 'insert into vouchers', [], $previous);
    });

    app()->instance(VoucherServiceInterface::class, $service);

    expect(fn () => OwnerContext::withOwner(null, fn () => IssueVouchersFromPromotion::run($promotion)))
        ->toThrow(QueryException::class);

    expect($attempts)->toBe(1)
        ->and(Voucher::query()->where('promotion_id', $promotion->id)->exists())->toBeFalse();
});

it('rolls back the whole batch when an explicit code collides', function (): void {
    $promotion = OwnerContext::withOwner(null, fn (): Promotion => Promotion::create([
        'name' => 'Explicit collision promotion',
        'code' => 'EXPLICIT10',
        'type' => PromotionType::Fixed,
        'discount_value' => 100,
        'is_active' => true,
    ]));

    Voucher::query()->create([
        'code' => 'EXPLICIT-COLLISION',
        'name' => 'Existing',
        'type' => VoucherType::Fixed,
        'value' => 100,
        'currency' => 'MYR',
        'status' => 'active',
    ]);

    expect(fn () => OwnerContext::withOwner(null, fn () => IssueVouchersFromPromotion::run(
        $promotion,
        overrides: ['code' => 'EXPLICIT-COLLISION'],
    )))->toThrow(UniqueConstraintViolationException::class);

    expect(Voucher::query()->count())->toBe(1);
});

it('rolls back an issued voucher batch when a subsequent creation is cancelled', function (): void {
    $promotion = OwnerContext::withOwner(null, fn (): Promotion => Promotion::create([
        'name' => 'Cancelled issuance',
        'type' => PromotionType::Fixed,
        'discount_value' => 100,
    ]));

    Voucher::creating(static fn (Voucher $voucher): ?bool => $voucher->name === 'Cancelled issuance #2' ? false : null);

    try {
        expect(fn () => OwnerContext::withOwner(null, fn () => IssueVouchersFromPromotion::run($promotion, count: 2)))
            ->toThrow(RuntimeException::class, 'Voucher creation was cancelled.');

        expect(Voucher::query()->where('promotion_id', $promotion->id)->exists())->toBeFalse();
    } finally {
        Voucher::flushEventListeners();
        Voucher::clearBootedModels();
    }
});
