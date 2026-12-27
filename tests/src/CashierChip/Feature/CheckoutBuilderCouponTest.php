<?php

declare(strict_types=1);

use AIArmada\CashierChip\Billing\Checkout;
use AIArmada\Commerce\Tests\CashierChip\CashierChipTestCase;
use AIArmada\Vouchers\Data\VoucherData;
use AIArmada\Vouchers\Data\VoucherType;
use AIArmada\Vouchers\Services\VoucherService;
use Akaunting\Money\Money;
use Illuminate\Database\Eloquent\Model;

uses(CashierChipTestCase::class);

final class CheckoutBuilderCouponVoucherService extends VoucherService
{
    public function __construct(private readonly VoucherData $voucher) {}

    public function find(string $code, ?string $voucherId = null): ?VoucherData
    {
        return ($voucherId !== null ? $voucherId === $this->voucher->id : $code === $this->voucher->code)
            ? $this->voucher
            : null;
    }

    public function getRemainingUses(string $code): int
    {
        return PHP_INT_MAX;
    }

    public function recordUsage(
        string $code,
        Money $discountAmount,
        ?string $channel = null,
        ?array $metadata = null,
        ?Model $redeemedBy = null,
        ?string $notes = null,
        ?string $voucherId = null,
    ): void {}
}

it('distributes a checkout coupon across product lines and does not mutate the builder', function (): void {
    $voucher = VoucherData::fromArray([
        'id' => 'v_checkout_lines',
        'code' => 'LINES1500',
        'name' => 'Lines 1500',
        'type' => VoucherType::Fixed->value,
        'value' => 1500,
        'currency' => 'MYR',
        'status' => 'active',
        'metadata' => [],
    ]);

    $this->app->instance(VoucherService::class, new CheckoutBuilderCouponVoucherService($voucher));

    $user = $this->createUser(['chip_id' => 'cli_checkout_lines']);

    $builder = Checkout::customer($user)
        ->currency('MYR')
        ->products([
            ['name' => 'Setup', 'price' => 500, 'quantity' => 1],
            ['name' => 'Monthly', 'price' => 1500, 'quantity' => 1],
        ])
        ->withCoupon('LINES1500');

    $first = $builder->create(2000);
    $second = $builder->create(2000);

    $purchases = $this->fakeChip->getFakeClient()->getPurchases();

    $firstProducts = $purchases[$first->id()]['purchase']['products'];
    $secondProducts = $purchases[$second->id()]['purchase']['products'];

    expect($first->id())->not->toBe($second->id())
        ->and($purchases[$first->id()]['purchase']['total'])->toBe(500)
        ->and($purchases[$second->id()]['purchase']['total'])->toBe(500)
        ->and($firstProducts[0]['discount'])->toBe(500)
        ->and($firstProducts[1]['discount'])->toBe(1000)
        ->and($secondProducts[0]['discount'])->toBe(500)
        ->and($secondProducts[1]['discount'])->toBe(1000);
});
