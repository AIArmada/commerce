<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Tests\Fixtures\TestOwner;
use AIArmada\Orders\Models\Order;
use AIArmada\Vouchers\Data\VoucherType;
use AIArmada\Vouchers\Exceptions\ManualRedemptionNotAllowedException;
use AIArmada\Vouchers\Features\CartIntegration\Api\VoucherValidation as VoucherValidator;
use AIArmada\Vouchers\Features\Lifecycle\Api\VoucherAvailability;
use AIArmada\Vouchers\Features\Lifecycle\Api\VoucherDeletion;
use AIArmada\Vouchers\Features\Lifecycle\Api\VoucherUsageRecorder;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher as VoucherModel;
use AIArmada\Vouchers\Features\Lifecycle\Models\VoucherUsage;
use AIArmada\Vouchers\Features\Lifecycle\States\Active;
use AIArmada\Vouchers\Features\Lifecycle\States\Paused;
use AIArmada\Vouchers\Services\VoucherService;
use Akaunting\Money\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Schema::dropIfExists('test_owners');

    Schema::create('test_owners', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('name');
    });

    config([
        'vouchers.owner.enabled' => false,
        'vouchers.owner.include_global' => true,
        'vouchers.owner.auto_assign_on_create' => true,
        'vouchers.redemption.manual_requires_flag' => true,
    ]);
});

it('redeems voucher manually when allowed', function (): void {
    $service = app(VoucherService::class);

    VoucherModel::create([
        'code' => 'MANUAL1',
        'name' => 'Manual Voucher',
        'type' => VoucherType::Fixed,
        'value' => 10,
        'currency' => 'USD',
        'status' => 'active',
        'allows_manual_redemption' => true,
    ]);

    $redeemer = TestOwner::create(['name' => 'Admin']);

    $service->redeemManually(
        code: 'MANUAL1',
        discountAmount: Money::USD(1000),
        reference: 'offline-001',
        metadata: ['source' => 'counter'],
        redeemedBy: $redeemer,
        notes: 'Redeemed at counter'
    );

    $usage = VoucherUsage::first();

    expect($usage)->not->toBeNull()
        ->and($usage->channel)->toBe(config('vouchers.redemption.manual_channel'))
        ->and($usage->metadata['reference'])->toBe('offline-001')
        ->and($usage->metadata['source'])->toBe('counter')
        ->and($usage->notes)->toBe('Redeemed at counter')
        ->and($usage->redeemedBy)->toBeInstanceOf(TestOwner::class)
        ->and($usage->redeemedBy->is($redeemer))->toBeTrue();

    $voucher = VoucherModel::where('code', 'MANUAL1')->first();

    expect($voucher)->not->toBeNull()
        ->and($voucher->usages()->count())->toBe(1);
});

it('rejects manual redemption when voucher disallows it', function (): void {
    $service = app(VoucherService::class);

    VoucherModel::create([
        'code' => 'BLOCKED',
        'name' => 'Blocked Voucher',
        'type' => VoucherType::Fixed,
        'value' => 5,
        'currency' => 'USD',
        'status' => 'active',
        'allows_manual_redemption' => false,
    ]);

    $service->redeemManually(
        code: 'BLOCKED',
        discountAmount: Money::USD(500)
    );
})->throws(ManualRedemptionNotAllowedException::class);

