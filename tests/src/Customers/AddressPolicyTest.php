<?php

declare(strict_types=1);

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Customers\Policies\AddressPolicy;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

require_once __DIR__ . '/Fixtures/CustomersTestOwner.php';

function bindAddressPolicyOwnerResolver(?Model $owner): void
{
    app()->instance(OwnerResolverInterface::class, new class($owner) implements OwnerResolverInterface
    {
        public function __construct(private readonly ?Model $owner) {}

        public function resolve(): ?RecordReference
        {
            return EloquentRecordReference::fromModel($this->owner);
        }
    });
}

/**
 * @param  array<string>  $permissions
 */
function createAddressPolicyTestUser(array $permissions): Authorizable
{
    return new class($permissions) implements Authorizable
    {
        /**
         * @param  array<string>  $permissions
         */
        public function __construct(private readonly array $permissions) {}

        public function can($abilities, $arguments = []): bool
        {
            $abilities = is_array($abilities) ? $abilities : [$abilities];

            return array_intersect($abilities, $this->permissions) !== [];
        }
    };
}

/**
 * @param  array<string, mixed>  $attributes
 */
function createAddressPolicyAddress(array $attributes, ?Model $owner = null): Address
{
    /** @var Address $address */
    $address = OwnerContext::withOwner($owner, fn (): Address => Address::query()->create($attributes));

    return $address;
}

beforeEach(function (): void {
    Schema::dropIfExists('test_owners');

    Schema::create('test_owners', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('name');
        $table->timestamps();
    });

    if (app()->bound(OwnerResolverInterface::class)) {
        app()->forgetInstance(OwnerResolverInterface::class);
        app()->offsetUnset(OwnerResolverInterface::class);
    }

    $this->policy = new AddressPolicy;
    $this->permitted = createAddressPolicyTestUser([
        'customers.addresses.view',
        'customers.addresses.create',
        'customers.addresses.update',
        'customers.addresses.delete',
    ]);
    $this->denied = createAddressPolicyTestUser([]);
});

