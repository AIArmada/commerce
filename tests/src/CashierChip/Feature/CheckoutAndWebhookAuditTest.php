<?php

declare(strict_types=1);

use AIArmada\CashierChip\Billing\Checkout;
use AIArmada\CashierChip\Enums\SubscriptionStatus;
use AIArmada\CashierChip\Events\PaymentSucceeded;
use AIArmada\CashierChip\Events\SubscriptionRenewed;
use AIArmada\CashierChip\Exceptions\InvalidCoupon;
use AIArmada\CashierChip\Features\Subscriptions\Actions\SyncChipPurchaseStatus;
use AIArmada\CashierChip\Features\Subscriptions\Models\ProcessedPurchase;
use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription;
use AIArmada\Chip\Data\PurchaseData;
use AIArmada\Commerce\Tests\CashierChip\CashierChipTestCase;
use AIArmada\Vouchers\Data\VoucherData;
use AIArmada\Vouchers\Data\VoucherType;
use AIArmada\Vouchers\Services\VoucherService;
use Akaunting\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;

uses(CashierChipTestCase::class);

final class CashierChipAuditVoucherService extends VoucherService
{
    public int $recordCalls = 0;

    public int $remainingUses = PHP_INT_MAX;

    public function __construct(private readonly VoucherData $voucher) {}

    public function find(string $code, ?string $voucherId = null): ?VoucherData
    {
        return ($voucherId !== null ? $voucherId === $this->voucher->id : $code === $this->voucher->code)
            ? $this->voucher
            : null;
    }

    public function getRemainingUses(string $code): int
    {
        return $this->remainingUses;
    }

    public function recordUsage(
        string $code,
        Money $discountAmount,
        ?string $channel = null,
        ?array $metadata = null,
        ?Model $redeemedBy = null,
        ?string $notes = null,
        ?string $voucherId = null,
    ): void {
        $this->recordCalls++;
    }
}

function cashierChipAuditVoucher(string $code, string $currency = 'MYR'): VoucherData
{
    return VoucherData::fromArray([
        'id' => 'v_' . $code,
        'code' => $code,
        'name' => $code,
        'type' => VoucherType::Fixed->value,
        'value' => 100,
        'currency' => $currency,
        'status' => 'active',
        'metadata' => [],
    ]);
}

it('provisions a local incomplete subscription at checkout and activates it on paid webhook', function (): void {
    $user = $this->createUser(['chip_id' => 'cli_audit_checkout']);

    $checkout = $user->newSubscription('default')
        ->price(['price' => 'price_monthly', 'unit_amount' => 1000])
        ->checkout();

    /** @var Subscription $subscription */
    $subscription = Subscription::query()
        ->where('billable_type', $user->getMorphClass())
        ->where('billable_id', (string) $user->getKey())
        ->where('type', 'default')
        ->firstOrFail();

    expect($subscription->chip_status)->toBe(SubscriptionStatus::Incomplete)
        ->and((string) $subscription->getKey())->not->toBe('')
        ->and($subscription->chip_id)->toBe($checkout->id())
        ->and($subscription->items()->count())->toBe(1);

    $payload = [
        'id' => $checkout->id(),
        'client_id' => 'cli_audit_checkout',
        'status' => 'paid',
        'purchase' => [
            'total' => 1000,
            'currency' => 'MYR',
            'metadata' => [
                'subscription_type' => 'default',
                'subscription_id' => (string) $subscription->getKey(),
                'billing_interval' => 'month',
                'billing_interval_count' => 1,
                'items' => json_encode(['price_monthly' => ['price' => 'price_monthly', 'quantity' => 1, 'unit_amount' => 1000]]),
            ],
        ],
    ];

    SyncChipPurchaseStatus::run($user, PurchaseData::from($payload), $payload);

    expect($subscription->fresh()?->chip_status)->toBe(SubscriptionStatus::Active)
        ->and($subscription->fresh()?->next_billing_at)->not->toBeNull();
});