it('scopes vouchers to the resolved owner', function (): void {
    config(['vouchers.owner.enabled' => true]);

    $owner = TestOwner::create(['name' => 'Merchant A']);
    $otherOwner = TestOwner::create(['name' => 'Merchant B']);

    $this->app->forgetInstance(OwnerResolverInterface::class);
    $this->app->singleton(OwnerResolverInterface::class, function () use ($owner): OwnerResolverInterface {
        return new class($owner) implements OwnerResolverInterface
        {
            public function __construct(private TestOwner $owner) {}

            public function resolve(): ?RecordReference
            {
                return EloquentRecordReference::fromModel($this->owner);
            }
        };
    });

    $this->app->forgetInstance(VoucherService::class);
    $this->app->forgetInstance(VoucherValidator::class);
    $this->app->forgetInstance('voucher');

    $service = app(VoucherService::class);

    $service->create([
        'code' => 'OWNED',
        'name' => 'Owned Voucher',
        'type' => VoucherType::Fixed,
        'value' => 10,
        'currency' => 'USD',
        'status' => 'active',
    ]);

    // Temporarily bind otherOwner as the resolved owner to create their voucher;
    // the HasOwner saving guard checks against the resolved context owner.
    $this->app->singleton(OwnerResolverInterface::class, function () use ($otherOwner): OwnerResolverInterface {
        return new class($otherOwner) implements OwnerResolverInterface
        {
            public function __construct(private TestOwner $owner) {}

            public function resolve(): ?RecordReference
            {
                return EloquentRecordReference::fromModel($this->owner);
            }
        };
    });
    VoucherModel::create([
        'code' => 'OTHER',
        'name' => 'Other Owner Voucher',
        'type' => VoucherType::Fixed,
        'value' => 10,
        'currency' => 'USD',
        'status' => 'active',
        'owner_type' => $otherOwner->getMorphClass(),
        'owner_id' => $otherOwner->getKey(),
    ]);

    // Restore original owner resolver
    $this->app->singleton(OwnerResolverInterface::class, function () use ($owner): OwnerResolverInterface {
        return new class($owner) implements OwnerResolverInterface
        {
            public function __construct(private TestOwner $owner) {}

            public function resolve(): ?RecordReference
            {
                return EloquentRecordReference::fromModel($this->owner);
            }
        };
    });

    VoucherModel::create([
        'code' => 'GLOBAL',
        'name' => 'Global Voucher',
        'type' => VoucherType::Fixed,
        'value' => 15,
        'currency' => 'USD',
        'status' => 'active',
    ]);

    expect($service->find('OWNED'))->not->toBeNull()
        ->and($service->find('GLOBAL'))->not->toBeNull()
        ->and($service->find('OTHER'))->toBeNull();

    $owned = VoucherModel::where('code', 'OWNED')->first();

    expect($owned)->not->toBeNull()
        ->and($owned->owner_id)->toBe($owner->getKey())
        ->and($owned->owner_type)->toBe($owner->getMorphClass());
});

it('overrides provided owner columns when resolver owner is available', function (): void {
    config(['vouchers.owner.enabled' => true]);

    $owner = TestOwner::create(['name' => 'Scoped Owner']);
    $otherOwner = TestOwner::create(['name' => 'Forged Owner']);

    $this->app->forgetInstance(OwnerResolverInterface::class);
    $this->app->singleton(OwnerResolverInterface::class, function () use ($owner): OwnerResolverInterface {
        return new class($owner) implements OwnerResolverInterface
        {
            public function __construct(private TestOwner $owner) {}

            public function resolve(): ?RecordReference
            {
                return EloquentRecordReference::fromModel($this->owner);
            }
        };
    });

    $this->app->forgetInstance(VoucherService::class);
    $this->app->forgetInstance(VoucherValidator::class);
    $this->app->forgetInstance('voucher');

    $service = app(VoucherService::class);

    $created = $service->create([
        'code' => 'FORGED-OWNER-CODE',
        'name' => 'Forged Owner Attempt',
        'type' => VoucherType::Fixed,
        'value' => 1000,
        'currency' => 'USD',
        'status' => 'active',
        'owner_type' => $otherOwner->getMorphClass(),
        'owner_id' => $otherOwner->getKey(),
    ]);

    expect($created->ownerId)->toBe((string) $owner->getKey())
        ->and($created->ownerType)->toBe($owner->getMorphClass());

    $voucher = VoucherModel::query()->where('code', 'FORGED-OWNER-CODE')->first();

    expect($voucher)->not->toBeNull()
        ->and((string) $voucher->owner_id)->toBe((string) $owner->getKey())
        ->and($voucher->owner_type)->toBe($owner->getMorphClass());
});

it('enforces the manual redemption flag at the usage write boundary', function (): void {
    $voucher = Voucher::create([
        'code' => 'DIRECT-MANUAL-GUARD',
        'name' => 'Manual guard',
        'type' => 'fixed',
        'value' => 100,
        'currency' => 'MYR',
        'status' => 'active',
        'allows_manual_redemption' => false,
    ]);

    expect(fn () => app(VoucherUsageRecorder::class)->handle(
        $voucher->code,
        Money::MYR(100),
        channel: (string) config('vouchers.redemption.manual_channel', 'manual'),
    ))->toThrow(ManualRedemptionNotAllowedException::class);
    expect($voucher->usages()->count())->toBe(0);
});

