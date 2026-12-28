<?php

declare(strict_types=1);

use AIArmada\CashierChip\Billing\Cashier;
use AIArmada\CashierChip\Billing\Checkout;
use AIArmada\CashierChip\Enums\SubscriptionStatus;
use AIArmada\CashierChip\Events\PaymentFailed;
use AIArmada\CashierChip\Events\PaymentSucceeded;
use AIArmada\CashierChip\Events\SubscriptionRenewed;
use AIArmada\CashierChip\Exceptions\InvalidCoupon;
use AIArmada\CashierChip\Features\Subscriptions\Actions\ClaimRenewalAttempt;
use AIArmada\CashierChip\Features\Subscriptions\Actions\RenewSubscriptions;
use AIArmada\CashierChip\Features\Subscriptions\Actions\SyncChipPurchaseStatus;
use AIArmada\CashierChip\Features\Subscriptions\Models\ProcessedPurchase;
use AIArmada\CashierChip\Features\Subscriptions\Models\RenewalAttempt;
use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription;
use AIArmada\CashierChip\Testing\FakeChipClient;
use AIArmada\Chip\Data\PurchaseData;
use AIArmada\Commerce\Tests\CashierChip\CashierChipTestCase;
use AIArmada\Commerce\Tests\CashierChip\Fixtures\User;
use AIArmada\Commerce\Tests\Support\PostgresTestDatabase;
use AIArmada\Vouchers\Data\VoucherData;
use AIArmada\Vouchers\Data\VoucherType;
use AIArmada\Vouchers\Exceptions\VoucherUsageLimitException;
use AIArmada\Vouchers\Services\VoucherService;
use Akaunting\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

uses(CashierChipTestCase::class);

final class CashierChipAuditVoucherService extends VoucherService
{
    public int $recordCalls = 0;

    public int $remainingUses = PHP_INT_MAX;

    public bool $failRecording = false;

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

        if ($this->failRecording) {
            throw VoucherUsageLimitException::globalLimit($code);
        }
    }
}

final class CashierChipAuditFailingSubscription extends Subscription
{
    public static bool $failChipIdSave = false;

