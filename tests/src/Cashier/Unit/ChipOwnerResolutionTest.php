<?php

declare(strict_types=1);

use AIArmada\Cashier\Drivers\ChipGateway;
use AIArmada\CashierChip\Billing\Cashier as CashierChip;
use AIArmada\Chip\Contracts\ChipCustomerDirectoryInterface;
use AIArmada\Chip\Data\CustomerLinkData;
use AIArmada\Chip\Services\ChipCollectService;
use AIArmada\Commerce\Tests\Cashier\CashierTestCase;
use AIArmada\Commerce\Tests\Cashier\Fixtures\OwnerScopedBillableUser;
use AIArmada\Commerce\Tests\Cashier\Fixtures\Tenant;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Auth\Access\AuthorizationException;

uses(CashierTestCase::class);

function chipCustomerLink(string $id, OwnerScopedBillableUser $billable, ?Tenant $owner = null): CustomerLinkData
{
    return new CustomerLinkData(
        id: 'link-' . $id,
        subject: EloquentRecordReference::fromModel($billable),
        chip_customer_id: $id,
        owner: $owner === null ? null : EloquentRecordReference::fromModel($owner),
        metadata: [],
    );
}

beforeEach(function (): void {
    config()->set('cashier.models.billable', OwnerScopedBillableUser::class);
    config()->set('cashier.tests.owner.enabled', true);
    config()->set('commerce-support.owner.enabled', false);
    config()->set('cashier-chip.features.owner.enabled', false);
    config()->set('chip.owner.enabled', false);
});

it('keeps native CHIP customer lookup independent from the global owner flag', function (): void {
    config()->set('commerce-support.owner.enabled', true);
    config()->set('cashier-chip.features.owner.enabled', false);

    $directory = Mockery::mock(ChipCustomerDirectoryInterface::class);
    $directory->shouldReceive('findByChipCustomerId')
        ->once()
        ->with('chip_native', null)
        ->andReturn(null);
    $this->app->instance(ChipCustomerDirectoryInterface::class, $directory);

    expect(CashierChip::findBillable('chip_native'))->toBeNull();
});

it('denies owner-mode CHIP lookup before any directory access when context is missing', function (): void {
    $directory = Mockery::mock(ChipCustomerDirectoryInterface::class);
    $directory->shouldNotReceive('findByChipCustomerId');
    $this->app->instance(ChipCustomerDirectoryInterface::class, $directory);

    expect((new ChipGateway)->findBillable('chip_missing_context'))->toBeNull();
});

it('resolves a CHIP billable through a matching owner link', function (): void {
    $owner = Tenant::query()->create(['name' => 'CHIP link owner']);
    $other = Tenant::query()->create(['name' => 'CHIP link other']);

    $billable = OwnerContext::withOwner($owner, fn () => OwnerScopedBillableUser::query()->create([
        'name' => 'CHIP linked customer',
        'email' => 'chip-linked@example.com',
    ]));

    $directory = Mockery::mock(ChipCustomerDirectoryInterface::class);
    $directory->shouldReceive('findByChipCustomerId')
        ->twice()
        ->withArgs(fn (string $id, mixed $reference): bool => $id === 'chip_owned'
            && $reference instanceof RecordReference
            && ($reference->equals(EloquentRecordReference::fromModel($owner))
                || $reference->equals(EloquentRecordReference::fromModel($other))))
        ->andReturn(chipCustomerLink('chip_owned', $billable, $owner));
    $this->app->instance(ChipCustomerDirectoryInterface::class, $directory);

    $resolved = OwnerContext::withOwner($owner, fn () => (new ChipGateway)->findBillable('chip_owned'));
    $wrongOwner = OwnerContext::withOwner($other, fn () => (new ChipGateway)->findBillable('chip_owned'));

    expect($resolved?->getKey())->toBe($billable->getKey())
        ->and($wrongOwner)->toBeNull();
});

it('rejects a CHIP tenant link in explicit global context', function (): void {
    $owner = Tenant::query()->create(['name' => 'CHIP global owner']);

    $billable = OwnerContext::withOwner(null, fn () => OwnerScopedBillableUser::query()->create([
        'name' => 'CHIP global customer',
        'email' => 'chip-global@example.com',
    ]));

    $directory = Mockery::mock(ChipCustomerDirectoryInterface::class);
    $directory->shouldReceive('findByChipCustomerId')
        ->once()
        ->with('chip_tenant_link', null)
        ->andReturn(chipCustomerLink('chip_tenant_link', $billable, $owner));
    $this->app->instance(ChipCustomerDirectoryInterface::class, $directory);

    expect(OwnerContext::withOwner(null, fn () => (new ChipGateway)->findBillable('chip_tenant_link')))->toBeNull();
});

it('resolves a global CHIP link in explicit global context', function (): void {
    $billable = OwnerContext::withOwner(null, fn () => OwnerScopedBillableUser::query()->create([
        'name' => 'CHIP global linked customer',
        'email' => 'chip-global-linked@example.com',
    ]));

    $directory = Mockery::mock(ChipCustomerDirectoryInterface::class);
    $directory->shouldReceive('findByChipCustomerId')
        ->once()
        ->with('chip_global_link', null)
        ->andReturn(chipCustomerLink('chip_global_link', $billable));
    $this->app->instance(ChipCustomerDirectoryInterface::class, $directory);

    $resolved = OwnerContext::withOwner(null, fn () => (new ChipGateway)->findBillable('chip_global_link'));

    expect($resolved?->getKey())->toBe($billable->getKey());
});

it('denies a CHIP refund without owner context before touching the provider', function (): void {
    $service = Mockery::mock(ChipCollectService::class);
    $service->shouldNotReceive('getPurchase');
    $service->shouldNotReceive('refundPurchase');
    $this->app->instance(ChipCollectService::class, $service);

    expect(fn () => (new ChipGateway)->refund('purchase_missing_context'))
        ->toThrow(AuthorizationException::class);
});

it('rejects empty CHIP purchase identifiers before provider access', function (): void {
    $service = Mockery::mock(ChipCollectService::class);
    $service->shouldNotReceive('getPurchase');
    $service->shouldNotReceive('refundPurchase');
    $this->app->instance(ChipCollectService::class, $service);

    expect(fn () => OwnerContext::withOwner(null, fn () => (new ChipGateway)->refund('  ')))
        ->toThrow(InvalidArgumentException::class);
});