it('changes availability only for the exact owned voucher identity', function (): void {
    config(['vouchers.owner.enabled' => true]);

    $owner = TestOwner::create(['name' => 'Availability Owner']);
    $other = TestOwner::create(['name' => 'Other Availability Owner']);

    $data = [
        'code' => 'AVAILABILITY',
        'name' => 'Availability Voucher',
        'type' => VoucherType::Fixed,
        'value' => 100,
        'currency' => 'USD',
        'status' => 'active',
    ];

    $voucher = OwnerContext::withOwner($owner, fn (): Voucher => Voucher::create($data));
    $foreign = OwnerContext::withOwner($other, fn (): Voucher => Voucher::create($data));

    OwnerContext::withOwner($owner, function () use ($voucher, $foreign): void {
        $availability = app(VoucherAvailability::class);
        expect(fn () => $availability->handle($foreign->id, false))->toThrow(AuthorizationException::class);

        $availability->handle($voucher->id, false);
        expect($voucher->refresh()->status)->toBeInstanceOf(Paused::class);

        $availability->handle($voucher->id, true);
        expect($voucher->refresh()->status)->toBeInstanceOf(Active::class);
    });

    OwnerContext::withOwner($other, fn () => expect($foreign->refresh()->status)->toBeInstanceOf(Active::class));
});

it('refuses to attach another owner order to an owned voucher redemption', function (): void {
    config([
        'vouchers.owner.enabled' => true,
        'orders.owner.enabled' => false,
    ]);

    $owner = TestOwner::create(['name' => 'Redeem Owner']);
    $other = TestOwner::create(['name' => 'Foreign Order Owner']);

    $voucher = OwnerContext::withOwner($owner, fn (): Voucher => Voucher::create([
        'code' => 'REDEEM-OWNED',
        'name' => 'Owned Redeem Voucher',
        'type' => VoucherType::Fixed,
        'value' => 100,
        'currency' => 'USD',
        'status' => 'active',
    ]));

    $foreignOrder = Order::factory()->create([
        'currency' => 'USD',
        'subtotal' => 1000,
        'grand_total' => 900,
    ]);

    DB::table($foreignOrder->getTable())->where('id', $foreignOrder->getKey())->update([
        'owner_type' => $other->getMorphClass(),
        'owner_id' => (string) $other->getKey(),
    ]);

    $foreignOrder->refresh();

    expect($voucher->owner_id)->toBe((string) $owner->getKey())
        ->and($foreignOrder->owner_id)->toBe((string) $other->getKey());

    OwnerContext::withOwner($owner, function () use ($voucher, $foreignOrder): void {
        expect(fn () => app(VoucherService::class)->redeem(
            $voucher->code,
            (string) $foreignOrder->getKey(),
            100,
            'USD',
            $voucher->id,
        ))->toThrow(AuthorizationException::class);

        expect(VoucherUsage::query()->where('voucher_id', $voucher->id)->count())->toBe(0);
    });
});

it('rolls back an entire deletion batch when one identity belongs to another owner', function (): void {
    config(['vouchers.owner.enabled' => true]);

    $owner = TestOwner::create(['name' => 'Deletion Owner']);
    $other = TestOwner::create(['name' => 'Other Deletion Owner']);

    $data = [
        'code' => 'DELETE-SCOPED',
        'name' => 'Deletion Voucher',
        'type' => VoucherType::Fixed,
        'value' => 100,
        'currency' => 'USD',
        'status' => 'active',
    ];

    $voucher = OwnerContext::withOwner($owner, fn (): Voucher => Voucher::create($data));
    $foreign = OwnerContext::withOwner($other, fn (): Voucher => Voucher::create($data));

    OwnerContext::withOwner($owner, function () use ($voucher, $foreign): void {
        $deletion = app(VoucherDeletion::class);

        expect(fn () => $deletion->handleMany([$voucher->id, $foreign->id]))->toThrow(AuthorizationException::class)
            ->and(Voucher::query()->whereKey($voucher->id)->exists())->toBeTrue();

        $deletion->handleMany([$voucher->id, $voucher->id]);
        expect(Voucher::query()->whereKey($voucher->id)->exists())->toBeFalse();
    });

    OwnerContext::withOwner($other, fn () => expect(Voucher::query()->whereKey($foreign->id)->exists())->toBeTrue());
});

