<?php

declare(strict_types=1);

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Support\NullOwnerResolver;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Customers\Enums\CustomerStatus;
use AIArmada\Customers\Features\Segmentation\Actions\AssignCustomerToSegment;
use AIArmada\Customers\Features\Segmentation\Actions\RebuildAllSegments;
use AIArmada\Customers\Features\Segmentation\Actions\RemoveCustomerFromSegment;
use AIArmada\Customers\Features\Segmentation\Models\Segment;
use AIArmada\Customers\Features\Segmentation\Services\SegmentationService;
use AIArmada\Customers\Models\Customer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;

require_once __DIR__ . '/Fixtures/CustomersTestOwner.php';

/**
 * @param  array<string, mixed>  $attributes
 */
function createIsolationCustomer(array $attributes, ?Model $owner = null): Customer
{
    $restricted = [];

    foreach (['user_id', 'status', 'is_guest', 'accepts_marketing', 'created_at', 'updated_at'] as $key) {
        if (array_key_exists($key, $attributes)) {
            $restricted[$key] = $attributes[$key];
            unset($attributes[$key]);
        }
    }

    return OwnerContext::withOwner($owner, function () use ($attributes, $restricted): Customer {
        /** @var Customer $customer */
        $customer = Customer::query()->create($attributes);

        if ($restricted !== []) {
            $customer->forceFill($restricted)->save();
        }

        return $customer;
    });
}

beforeEach(function (): void {
    $this->resetUuidTestOwners();
});

it('does not match customers across tenant boundary', function (): void {
    $ownerA = CustomersTestOwner::query()->create(['name' => 'Owner A']);
    $ownerB = CustomersTestOwner::query()->create(['name' => 'Owner B']);

    $customerA = createIsolationCustomer([
        'first_name' => 'A',
        'last_name' => 'Customer',
        'email' => 'a-' . uniqid() . '@example.com',
        'status' => CustomerStatus::Active,
        'accepts_marketing' => true,
        'owner_type' => $ownerA->getMorphClass(),
        'owner_id' => $ownerA->getKey(),
    ], $ownerA);

    $customerB = createIsolationCustomer([
        'first_name' => 'B',
        'last_name' => 'Customer',
        'email' => 'b-' . uniqid() . '@example.com',
        'status' => CustomerStatus::Active,
        'accepts_marketing' => true,
        'owner_type' => $ownerB->getMorphClass(),
        'owner_id' => $ownerB->getKey(),
    ], $ownerB);

    $segmentA = OwnerContext::withOwner($ownerA, fn (): Segment => Segment::query()->create([
        'name' => 'Marketing Segment A',
        'slug' => 'marketing-segment-a-' . uniqid(),
        'is_automatic' => true,
        'owner_type' => $ownerA->getMorphClass(),
        'owner_id' => $ownerA->getKey(),
        'conditions' => [
            ['field' => 'accepts_marketing', 'value' => true],
        ],
    ]));

    $matchedIds = $segmentA->getMatchingCustomers()->pluck('id')->all();

    expect($matchedIds)
        ->toContain($customerA->id)
        ->not->toContain($customerB->id);
});

it('deletes a customer fetched without owner scope outside owner context', function (): void {
    config([
        'customers.owner.enabled' => true,
        'customers.owner.include_global' => false,
    ]);

    $owner = CustomersTestOwner::query()->create(['name' => 'Owner Delete']);
    $customer = OwnerContext::withOwner($owner, fn (): Customer => Customer::query()->create([
        'first_name' => 'Context',
        'last_name' => 'Delete',
        'status' => CustomerStatus::Active,
    ]));

    request()->attributes->remove(OwnerContext::REQUEST_KEY);
    app()->instance(OwnerResolverInterface::class, new NullOwnerResolver);
    Model::clearBootedModels();

    $unscoped = Customer::withoutOwnerScope()->findOrFail($customer->getKey());

    expect($unscoped->delete())->toBeTrue()
        ->and(Customer::withoutOwnerScope()->whereKey($customer->getKey())->exists())->toBeFalse();
});

it('prevents cross-tenant segment membership changes', function (): void {
    $ownerA = CustomersTestOwner::query()->create(['name' => 'Owner A']);
    $ownerB = CustomersTestOwner::query()->create(['name' => 'Owner B']);

    $customerB = createIsolationCustomer([
        'first_name' => 'B',
        'last_name' => 'Customer',
        'email' => 'b2-' . uniqid() . '@example.com',
        'status' => CustomerStatus::Active,
        'owner_type' => $ownerB->getMorphClass(),
        'owner_id' => $ownerB->getKey(),
    ], $ownerB);

    $segmentA = OwnerContext::withOwner($ownerA, fn (): Segment => Segment::query()->create([
        'name' => 'Segment A',
        'slug' => 'segment-a-' . uniqid(),
        'is_automatic' => false,
        'owner_type' => $ownerA->getMorphClass(),
        'owner_id' => $ownerA->getKey(),
    ]));

    $service = new SegmentationService(
        new AssignCustomerToSegment,
        new RemoveCustomerFromSegment,
        new RebuildAllSegments,
    );

    expect($service->addToSegment($customerB, $segmentA))->toBeFalse();

    expect(fn () => OwnerContext::withOwner($ownerA, fn () => $service->evaluateCustomer($customerB)))
        ->toThrow(AuthorizationException::class);

    OwnerContext::withOwner($ownerB, fn () => $service->evaluateCustomer($customerB));

    expect($customerB->segments()->whereKey($segmentA->getKey())->exists())->toBeFalse();
});

it('enforces owner scoping for addresses', function (): void {
    $ownerA = CustomersTestOwner::query()->create(['name' => 'Owner A']);
    $ownerB = CustomersTestOwner::query()->create(['name' => 'Owner B']);

    $customerA = createIsolationCustomer([
        'first_name' => 'A',
        'last_name' => 'Customer',
        'email' => 'addr-a-' . uniqid() . '@example.com',
        'status' => CustomerStatus::Active,
        'owner_type' => $ownerA->getMorphClass(),
        'owner_id' => $ownerA->getKey(),
    ], $ownerA);

    $customerB = createIsolationCustomer([
        'first_name' => 'B',
        'last_name' => 'Customer',
        'email' => 'addr-b-' . uniqid() . '@example.com',
        'status' => CustomerStatus::Active,
        'owner_type' => $ownerB->getMorphClass(),
        'owner_id' => $ownerB->getKey(),
    ], $ownerB);

    $addressA = OwnerContext::withOwner($ownerA, function (): Address {
        return Address::query()->create([
            'line1' => '123 Owner A',
            'city' => 'KL',
            'postcode' => '50000',
            'country' => 'MY',
        ]);
    });
    OwnerContext::withOwner($ownerA, fn (): mixed => $customerA->attachAddress($addressA, type: 'shipping'));

    $addressB = OwnerContext::withOwner($ownerB, function (): Address {
        return Address::query()->create([
            'line1' => '456 Owner B',
            'city' => 'KL',
            'postcode' => '50000',
            'country' => 'MY',
        ]);
    });
    OwnerContext::withOwner($ownerB, fn (): mixed => $customerB->attachAddress($addressB, type: 'shipping'));

    OwnerContext::withOwner($ownerA, function () use ($addressB, $customerA): void {
        expect(Address::query()->count())->toBe(1);

        expect(fn () => $customerA->attachAddress($addressB, type: 'shipping'))
            ->toThrow(AuthorizationException::class);
    });
});
