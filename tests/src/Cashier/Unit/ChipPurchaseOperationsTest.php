<?php

declare(strict_types=1);

use AIArmada\Cashier\Contracts\BillableContract;
use AIArmada\Cashier\Drivers\ChipGateway;
use AIArmada\Cashier\Support\BillingOwnerScope;
use AIArmada\Cashier\Support\PaymentOperationLimiter;
use AIArmada\Chip\Data\PurchaseData;
use AIArmada\Chip\Services\ChipCollectService;
use AIArmada\Commerce\Tests\Cashier\CashierTestCase;
use AIArmada\Commerce\Tests\Cashier\Fixtures\OwnerScopedBillableUser;
use AIArmada\Commerce\Tests\Cashier\Fixtures\Tenant;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\RateLimiter;

uses(CashierTestCase::class);

function chipPurchase(string $id, string $clientId, int $total = 5000): PurchaseData
{
    return PurchaseData::from([
        'id' => $id,
        'created_on' => 1704067200,
        'updated_on' => 1704070800,
        'client' => ['email' => 'chip-customer@example.com'],
        'client_id' => $clientId,
        'purchase' => [
            'currency' => 'MYR',
            'total' => $total,
            'products' => [[
                'name' => 'Billing item',
                'price' => $total,
                'quantity' => 1,
                'discount' => 0,
                'tax_percent' => 0.0,
            ]],
        ],
        'brand_id' => 'brand_123',
        'status' => 'sent',
    ]);
}

function chipGatewayFor(BillableContract $billable): ChipGateway
{
    return new class($billable) extends ChipGateway
    {
        public function __construct(private readonly BillableContract $billable)
        {
            parent::__construct([]);
        }

        protected function resolveBillableByGatewayId(string $gatewayId): ?BillableContract
        {
            return BillingOwnerScope::billableMatchesOwner($this->billable, OwnerContext::resolve())
                ? $this->billable
                : null;
        }
    };
}

beforeEach(function (): void {
    config()->set('cashier.models.billable', OwnerScopedBillableUser::class);
    config()->set('cashier.tests.owner.enabled', true);
    config()->set('commerce-support.owner.enabled', false);
    config()->set('chip.owner.enabled', false);
    config()->set('cashier-chip.features.owner.enabled', false);

    $this->owner = Tenant::query()->create(['name' => 'Purchase owner']);
    $this->other = Tenant::query()->create(['name' => 'Purchase other']);
    $this->billable = OwnerContext::withOwner($this->owner, fn () => OwnerScopedBillableUser::query()->create([
        'name' => 'Purchase customer',
        'email' => 'purchase-owner@example.com',
    ]));
});

it('blocks a foreign CHIP purchase cancellation before mutating the provider', function (): void {
    $purchase = chipPurchase('purchase_cancel_foreign', 'chip_cus_owner');

    $service = Mockery::mock(ChipCollectService::class);
    $service->shouldReceive('getPurchase')->once()->with('purchase_cancel_foreign')->andReturn($purchase);
    $service->shouldNotReceive('cancelPurchase');
    $this->app->instance(ChipCollectService::class, $service);

    expect(fn () => OwnerContext::withOwner(
        $this->other,
        fn () => chipGatewayFor($this->billable)->cancelPurchase('purchase_cancel_foreign'),
    ))->toThrow(AuthorizationException::class);

    expect(RateLimiter::attempts(
        PaymentOperationLimiter::key('chip', 'cancel_purchase', 'payment:purchase_cancel_foreign'),
    ))->toBe(0);
});

it('cancels a CHIP purchase in the current owner scope', function (): void {
    $purchase = chipPurchase('purchase_cancel_owned', 'chip_cus_owner');

    $service = Mockery::mock(ChipCollectService::class);
    $service->shouldReceive('getPurchase')->once()->with('purchase_cancel_owned')->andReturn($purchase);
    $service->shouldReceive('cancelPurchase')->once()->with('purchase_cancel_owned')->andReturn($purchase);
    $this->app->instance(ChipCollectService::class, $service);

    $result = OwnerContext::withOwner($this->owner, fn () => chipGatewayFor($this->billable)->cancelPurchase('purchase_cancel_owned'));

    expect($result)->toBe($purchase)
        ->and(RateLimiter::attempts(
            PaymentOperationLimiter::key('chip', 'cancel_purchase', 'payment:purchase_cancel_owned'),
        ))->toBe(1);
});

it('blocks a foreign CHIP purchase capture before mutating the provider', function (): void {
    $purchase = chipPurchase('purchase_capture_foreign', 'chip_cus_owner');

    $service = Mockery::mock(ChipCollectService::class);
    $service->shouldReceive('getPurchase')->once()->with('purchase_capture_foreign')->andReturn($purchase);
    $service->shouldNotReceive('capturePurchase');
    $this->app->instance(ChipCollectService::class, $service);

    expect(fn () => OwnerContext::withOwner(
        $this->other,
        fn () => chipGatewayFor($this->billable)->capturePurchase('purchase_capture_foreign', 1000),
    ))->toThrow(AuthorizationException::class);
});

it('blocks a foreign CHIP purchase release before mutating the provider', function (): void {
    $purchase = chipPurchase('purchase_release_foreign', 'chip_cus_owner');

    $service = Mockery::mock(ChipCollectService::class);
    $service->shouldReceive('getPurchase')->once()->with('purchase_release_foreign')->andReturn($purchase);
    $service->shouldNotReceive('releasePurchase');
    $this->app->instance(ChipCollectService::class, $service);

    expect(fn () => OwnerContext::withOwner(
        $this->other,
        fn () => chipGatewayFor($this->billable)->releasePurchase('purchase_release_foreign'),
    ))->toThrow(AuthorizationException::class);
});

it('rejects capture amounts above the configured bound before provider access', function (): void {
    $service = Mockery::mock(ChipCollectService::class);
    $service->shouldNotReceive('getPurchase');
    $service->shouldNotReceive('capturePurchase');
    $this->app->instance(ChipCollectService::class, $service);

    expect(fn () => OwnerContext::withOwner(
        $this->owner,
        fn () => chipGatewayFor($this->billable)->capturePurchase('purchase_capture_bound', 100_000_001),
    ))->toThrow(InvalidArgumentException::class);
});

it('rejects capture amounts above the authorized purchase amount', function (): void {
    $purchase = chipPurchase('purchase_capture_over', 'chip_cus_owner', 5000);

    $service = Mockery::mock(ChipCollectService::class);
    $service->shouldReceive('getPurchase')->once()->with('purchase_capture_over')->andReturn($purchase);
    $service->shouldNotReceive('capturePurchase');
    $this->app->instance(ChipCollectService::class, $service);

    expect(fn () => OwnerContext::withOwner(
        $this->owner,
        fn () => chipGatewayFor($this->billable)->capturePurchase('purchase_capture_over', 6000),
    ))->toThrow(InvalidArgumentException::class);
});

it('captures a CHIP purchase within the authorized amount', function (): void {
    $purchase = chipPurchase('purchase_capture_owned', 'chip_cus_owner', 5000);

    $service = Mockery::mock(ChipCollectService::class);
    $service->shouldReceive('getPurchase')->once()->with('purchase_capture_owned')->andReturn($purchase);
    $service->shouldReceive('capturePurchase')->once()->with('purchase_capture_owned', 4000)->andReturn($purchase);
    $this->app->instance(ChipCollectService::class, $service);

    $result = OwnerContext::withOwner(
        $this->owner,
        fn () => chipGatewayFor($this->billable)->capturePurchase('purchase_capture_owned', 4000),
    );

    expect($result)->toBe($purchase);
});