it('validates coupon currency and usage limits and records coupon usage once on payment', function (): void {
    $user = $this->createUser(['chip_id' => 'cli_audit_coupon']);

    $foreign = new CashierChipAuditVoucherService(cashierChipAuditVoucher('USD10', 'USD'));
    $this->app->instance(VoucherService::class, $foreign);

    expect(fn () => Checkout::customer($user)->currency('MYR')->withCoupon('USD10')->create(1000))
        ->toThrow(InvalidCoupon::class, 'denominated');

    $exhausted = new CashierChipAuditVoucherService(cashierChipAuditVoucher('LIMITED'));
    $exhausted->remainingUses = 0;
    $this->app->instance(VoucherService::class, $exhausted);

    expect(fn () => Checkout::customer($user)->currency('MYR')->withCoupon('LIMITED')->create(1000))
        ->toThrow(InvalidCoupon::class, 'maximum usage limit');

    $valid = new CashierChipAuditVoucherService(cashierChipAuditVoucher('SAVE100'));
    $this->app->instance(VoucherService::class, $valid);

    $payload = [
        'id' => 'pur_audit_coupon_1',
        'client_id' => 'cli_audit_coupon',
        'status' => 'paid',
        'purchase' => [
            'total' => 900,
            'currency' => 'MYR',
            'metadata' => ['coupon_id' => 'SAVE100', 'coupon_discount' => 100],
        ],
    ];

    SyncChipPurchaseStatus::run($user, PurchaseData::from($payload), $payload);
    SyncChipPurchaseStatus::run($user, PurchaseData::from($payload), $payload);

    expect($valid->recordCalls)->toBe(1);
});

it('creates guest checkouts with customer details', function (): void {
    $checkout = Checkout::guest()
        ->customer('guest@example.com', 'Guest Person', '+60123456789')
        ->create(500);

    $purchase = $this->fakeChip->getFakeClient()->getPurchases()[$checkout->id()];

    expect($purchase['client']['email'] ?? null)->toBe('guest@example.com')
        ->and($purchase['client']['full_name'] ?? null)->toBe('Guest Person')
        ->and($purchase['client']['phone'] ?? null)->toBe('+60123456789');
});

it('settles paid webhook renewals with renewal bookkeeping and processes each purchase once', function (): void {
    $user = $this->createUser(['chip_id' => 'cli_audit_renew']);
    $subscription = $this->createTrustedSubscription($user, [
        'type' => 'default',
        'chip_id' => 'sub_audit_renew',
        'chip_status' => SubscriptionStatus::Active,
        'chip_price' => 'price_monthly',
        'quantity' => 1,
        'billing_interval' => 'month',
        'billing_interval_count' => 1,
        'next_billing_at' => CarbonImmutable::now()->subDay(),
        'past_due_at' => CarbonImmutable::now()->subDay(),
    ]);
    $this->createTrustedSubscriptionItem($subscription, [
        'chip_id' => 'item_audit_renew',
        'chip_product' => 'prod',
        'chip_price' => 'price_monthly',
        'quantity' => 1,
        'unit_amount' => 1000,
    ]);

    Event::fake([SubscriptionRenewed::class, PaymentSucceeded::class]);

    $payload = [
        'id' => 'pur_audit_renew_1',
        'client_id' => 'cli_audit_renew',
        'status' => 'paid',
        'purchase' => [
            'total' => 1000,
            'currency' => 'MYR',
            'metadata' => ['subscription_type' => 'default'],
        ],
    ];

    SyncChipPurchaseStatus::run($user, PurchaseData::from($payload), $payload);
    SyncChipPurchaseStatus::run($user, PurchaseData::from($payload), $payload);

    $fresh = $subscription->fresh();

    expect($fresh?->renewed_at)->not->toBeNull()
        ->and($fresh?->past_due_at)->toBeNull()
        ->and($fresh?->next_billing_at?->isFuture())->toBeTrue()
        ->and(ProcessedPurchase::query()->withoutOwnerScope()->where('purchase_id', 'pur_audit_renew_1')->count())->toBe(1);

    Event::assertDispatchedTimes(SubscriptionRenewed::class, 1);
    Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
});