describe('AddressPolicy', function (): void {
    describe('viewAny', function (): void {
        it('checks viewAny permissions in explicit global context', function (): void {
            expect(OwnerContext::withOwner(null, fn (): bool => $this->policy->viewAny($this->permitted)))->toBeTrue();
            expect(OwnerContext::withOwner(null, fn (): bool => $this->policy->viewAny($this->denied)))->toBeFalse();
            expect(OwnerContext::withOwner(null, fn (): bool => $this->policy->viewAny(null)))->toBeFalse();
        });
    });

    describe('view', function (): void {
        it('denies viewing global address without owner context', function (): void {
            $address = createAddressPolicyAddress([
                'line1' => '123 Test St',
                'city' => 'Test City',
                'postcode' => '12345',
                'country' => 'MY',
                'owner_type' => null,
                'owner_id' => null,
            ], null);

            expect($this->policy->view($this->permitted, $address))->toBeFalse()
                ->and(OwnerContext::withOwner(null, fn (): bool => $this->policy->view($this->permitted, $address)))->toBeTrue();
        });

        it('allows configured global reads only when include_global is enabled', function (): void {
            $owner = CustomersTestOwner::query()->create(['name' => 'Owner A']);
            $address = createAddressPolicyAddress([
                'line1' => '123 Test St',
                'city' => 'Test City',
                'postcode' => '12345',
                'country' => 'MY',
                'owner_type' => null,
                'owner_id' => null,
            ], null);

            bindAddressPolicyOwnerResolver($owner);

            expect($this->policy->view($this->permitted, $address))->toBeFalse();

            config()->set('addressing.owner.include_global', true);

            expect($this->policy->view($this->permitted, $address))->toBeTrue()
                ->and($this->policy->update($this->permitted, $address))->toBeFalse();
        });

        it('denies viewing owner-scoped address without owner resolver', function (): void {
            $owner = CustomersTestOwner::query()->create(['name' => 'Owner A']);

            $address = createAddressPolicyAddress([
                'line1' => '123 Test St',
                'city' => 'Test City',
                'postcode' => '12345',
                'country' => 'MY',
                'owner_type' => $owner->getMorphClass(),
                'owner_id' => $owner->getKey(),
            ], $owner);

            expect($this->policy->view($this->permitted, $address))->toBeFalse();
        });

        it('denies cross-tenant address access when owner resolver is set', function (): void {
            $ownerA = CustomersTestOwner::query()->create(['name' => 'Owner A']);
            $ownerB = CustomersTestOwner::query()->create(['name' => 'Owner B']);

            $addressA = createAddressPolicyAddress([
                'line1' => '123 A St',
                'city' => 'A City',
                'postcode' => '11111',
                'country' => 'MY',
                'owner_type' => $ownerA->getMorphClass(),
                'owner_id' => $ownerA->getKey(),
            ], $ownerA);

            $addressB = createAddressPolicyAddress([
                'line1' => '456 B St',
                'city' => 'B City',
                'postcode' => '22222',
                'country' => 'MY',
                'owner_type' => $ownerB->getMorphClass(),
                'owner_id' => $ownerB->getKey(),
            ], $ownerB);

            bindAddressPolicyOwnerResolver($ownerA);

            expect($this->policy->view($this->permitted, $addressA))->toBeTrue()
                ->and($this->policy->view($this->permitted, $addressB))->toBeFalse();
        });

        it('denies viewing an in-scope address without the view permission', function (): void {
            $address = createAddressPolicyAddress([
                'line1' => '123 Test St',
                'city' => 'Test City',
                'postcode' => '12345',
                'country' => 'MY',
                'owner_type' => null,
                'owner_id' => null,
            ], null);

            expect(OwnerContext::withOwner(null, fn (): bool => $this->policy->view($this->denied, $address)))->toBeFalse();
        });
    });

    describe('create', function (): void {
        it('checks create permissions in explicit global context', function (): void {
            expect(OwnerContext::withOwner(null, fn (): bool => $this->policy->create($this->permitted)))->toBeTrue();
            expect(OwnerContext::withOwner(null, fn (): bool => $this->policy->create($this->denied)))->toBeFalse();
            expect(OwnerContext::withOwner(null, fn (): bool => $this->policy->create(null)))->toBeFalse();
        });
    });

    describe('update', function (): void {
        it('requires permission and explicit global context to update a global address', function (): void {
            $address = createAddressPolicyAddress([
                'line1' => '789 Update St',
                'city' => 'Update City',
                'postcode' => '33333',
                'country' => 'MY',
                'owner_type' => null,
                'owner_id' => null,
            ], null);

            expect($this->policy->update($this->permitted, $address))->toBeFalse()
                ->and(OwnerContext::withOwner(null, fn (): bool => $this->policy->update($this->permitted, $address)))->toBeTrue()
                ->and(OwnerContext::withOwner(null, fn (): bool => $this->policy->update($this->denied, $address)))->toBeFalse()
                ->and(OwnerContext::withOwner(null, fn (): bool => $this->policy->update(null, $address)))->toBeFalse();
        });
    });

    describe('delete', function (): void {
        it('requires permission and explicit global context to delete a global address', function (): void {
            $address = createAddressPolicyAddress([
                'line1' => '999 Delete St',
                'city' => 'Delete City',
                'postcode' => '44444',
                'country' => 'MY',
                'owner_type' => null,
                'owner_id' => null,
            ], null);

            expect($this->policy->delete($this->permitted, $address))->toBeFalse()
                ->and(OwnerContext::withOwner(null, fn (): bool => $this->policy->delete($this->permitted, $address)))->toBeTrue()
                ->and(OwnerContext::withOwner(null, fn (): bool => $this->policy->delete($this->denied, $address)))->toBeFalse()
                ->and(OwnerContext::withOwner(null, fn (): bool => $this->policy->delete(null, $address)))->toBeFalse();
        });
    });
});