it('rejects a scope-hidden existing order before recording usage', function (): void {
    config([
        'vouchers.owner.enabled' => true,
        'vouchers.owner.include_global' => true,
        'orders.owner.enabled' => true,
        'orders.owner.include_global' => false,
    ]);

    $owner = TestOwner::create(['name' => 'Scoped Redeem Owner']);
    $other = TestOwner::create(['name' => 'Hidden Order Owner']);

    $voucher = OwnerContext::withOwner($owner, fn (): Voucher => Voucher::create([
        'code' => 'REDEEM-HIDDEN',
        'name' => 'Hidden Order Voucher',
        'type' => VoucherType::Fixed,
        'value' => 100,
        'currency' => 'USD',
        'status' => 'active',
    ]));

    $hiddenOrder = OwnerContext::withOwner($other, fn (): Order => Order::factory()->create([
        'currency' => 'USD',
        'subtotal' => 1000,
        'grand_total' => 900,
    ]));

    OwnerContext::withOwner($owner, function () use ($voucher, $hiddenOrder): void {
        expect(fn () => app(VoucherService::class)->redeem(
            $voucher->code,
            (string) $hiddenOrder->getKey(),
            100,
            'USD',
            $voucher->id,
        ))->toThrow(AuthorizationException::class);

        expect(VoucherUsage::query()->where('voucher_id', $voucher->id)->count())->toBe(0);
    });
});

it('rejects a global order from an owned voucher context', function (): void {
    config([
        'vouchers.owner.enabled' => true,
        'orders.owner.enabled' => false,
    ]);

    $owner = TestOwner::create(['name' => 'Global Order Owner']);

    $voucher = OwnerContext::withOwner($owner, fn (): Voucher => Voucher::create([
        'code' => 'REDEEM-GLOBAL-ORDER',
        'name' => 'Global Order Voucher',
        'type' => VoucherType::Fixed,
        'value' => 100,
        'currency' => 'USD',
        'status' => 'active',
    ]));

    $globalOrder = Order::factory()->create([
        'currency' => 'USD',
        'subtotal' => 1000,
        'grand_total' => 900,
    ]);

    expect($globalOrder->owner_type)->toBeNull()
        ->and($globalOrder->owner_id)->toBeNull();

    OwnerContext::withOwner($owner, function () use ($voucher, $globalOrder): void {
        expect(fn () => app(VoucherService::class)->redeem(
            $voucher->code,
            (string) $globalOrder->getKey(),
            100,
            'USD',
            $voucher->id,
        ))->toThrow(AuthorizationException::class);

        expect(VoucherUsage::query()->where('voucher_id', $voucher->id)->count())->toBe(0);
    });
});

it('rejects a global order when an owner context uses a global voucher', function (): void {
    config([
        'vouchers.owner.enabled' => true,
        'vouchers.owner.include_global' => true,
        'orders.owner.enabled' => false,
    ]);

    $owner = TestOwner::create(['name' => 'Owned Context']);

    $voucher = OwnerContext::withOwner(null, fn (): Voucher => Voucher::create([
        'code' => 'REDEEM-GLOBAL-VOUCHER',
        'name' => 'Global Voucher',
        'type' => VoucherType::Fixed,
        'value' => 100,
        'currency' => 'USD',
        'status' => 'active',
    ]));

    $globalOrder = Order::factory()->create([
        'currency' => 'USD',
        'subtotal' => 1000,
        'grand_total' => 900,
    ]);

    OwnerContext::withOwner($owner, function () use ($voucher, $globalOrder): void {
        expect(fn () => app(VoucherService::class)->redeem(
            $voucher->code,
            (string) $globalOrder->getKey(),
            100,
            'USD',
            $voucher->id,
        ))->toThrow(AuthorizationException::class);

        expect(VoucherUsage::query()->where('voucher_id', $voucher->id)->count())->toBe(0);
    });
});

it('records usage for an unknown external order id without inventing order data', function (): void {
    config([
        'vouchers.owner.enabled' => true,
        'vouchers.owner.include_global' => true,
    ]);

    $voucher = OwnerContext::withOwner(null, fn (): Voucher => Voucher::create([
        'code' => 'REDEEM-EXTERNAL',
        'name' => 'External Order Voucher',
        'type' => VoucherType::Fixed,
        'value' => 100,
        'currency' => 'USD',
        'status' => 'active',
    ]));

    $externalOrderId = (string) Str::uuid();

    OwnerContext::withOwner(null, fn () => app(VoucherService::class)->redeem(
        $voucher->code,
        $externalOrderId,
        100,
        'USD',
        $voucher->id,
    ));

    $usage = VoucherUsage::query()->where('voucher_id', $voucher->id)->sole();

    expect($usage->metadata['order_id'])->toBe($externalOrderId)
        ->and($usage->metadata)->not->toHaveKey('order_number')
        ->and($usage->metadata)->not->toHaveKey('subtotal');
});