    public function save(array $options = []): bool
    {
        if (self::$failChipIdSave && $this->exists && $this->isDirty('chip_id')) {
            throw new RuntimeException('Simulated local save failure.');
        }

        return parent::save($options);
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

/**
 * @return array<string, mixed>
 */
function cashierChipAuditSubscriptionPayload(string $purchaseId, string $clientId, Subscription $subscription, string $status = 'paid'): array
{
    return [
        'id' => $purchaseId,
        'client_id' => $clientId,
        'status' => $status,
        'purchase' => [
            'total' => 1000,
            'currency' => 'MYR',
            'metadata' => [
                'subscription_type' => $subscription->type,
                'subscription_id' => (string) $subscription->getKey(),
                'billing_interval' => $subscription->billing_interval,
                'billing_interval_count' => $subscription->billing_interval_count,
                'items' => json_encode([
                    (string) $subscription->chip_price => [
                        'price' => (string) $subscription->chip_price,
                        'quantity' => 1,
                        'unit_amount' => 1000,
                    ],
                ]),
            ],
        ],
    ];
}

/**
 * @return array{0: Subscription, 1: Checkout}
 */
function cashierChipAuditTrialCheckout(User $user, string $price): array
{
    $checkout = $user->newSubscription('default')
        ->price(['price' => $price, 'unit_amount' => 1000])
        ->trialDays(14)
        ->checkout();

    /** @var Subscription $subscription */
    $subscription = Subscription::query()
        ->where('billable_type', $user->getMorphClass())
        ->where('billable_id', (string) $user->getKey())
        ->where('type', 'default')
        ->firstOrFail();

    return [$subscription, $checkout];
}

function cashierChipAuditSettleFirstRenewal(User $user, Subscription $subscription, CarbonImmutable $trialEndsAt, string $clientId, string $purchaseId): void
{
    $claimed = ClaimRenewalAttempt::run((string) $subscription->getKey());

    expect($claimed)->toBeInstanceOf(RenewalAttempt::class)
        ->and($claimed?->status)->toBe('claimed')
        ->and($claimed?->period_key)->toBe(ClaimRenewalAttempt::periodKeyFor($subscription->fresh()));

    $payload = cashierChipAuditSubscriptionPayload($purchaseId, $clientId, $subscription, 'paid');
    SyncChipPurchaseStatus::run($user, PurchaseData::from($payload), $payload);

    $fresh = $subscription->fresh();

    expect($fresh?->chip_status)->toBe(SubscriptionStatus::Active)
        ->and($fresh?->next_billing_at?->toIso8601String())->toBe($trialEndsAt->add('month', 1)->toIso8601String());

    $completed = $claimed?->fresh();

    expect($completed?->status)->toBe('completed')
        ->and($completed?->purchase_id)->toBe($purchaseId)
        ->and(RenewalAttempt::query()->where('subscription_id', $subscription->getKey())->count())->toBe(2)
        ->and(RenewalAttempt::query()
            ->where('subscription_id', $subscription->getKey())
            ->where('period_key', $claimed?->period_key)
            ->count())->toBe(1);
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

it('settles a trial checkout without consuming the first scheduled renewal period', function (): void {
    $now = CarbonImmutable::parse('2027-01-10 09:00:00', 'UTC');
    CarbonImmutable::setTestNow($now);

    try {
        $clientId = 'cli_audit_trial_clean';
        $user = $this->createUser(['chip_id' => $clientId]);
        [$subscription, $checkout] = cashierChipAuditTrialCheckout($user, 'price_trial_clean');
        $trialEndsAt = $now->addDays(14);

        expect($subscription->chip_status)->toBe(SubscriptionStatus::Incomplete)
            ->and($subscription->next_billing_at?->toIso8601String())->toBe($trialEndsAt->toIso8601String());

        Event::fake([PaymentSucceeded::class, PaymentFailed::class, SubscriptionRenewed::class]);

        $payload = cashierChipAuditSubscriptionPayload($checkout->id(), $clientId, $subscription, 'paid');
        SyncChipPurchaseStatus::run($user, PurchaseData::from($payload), $payload);

        $fresh = $subscription->fresh();
        $attempts = RenewalAttempt::query()->where('subscription_id', $subscription->getKey())->get();

        expect($fresh?->chip_status)->toBe(SubscriptionStatus::Trialing)
            ->and($fresh?->next_billing_at?->toIso8601String())->toBe($trialEndsAt->toIso8601String())
            ->and($attempts)->toHaveCount(1)
            ->and($attempts[0]->status)->toBe('completed')
            ->and($attempts[0]->period_key)->toBeNull()
            ->and($attempts[0]->purchase_id)->toBe($checkout->id());

        CarbonImmutable::setTestNow($trialEndsAt->addSecond());
        cashierChipAuditSettleFirstRenewal($user, $subscription, $trialEndsAt, $clientId, 'pur_trial_clean_renewal_1');

        Event::assertDispatchedTimes(PaymentSucceeded::class, 2);
        Event::assertDispatchedTimes(SubscriptionRenewed::class, 2);
        Event::assertNotDispatched(PaymentFailed::class);
    } finally {
        CarbonImmutable::setTestNow();
    }
});

it('keeps a failed trial checkout incomplete and preserves the trial through paid retry and first renewal', function (): void {
    $now = CarbonImmutable::parse('2027-02-05 09:00:00', 'UTC');
    CarbonImmutable::setTestNow($now);

    try {
        $clientId = 'cli_audit_trial_recover';
        $user = $this->createUser(['chip_id' => $clientId]);
        [$subscription, $checkout] = cashierChipAuditTrialCheckout($user, 'price_trial_recover');
        $trialEndsAt = $now->addDays(14);

        Event::fake([PaymentSucceeded::class, PaymentFailed::class, SubscriptionRenewed::class]);

        $failedPayload = cashierChipAuditSubscriptionPayload($checkout->id(), $clientId, $subscription, 'error');
        SyncChipPurchaseStatus::make()->syncFailed($user, PurchaseData::from($failedPayload), $failedPayload);

        expect($subscription->fresh()?->chip_status)->toBe(SubscriptionStatus::Incomplete)
            ->and($subscription->fresh()?->next_billing_at?->toIso8601String())->toBe($trialEndsAt->toIso8601String());

        $paidPayload = cashierChipAuditSubscriptionPayload($checkout->id(), $clientId, $subscription, 'paid');
        SyncChipPurchaseStatus::run($user, PurchaseData::from($paidPayload), $paidPayload);

        $fresh = $subscription->fresh();
        $attempts = RenewalAttempt::query()->where('subscription_id', $subscription->getKey())->get();

        expect($fresh?->chip_status)->toBe(SubscriptionStatus::Trialing)
            ->and($fresh?->next_billing_at?->toIso8601String())->toBe($trialEndsAt->toIso8601String())
            ->and(ProcessedPurchase::query()
                ->withoutOwnerScope()
                ->where('purchase_id', $checkout->id())
                ->pluck('event')
                ->sort()
                ->values()
                ->all())->toBe(['payment_failed', 'payment_succeeded'])
            ->and($attempts)->toHaveCount(1)
            ->and($attempts[0]->status)->toBe('completed')
            ->and($attempts[0]->period_key)->toBeNull()
            ->and($attempts[0]->purchase_id)->toBe($checkout->id());

        CarbonImmutable::setTestNow($trialEndsAt->addSecond());
        cashierChipAuditSettleFirstRenewal($user, $subscription, $trialEndsAt, $clientId, 'pur_trial_recover_renewal_1');

        Event::assertDispatchedTimes(PaymentFailed::class, 1);
        Event::assertDispatchedTimes(PaymentSucceeded::class, 2);
        Event::assertDispatchedTimes(SubscriptionRenewed::class, 2);
    } finally {
        CarbonImmutable::setTestNow();
    }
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

    $myr = new CashierChipAuditVoucherService(cashierChipAuditVoucher('MYR10', 'MYR'));
    $this->app->instance(VoucherService::class, $myr);

    expect(fn () => Checkout::customer($user)->currency('MYR')->withCoupon('MYR10')->create(1000, ['currency' => 'USD']))
        ->toThrow(InvalidCoupon::class, 'denominated');

    $usd = new CashierChipAuditVoucherService(cashierChipAuditVoucher('USD10B', 'USD'));
    $this->app->instance(VoucherService::class, $usd);
    $usdCheckout = Checkout::customer($user)->currency('MYR')->withCoupon('USD10B')->create(1000, ['currency' => 'USD']);
    $nullCurrencyCheckout = Checkout::customer($user)->currency('USD')->withCoupon('USD10B')->create(1000, ['currency' => null]);
    $paddedCurrencyCheckout = Checkout::customer($user)->currency(' usd ')->withCoupon('USD10B')->create(1000);
    $paddedOptionCheckout = Checkout::customer($user)->currency('MYR')->withCoupon('USD10B')->create(1000, ['currency' => '  usd  ']);
    $directCheckout = Checkout::create($user, 1000, ['currency' => '  usd  ']);

    expect($usdCheckout->asChipPurchase()->getCurrency())->toBe('USD')
        ->and($nullCurrencyCheckout->asChipPurchase()->getCurrency())->toBe('USD')
        ->and($paddedCurrencyCheckout->asChipPurchase()->getCurrency())->toBe('USD')
        ->and($paddedOptionCheckout->asChipPurchase()->getCurrency())->toBe('USD')
        ->and($directCheckout->asChipPurchase()->getCurrency())->toBe('USD');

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

it('settles a paid subscription when coupon usage recording fails', function (): void {
    $user = $this->createUser(['chip_id' => 'cli_audit_coupon_failure']);
    $subscription = $this->createTrustedSubscription($user, [
        'type' => 'default',
        'chip_id' => 'sub_audit_coupon_failure',
        'chip_status' => SubscriptionStatus::Active,
        'chip_price' => 'price_monthly',
        'quantity' => 1,
        'billing_interval' => 'month',
        'billing_interval_count' => 1,
        'next_billing_at' => CarbonImmutable::now()->subDay(),
    ]);
    $this->createTrustedSubscriptionItem($subscription, [
        'chip_id' => 'item_audit_coupon_failure',
        'chip_product' => 'prod',
        'chip_price' => 'price_monthly',
        'quantity' => 1,
        'unit_amount' => 1000,
    ]);

    $voucher = new CashierChipAuditVoucherService(cashierChipAuditVoucher('SAVE100'));
    $voucher->failRecording = true;
    $this->app->instance(VoucherService::class, $voucher);

    Event::fake([PaymentSucceeded::class, SubscriptionRenewed::class]);
    Log::spy();

    $payload = [
        'id' => 'pur_audit_coupon_failure_1',
        'client_id' => 'cli_audit_coupon_failure',
        'status' => 'paid',
        'purchase' => [
            'total' => 1000,
            'currency' => 'MYR',
            'metadata' => [
                'subscription_type' => 'default',
                'coupon_id' => 'SAVE100',
                'coupon_discount' => 100,
            ],
        ],
    ];

    SyncChipPurchaseStatus::run($user, PurchaseData::from($payload), $payload);

    expect($subscription->fresh()?->chip_status)->toBe(SubscriptionStatus::Active)
        ->and($subscription->fresh()?->renewed_at)->not->toBeNull()
        ->and($subscription->fresh()?->next_billing_at?->isFuture())->toBeTrue()
        ->and(ProcessedPurchase::query()
            ->withoutOwnerScope()
            ->where('purchase_id', 'pur_audit_coupon_failure_1')
            ->count())->toBe(1);

    Event::assertDispatchedTimes(PaymentSucceeded::class, 1);

    Log::shouldHaveReceived('warning')->once()->withArgs(
        fn (string $message, array $context): bool => str_contains($message, 'coupon usage')
            && ($context['coupon_id'] ?? null) === 'SAVE100'
            && ($context['purchase_id'] ?? null) === 'pur_audit_coupon_failure_1'
    );
});

it('activates a paid incomplete subscription when coupon usage recording fails', function (): void {
    $user = $this->createUser(['chip_id' => 'cli_audit_coupon_failure_incomplete']);
    $subscription = $this->createTrustedSubscription($user, [
        'type' => 'default',
        'chip_id' => 'sub_audit_coupon_failure_incomplete',
        'chip_status' => SubscriptionStatus::Incomplete,
        'chip_price' => 'price_monthly',
        'quantity' => 1,
        'billing_interval' => 'month',
        'billing_interval_count' => 1,
        'next_billing_at' => CarbonImmutable::now(),
    ]);
    $this->createTrustedSubscriptionItem($subscription, [
        'chip_id' => 'item_audit_coupon_failure_incomplete',
        'chip_product' => 'prod',
        'chip_price' => 'price_monthly',
        'quantity' => 1,
        'unit_amount' => 1000,
    ]);

    $voucher = new CashierChipAuditVoucherService(cashierChipAuditVoucher('SAVE100'));
    $voucher->failRecording = true;
    $this->app->instance(VoucherService::class, $voucher);

    Event::fake([PaymentSucceeded::class, SubscriptionRenewed::class]);
    Log::spy();

    $payload = [
        'id' => 'pur_audit_coupon_failure_incomplete_1',
        'client_id' => 'cli_audit_coupon_failure_incomplete',
        'status' => 'paid',
        'purchase' => [
            'total' => 1000,
            'currency' => 'MYR',
            'metadata' => [
                'subscription_type' => 'default',
                'subscription_id' => (string) $subscription->getKey(),
                'coupon_id' => 'SAVE100',
                'coupon_discount' => 100,
            ],
        ],
    ];

    SyncChipPurchaseStatus::run($user, PurchaseData::from($payload), $payload);

    expect($subscription->fresh()?->chip_status)->toBe(SubscriptionStatus::Active)
        ->and($subscription->fresh()?->renewed_at)->not->toBeNull()
        ->and(ProcessedPurchase::query()
            ->withoutOwnerScope()
            ->where('purchase_id', 'pur_audit_coupon_failure_incomplete_1')
            ->count())->toBe(1);

    Event::assertDispatchedTimes(PaymentSucceeded::class, 1);

    Log::shouldHaveReceived('warning')->once()->withArgs(
        fn (string $message, array $context): bool => str_contains($message, 'coupon usage')
            && ($context['coupon_id'] ?? null) === 'SAVE100'
            && ($context['purchase_id'] ?? null) === 'pur_audit_coupon_failure_incomplete_1'
    );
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

it('includes subscription metadata on scheduled renewal purchases and settles the paid webhook', function (): void {
    $client = new class extends FakeChipClient
    {
        public function chargePurchase(string $purchaseId, string $recurringToken): ?array
        {
            if (! isset($this->purchases[$purchaseId])) {
                return null;
            }

            $this->purchases[$purchaseId]['status'] = 'pending_charge';
            $this->purchases[$purchaseId]['recurring_token'] = $recurringToken;

            return $this->purchases[$purchaseId];
        }
    };
    $this->fakeChip = Cashier::fake($client);

    $user = $this->createUser(['chip_id' => 'cli_audit_renewal_metadata']);
    $subscription = $this->createTrustedSubscription($user, [
        'type' => 'standard',
        'chip_id' => 'sub_audit_renewal_metadata',
        'chip_status' => SubscriptionStatus::Active,
        'chip_price' => 'price_monthly',
        'quantity' => 1,
        'billing_interval' => 'month',
        'billing_interval_count' => 1,
        'next_billing_at' => CarbonImmutable::now()->subDay(),
        'recurring_token' => 'tok_audit_renewal_metadata',
    ]);
    $this->createTrustedSubscriptionItem($subscription, [
        'chip_id' => 'item_audit_renewal_metadata',
        'chip_product' => 'prod',
        'chip_price' => 'price_monthly',
        'quantity' => 1,
        'unit_amount' => 1000,
    ]);

    Event::fake([PaymentSucceeded::class, SubscriptionRenewed::class]);

    $result = app(RenewSubscriptions::class)->processRenewals(false, 0);
    $attempt = RenewalAttempt::query()->where('subscription_id', $subscription->getKey())->firstOrFail();
    $purchases = array_values($client->getPurchases());

    expect($result)->toBe(['renewed' => 0, 'failed' => 0, 'unknown' => 1, 'skipped' => 0])
        ->and($purchases)->toHaveCount(1)
        ->and($attempt->status)->toBe('unknown')
        ->and($attempt->purchase_id)->toBe($purchases[0]['id']);

    $metadata = $purchases[0]['purchase']['metadata'] ?? $purchases[0]['metadata'];

    expect($metadata['subscription_type'])->toBe('standard')
        ->and($metadata['subscription_id'])->toBe((string) $subscription->getKey())
        ->and($metadata['renewal_attempt_id'])->toBe((string) $attempt->getKey());

    $paidPayload = $purchases[0];
    $paidPayload['status'] = 'paid';

    SyncChipPurchaseStatus::run($user, PurchaseData::from($paidPayload), $paidPayload);

    $fresh = $subscription->fresh();
    $attemptFreshed = $attempt->fresh();

    expect($fresh?->chip_status)->toBe(SubscriptionStatus::Active)
        ->and($fresh?->renewed_at)->not->toBeNull()
        ->and($fresh?->next_billing_at?->isFuture())->toBeTrue()
        ->and($attemptFreshed?->status)->toBe('completed')
        ->and($attemptFreshed?->purchase_id)->toBe($purchases[0]['id'])
        ->and(ProcessedPurchase::query()->withoutOwnerScope()->where('purchase_id', $purchases[0]['id'])->count())->toBe(1);

    Event::assertDispatchedTimes(SubscriptionRenewed::class, 1);
    Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
});

it('settles renewal webhooks that carry subscription_id metadata without subscription_type', function (): void {
    $user = $this->createUser(['chip_id' => 'cli_audit_renewal_fallback']);
    $subscription = $this->createTrustedSubscription($user, [
        'type' => 'default',
        'chip_id' => 'sub_audit_renewal_fallback',
        'chip_status' => SubscriptionStatus::Active,
        'chip_price' => 'price_monthly',
        'quantity' => 1,
        'billing_interval' => 'month',
        'billing_interval_count' => 1,
        'next_billing_at' => CarbonImmutable::now()->subDay(),
    ]);
    $this->createTrustedSubscriptionItem($subscription, [
        'chip_id' => 'item_audit_renewal_fallback',
        'chip_product' => 'prod',
        'chip_price' => 'price_monthly',
        'quantity' => 1,
        'unit_amount' => 1000,
    ]);

    $attempt = ClaimRenewalAttempt::run((string) $subscription->getKey());

    expect($attempt)->not->toBeNull();

    $payload = [
        'id' => 'pur_audit_renewal_fallback_1',
        'client_id' => 'cli_audit_renewal_fallback',
        'status' => 'paid',
        'purchase' => [
            'total' => 1000,
            'currency' => 'MYR',
            'metadata' => [
                'subscription_id' => (string) $subscription->getKey(),
            ],
        ],
    ];

    SyncChipPurchaseStatus::run($user, PurchaseData::from($payload), $payload);

    expect($subscription->fresh()?->chip_status)->toBe(SubscriptionStatus::Active)
        ->and($subscription->fresh()?->renewed_at)->not->toBeNull()
        ->and($subscription->fresh()?->next_billing_at?->isFuture())->toBeTrue()
        ->and($attempt?->fresh()?->status)->toBe('completed')
        ->and($attempt?->fresh()?->purchase_id)->toBe('pur_audit_renewal_fallback_1');
});

it('ignores paid webhook subscription_id belonging to another billable instead of settling a fallback subscription', function (): void {
    $userA = $this->createUser(['chip_id' => 'cli_audit_billable_a']);
    $userB = $this->createUser(['chip_id' => 'cli_audit_billable_b']);
    $subscriptionA = $this->createTrustedSubscription($userA, [
        'type' => 'default',
        'chip_id' => 'sub_audit_billable_a',
        'chip_status' => SubscriptionStatus::Active,
        'chip_price' => 'price_monthly',
        'quantity' => 1,
        'billing_interval' => 'month',
        'billing_interval_count' => 1,
        'next_billing_at' => CarbonImmutable::now()->subDay(),
    ]);
    $this->createTrustedSubscriptionItem($subscriptionA, [
        'chip_id' => 'item_audit_billable_a',
        'chip_product' => 'prod',
        'chip_price' => 'price_monthly',
        'quantity' => 1,
        'unit_amount' => 1000,
    ]);
    $subscriptionB = $this->createTrustedSubscription($userB, [
        'type' => 'default',
        'chip_id' => 'sub_audit_billable_b',
        'chip_status' => SubscriptionStatus::Active,
        'chip_price' => 'price_monthly',
        'quantity' => 1,
        'billing_interval' => 'month',
        'billing_interval_count' => 1,
        'next_billing_at' => CarbonImmutable::now()->subDay(),
    ]);
    $this->createTrustedSubscriptionItem($subscriptionB, [
        'chip_id' => 'item_audit_billable_b',
        'chip_product' => 'prod',
        'chip_price' => 'price_monthly',
        'quantity' => 1,
        'unit_amount' => 1000,
    ]);

    $subscriptionANextBilling = $subscriptionA->next_billing_at?->toIso8601String();
    $subscriptionBNextBilling = $subscriptionB->next_billing_at?->toIso8601String();
    $payload = [
        'id' => 'pur_audit_cross_billable_paid_1',
        'client_id' => 'cli_audit_billable_a',
        'status' => 'paid',
        'purchase' => [
            'total' => 1000,
            'currency' => 'MYR',
            'metadata' => [
                'subscription_id' => (string) $subscriptionB->getKey(),
                'items' => json_encode([
                    'price_monthly' => [
                        'price' => 'price_monthly',
                        'quantity' => 1,
                        'unit_amount' => 1000,
                    ],
                ]),
            ],
        ],
    ];

    SyncChipPurchaseStatus::run($userA, PurchaseData::from($payload), $payload);

    expect($subscriptionA->fresh()?->renewed_at)->toBeNull()
        ->and($subscriptionA->fresh()?->next_billing_at?->toIso8601String())->toBe($subscriptionANextBilling)
        ->and($subscriptionB->fresh()?->renewed_at)->toBeNull()
        ->and($subscriptionB->fresh()?->next_billing_at?->toIso8601String())->toBe($subscriptionBNextBilling)
        ->and(Subscription::query()
            ->where('billable_type', $userA->getMorphClass())
            ->where('billable_id', (string) $userA->getKey())
            ->count())->toBe(1);
});

it('ignores failed webhook subscription_id belonging to another billable instead of marking a fallback subscription past due', function (): void {
    $userA = $this->createUser(['chip_id' => 'cli_audit_billable_failed_a']);
    $userB = $this->createUser(['chip_id' => 'cli_audit_billable_failed_b']);
    $subscriptionA = $this->createTrustedSubscription($userA, [
        'type' => 'default',
        'chip_id' => 'sub_audit_billable_failed_a',
        'chip_status' => SubscriptionStatus::Active,
        'chip_price' => 'price_monthly',
        'quantity' => 1,
        'billing_interval' => 'month',
        'billing_interval_count' => 1,
        'next_billing_at' => CarbonImmutable::now()->subDay(),
    ]);
    $subscriptionB = $this->createTrustedSubscription($userB, [
        'type' => 'default',
        'chip_id' => 'sub_audit_billable_failed_b',
        'chip_status' => SubscriptionStatus::Active,
        'chip_price' => 'price_monthly',
        'quantity' => 1,
        'billing_interval' => 'month',
        'billing_interval_count' => 1,
        'next_billing_at' => CarbonImmutable::now()->subDay(),
    ]);
    $payload = [
        'id' => 'pur_audit_cross_billable_failed_1',
        'client_id' => 'cli_audit_billable_failed_a',
        'status' => 'error',
        'purchase' => [
            'total' => 1000,
            'currency' => 'MYR',
            'metadata' => [
                'subscription_id' => (string) $subscriptionB->getKey(),
            ],
        ],
    ];

    SyncChipPurchaseStatus::make()->syncFailed($userA, PurchaseData::from($payload), $payload);

    expect($subscriptionA->fresh()?->chip_status)->toBe(SubscriptionStatus::Active)
        ->and($subscriptionA->fresh()?->past_due_at)->toBeNull()
        ->and($subscriptionB->fresh()?->chip_status)->toBe(SubscriptionStatus::Active)
        ->and($subscriptionB->fresh()?->past_due_at)->toBeNull();
});

it('processes payment succeeded after an earlier failure for the same purchase and ignores a later failure', function (): void {
    $user = $this->createUser(['chip_id' => 'cli_audit_recover']);
    $subscription = $this->createTrustedSubscription($user, [
        'type' => 'default',
        'chip_id' => 'sub_audit_recover',
        'chip_status' => SubscriptionStatus::Active,
        'chip_price' => 'price_monthly',
        'quantity' => 1,
        'billing_interval' => 'month',
        'billing_interval_count' => 1,
        'next_billing_at' => CarbonImmutable::now()->subDay(),
    ]);
    $this->createTrustedSubscriptionItem($subscription, [
        'chip_id' => 'item_audit_recover',
        'chip_product' => 'prod',
        'chip_price' => 'price_monthly',
        'quantity' => 1,
        'unit_amount' => 1000,
    ]);

    Event::fake([PaymentFailed::class, PaymentSucceeded::class, SubscriptionRenewed::class]);

    $failedPayload = [
        'id' => 'pur_audit_recover_1',
        'client_id' => 'cli_audit_recover',
        'status' => 'error',
        'purchase' => [
            'total' => 1000,
            'currency' => 'MYR',
            'metadata' => ['subscription_type' => 'default'],
        ],
    ];

    SyncChipPurchaseStatus::make()->syncFailed($user, PurchaseData::from($failedPayload), $failedPayload);

    $paidPayload = [
        'id' => 'pur_audit_recover_1',
        'client_id' => 'cli_audit_recover',
        'status' => 'paid',
        'purchase' => [
            'total' => 1000,
            'currency' => 'MYR',
            'metadata' => ['subscription_type' => 'default'],
        ],
    ];

    SyncChipPurchaseStatus::run($user, PurchaseData::from($paidPayload), $paidPayload);
    SyncChipPurchaseStatus::make()->syncFailed($user, PurchaseData::from($failedPayload), $failedPayload);

    expect($subscription->fresh()?->chip_status)->toBe(SubscriptionStatus::Active)
        ->and($subscription->fresh()?->renewed_at)->not->toBeNull()
        ->and(ProcessedPurchase::query()->withoutOwnerScope()->where('purchase_id', 'pur_audit_recover_1')->pluck('event')->sort()->values()->all())
        ->toBe(['payment_failed', 'payment_succeeded']);

    Event::assertDispatchedTimes(PaymentFailed::class, 1);
    Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
    Event::assertDispatchedTimes(SubscriptionRenewed::class, 1);
});

it('keeps the local incomplete subscription when persisting the checkout id fails', function (): void {
    $user = $this->createUser(['chip_id' => 'cli_audit_checkout_failure']);
    Cashier::useSubscriptionModel(CashierChipAuditFailingSubscription::class);
    CashierChipAuditFailingSubscription::$failChipIdSave = true;

    try {
        $builder = $user->newSubscription('default')
            ->price(['price' => 'price_monthly_failure', 'unit_amount' => 1000]);

        expect(fn () => $builder->checkout())->toThrow(RuntimeException::class, 'Simulated local save failure.');
    } finally {
        CashierChipAuditFailingSubscription::$failChipIdSave = false;
    }

    $subscription = CashierChipAuditFailingSubscription::query()->withoutOwnerScope()->sole();

    expect($subscription->chip_status)->toBe(SubscriptionStatus::Incomplete)
        ->and($this->fakeChip->getFakeClient()->getPurchases())->toHaveCount(1);
});

it('records processed purchase markers once for non-uuid billable keys through the production migration', function (): void {
    $schema = 'cashier_chip_audit_' . bin2hex(random_bytes(8));
    $connectionName = 'cashier_chip_audit_migration';
    $originalMorphKeyType = config('commerce-support.database.morph_key_type');
    $previousDefaultConnection = (string) DB::getDefaultConnection();
    $previousDefaultDatabase = (string) config('database.default');

    config()->set('commerce-support.database.morph_key_type', 'int');
    config()->set("database.connections.{$connectionName}", [
        ...PostgresTestDatabase::configuration(),
        'search_path' => $schema,
    ]);
    DB::purge($connectionName);
    $connection = DB::connection($connectionName);
    $connection->statement(sprintf('CREATE SCHEMA "%s"', $schema));
    DB::setDefaultConnection($connectionName);
    config()->set('database.default', $connectionName);

    try {
        foreach ([
            dirname(__DIR__, 4) . '/packages/cashier-chip/database/migrations/2001_12_01_000001_create_chip_subscriptions_table.php',
            dirname(__DIR__, 4) . '/packages/cashier-chip/database/migrations/2001_12_01_000002_create_chip_subscription_items_table.php',
            dirname(__DIR__, 4) . '/packages/cashier-chip/database/migrations/2001_12_01_000003_create_chip_payment_methods_table.php',
            dirname(__DIR__, 4) . '/packages/cashier-chip/database/migrations/2001_12_01_000004_create_chip_renewal_attempts_table.php',
        ] as $migrationPath) {
            (require $migrationPath)->up();
        }

        $billable = new class extends User
        {
            public function getKey(): mixed
            {
                return 42;
            }

            public function getMorphClass(): string
            {
                return 'user';
            }
        };

        Event::fake([PaymentSucceeded::class]);

        $payload = [
            'id' => 'pur_audit_integer_billable_1',
            'client_id' => 'cli_audit_integer_billable',
            'status' => 'paid',
            'purchase' => [
                'total' => 1000,
                'currency' => 'MYR',
            ],
        ];
        $purchaseData = PurchaseData::from($payload);

        SyncChipPurchaseStatus::run($billable, $purchaseData, $payload);
        SyncChipPurchaseStatus::run($billable, $purchaseData, $payload);

        expect($connection->table('cashier_chip_processed_purchases')
            ->where('purchase_id', 'pur_audit_integer_billable_1')
            ->where('event', 'payment_succeeded')
            ->where('billable_id', 42)
            ->count())->toBe(1);

        Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
    } finally {
        DB::setDefaultConnection($previousDefaultConnection);
        config()->set('database.default', $previousDefaultDatabase);
        config()->set('commerce-support.database.morph_key_type', $originalMorphKeyType);
        $connection->statement(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $schema));
        DB::purge($connectionName);
    }
});
