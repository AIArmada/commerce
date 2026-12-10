<?php

declare(strict_types=1);

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Contacting\Data\ContactMethodData;
use AIArmada\Customers\Features\Identity\Actions\CreateCustomer;
use AIArmada\Customers\Features\Identity\Actions\CustomerResolver;
use AIArmada\Customers\Features\Identity\Actions\LinkCustomerToPerson;
use AIArmada\Customers\Features\Identity\Actions\LinkCustomerToUser;
use AIArmada\Customers\Features\Identity\Actions\UpdateCustomerProfile;
use AIArmada\Customers\Features\Identity\Support\CustomerProfileNormalizer;
use AIArmada\Customers\Features\Segmentation\Models\CustomerGroup;
use AIArmada\Customers\Features\Segmentation\Models\Segment;
use AIArmada\Customers\Models\Customer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

require_once __DIR__ . '/Fixtures/CustomersTestOwner.php';

/**
 * @param  array<string, mixed>  $attributes
 */
function createResolverTestCustomer(array $attributes): Customer
{
    $restricted = [];

    foreach (['user_id', 'status', 'is_guest', 'accepts_marketing', 'created_at', 'updated_at'] as $key) {
        if (array_key_exists($key, $attributes)) {
            $restricted[$key] = $attributes[$key];
            unset($attributes[$key]);
        }
    }

    $customer = Customer::query()->create($attributes);

    if ($restricted !== []) {
        $customer->forceFill($restricted)->save();
    }

    return $customer;
}

beforeEach(function (): void {
    Schema::dropIfExists('test_owners');

    Schema::create('test_owners', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('name');
        $table->timestamps();
    });
});

describe('CustomerResolver', function (): void {
    it('does not resolve a non-guest customer by email for unauthenticated checkouts', function (): void {
        $resolver = new CustomerResolver(new CreateCustomer(new CustomerProfileNormalizer, new LinkCustomerToPerson), new UpdateCustomerProfile(new CustomerProfileNormalizer, new LinkCustomerToPerson), new LinkCustomerToUser);

        $email = 'registered-' . uniqid() . '@example.com';

        $existing = createResolverTestCustomer([
            'first_name' => 'Registered',
            'last_name' => 'Customer',
            'email' => $email,
            'status' => 'active',
            'is_guest' => false,
            'user_id' => (string) fake()->uuid(),
        ]);
        $existing->addContactMethod(ContactMethodData::email($email));

        $resolved = $resolver->resolve(
            user: null,
            sessionCustomer: null,
            billingData: [
                'email' => $email,
                'line1' => '123 Changed Street',
                'city' => 'Kuala Lumpur',
                'postcode' => '50000',
                'country' => 'MY',
            ],
            shippingData: []
        );

        expect($resolved)->toBeNull();

        expect(Address::query()->count())->toBe(0);

        expect($existing->fresh())
            ->not->toBeNull()
            ->and($existing->fresh()?->is_guest)->toBeFalse();
    });

    it('resolves existing guest customer by email for unauthenticated checkouts', function (): void {
        $resolver = new CustomerResolver(new CreateCustomer(new CustomerProfileNormalizer, new LinkCustomerToPerson), new UpdateCustomerProfile(new CustomerProfileNormalizer, new LinkCustomerToPerson), new LinkCustomerToUser);

        $owner = CustomersTestOwner::query()->create(['name' => 'Resolver Owner']);
        $email = 'guest-' . uniqid() . '@example.com';

        [$guest, $resolved] = OwnerContext::withOwner($owner, function () use ($email, $resolver): array {
            $guest = createResolverTestCustomer([
                'first_name' => 'Guest',
                'last_name' => 'Customer',
                'email' => $email,
                'status' => 'active',
                'is_guest' => true,
                'user_id' => null,
            ]);
            $guest->addContactMethod(ContactMethodData::email($email));

            $resolved = $resolver->resolve(
                user: null,
                sessionCustomer: null,
                billingData: [
                    'email' => $email,
                    'line1' => '123 Guest Street',
                    'city' => 'Kuala Lumpur',
                    'postcode' => '50000',
                    'country' => 'MY',
                ],
                shippingData: []
            );

            expect($guest->fresh()?->addresses()->count())->toBe(1);

            return [$guest, $resolved];
        });

        expect($resolved)
            ->not->toBeNull()
            ->and($resolved?->id)->toBe($guest->id);
    });

    it('does not reuse a guest without a canonical contact method', function (): void {
        $resolver = new CustomerResolver(new CreateCustomer(new CustomerProfileNormalizer, new LinkCustomerToPerson), new UpdateCustomerProfile(new CustomerProfileNormalizer, new LinkCustomerToPerson), new LinkCustomerToUser);

        $owner = CustomersTestOwner::query()->create(['name' => 'Resolver Owner']);
        $email = 'legacy-guest-' . uniqid() . '@example.com';

        [$guest, $resolved] = OwnerContext::withOwner($owner, function () use ($email, $resolver): array {
            $guest = createResolverTestCustomer([
                'first_name' => 'Legacy',
                'last_name' => 'Guest',
                'email' => $email,
                'status' => 'active',
                'is_guest' => true,
                'user_id' => null,
            ]);

            $resolved = $resolver->resolve(
                user: null,
                sessionCustomer: null,
                billingData: [
                    'email' => $email,
                    'line1' => '123 Legacy Street',
                    'city' => 'Kuala Lumpur',
                    'postcode' => '50000',
                    'country' => 'MY',
                ],
                shippingData: [],
            );

            return [$guest, $resolved];
        });

        expect($resolved)
            ->not->toBeNull()
            ->and($resolved?->id)->not->toBe($guest->id)
            ->and(OwnerContext::withOwner($owner, fn (): ?string => $resolved?->resolveEmail()))->toBe($email)
            ->and(OwnerContext::withOwner($owner, fn (): int => $guest->addresses()->count()))->toBe(0);
    });

    it('resolves existing guest customer by email contact method using its canonical normalized value', function (): void {
        $resolver = new CustomerResolver(new CreateCustomer(new CustomerProfileNormalizer, new LinkCustomerToPerson), new UpdateCustomerProfile(new CustomerProfileNormalizer, new LinkCustomerToPerson), new LinkCustomerToUser);

        $owner = CustomersTestOwner::query()->create(['name' => 'Resolver Owner']);
        $email = 'normalized-contact-' . uniqid() . '@example.com';

        [$guest, $resolved] = OwnerContext::withOwner($owner, function () use ($email, $resolver): array {
            $guest = createResolverTestCustomer([
                'first_name' => 'Canonical',
                'last_name' => 'Contact',
                'email' => 'different-' . uniqid() . '@example.com',
                'status' => 'active',
                'is_guest' => true,
                'user_id' => null,
            ]);
            $contactMethod = $guest->addContactMethod(ContactMethodData::email(mb_strtoupper($email)));
            expect($contactMethod->normalized_value)->toBe($email);

            $resolved = $resolver->resolve(
                user: null,
                sessionCustomer: null,
                billingData: [
                    'email' => $email,
                    'line1' => '123 Canonical Street',
                    'city' => 'Kuala Lumpur',
                    'postcode' => '50000',
                    'country' => 'MY',
                ],
                shippingData: [],
            );

            return [$guest, $resolved];
        });

        expect($resolved)
            ->not->toBeNull()
            ->and($resolved?->id)->toBe($guest->id);
    });

    it('syncs purchaser company onto an existing guest customer resolved by email', function (): void {
        $resolver = new CustomerResolver(new CreateCustomer(new CustomerProfileNormalizer, new LinkCustomerToPerson), new UpdateCustomerProfile(new CustomerProfileNormalizer, new LinkCustomerToPerson), new LinkCustomerToUser);

        $owner = CustomersTestOwner::query()->create(['name' => 'Resolver Owner']);

        [$guest, $resolved] = OwnerContext::withOwner($owner, function () use ($resolver): array {
            $email = 'existing-guest-' . uniqid() . '@example.com';

            $guest = createResolverTestCustomer([
                'first_name' => 'Existing',
                'last_name' => 'Guest',
                'email' => $email,
                'status' => 'active',
                'is_guest' => true,
                'company' => null,
                'user_id' => null,
            ]);
            $guest->addContactMethod(ContactMethodData::email($email));

            $resolved = $resolver->resolve(
                user: null,
                sessionCustomer: null,
                billingData: [
                    'email' => $email,
                    'name' => 'Existing Guest Example',
                    'company' => 'Example Labs Sdn Bhd',
                ],
                shippingData: [],
            );

            return [$guest, $resolved];
        });

        expect($resolved)
            ->not->toBeNull()
            ->and($resolved?->id)->toBe($guest->id)
            ->and($resolved?->company)->toBe('Example Labs Sdn Bhd')
            ->and($resolved?->full_name)->toBe('Existing Guest Example');
    });

    it('merges segment and group memberships into the target customer', function (): void {
        $resolver = new CustomerResolver(new CreateCustomer(new CustomerProfileNormalizer, new LinkCustomerToPerson), new UpdateCustomerProfile(new CustomerProfileNormalizer, new LinkCustomerToPerson), new LinkCustomerToUser);

        $source = createResolverTestCustomer([
            'first_name' => 'Source',
            'last_name' => 'Guest',
            'email' => 'source-' . uniqid() . '@example.com',
            'status' => 'active',
            'is_guest' => true,
        ]);

        $target = createResolverTestCustomer([
            'first_name' => 'Target',
            'last_name' => 'User',
            'email' => 'target-' . uniqid() . '@example.com',
            'status' => 'active',
            'is_guest' => false,
        ]);

        $segment = Segment::query()->create([
            'name' => 'Merge Segment ' . uniqid(),
            'slug' => 'merge-segment-' . uniqid(),
            'is_automatic' => false,
        ]);

        $group = CustomerGroup::query()->create([
            'name' => 'Merge Group ' . uniqid(),
            'is_active' => true,
        ]);

        $source->segments()->attach($segment->id);
        $source->groups()->attach($group->id, ['role' => 'member', 'joined_at' => now()]);

        $merged = $resolver->mergeCustomers($source, $target);

        expect($merged->id)->toBe($target->id);
        expect($merged->segments()->whereKey($segment->id)->exists())->toBeTrue();
        expect($merged->groups()->whereKey($group->id)->exists())->toBeTrue();
        expect(Customer::query()->whereKey($source->id)->exists())->toBeFalse();
    });

    it('preserves multi-word names and purchaser company when creating a guest customer', function (): void {
        $resolver = new CustomerResolver(new CreateCustomer(new CustomerProfileNormalizer, new LinkCustomerToPerson), new UpdateCustomerProfile(new CustomerProfileNormalizer, new LinkCustomerToPerson), new LinkCustomerToUser);

        $resolved = $resolver->resolve(
            user: null,
            sessionCustomer: null,
            billingData: [
                'email' => 'multi-name-' . uniqid() . '@example.com',
                'name' => 'Saiffil Checkout QA',
                'company' => 'Example Sdn Bhd',
            ],
            shippingData: [],
        );

        expect($resolved)
            ->not->toBeNull()
            ->and($resolved?->first_name)->toBe('Saiffil')
            ->and($resolved?->last_name)->toBe('Checkout QA')
            ->and($resolved?->company)->toBe('Example Sdn Bhd')
            ->and($resolved?->full_name)->toBe('Saiffil Checkout QA');
    });

    it('promotes an existing guest customer by email when the authenticated user has no customer yet', function (): void {
        $resolver = new CustomerResolver(new CreateCustomer(new CustomerProfileNormalizer, new LinkCustomerToPerson), new UpdateCustomerProfile(new CustomerProfileNormalizer, new LinkCustomerToPerson), new LinkCustomerToUser);

        $email = 'promote-existing-guest-' . uniqid() . '@example.com';

        $user = User::factory()->create([
            'email' => $email,
            'name' => 'Registered Guest Merge',
        ]);

        $owner = CustomersTestOwner::query()->create(['name' => 'Resolver Owner']);

        [$guest, $resolved] = OwnerContext::withOwner($owner, function () use ($email, $resolver, $user): array {
            $guest = createResolverTestCustomer([
                'first_name' => 'Guest',
                'last_name' => 'Before Login',
                'email' => $email,
                'status' => 'active',
                'is_guest' => true,
                'user_id' => null,
            ]);
            $guest->addContactMethod(ContactMethodData::email($email));

            $resolved = $resolver->resolve(
                user: $user,
                sessionCustomer: null,
                billingData: [
                    'email' => $email,
                    'line1' => '123 Upgrade Street',
                    'city' => 'Kuala Lumpur',
                    'postcode' => '50000',
                    'country' => 'MY',
                ],
                shippingData: []
            );

            expect($guest->fresh()?->addresses()->count())->toBe(1);

            return [$guest, $resolved];
        });

        expect($resolved)
            ->not->toBeNull()
            ->and($resolved?->id)->toBe($guest->id)
            ->and((string) $resolved?->user_id)->toBe((string) $user->getKey())
            ->and($resolved?->is_guest)->toBeFalse();
    });

    it('isolates the same guest email between owners', function (): void {
        config()->set('customers.owner.enabled', true);
        config()->set('customers.owner.include_global', false);

        $resolver = new CustomerResolver(new CreateCustomer(new CustomerProfileNormalizer, new LinkCustomerToPerson), new UpdateCustomerProfile(new CustomerProfileNormalizer, new LinkCustomerToPerson), new LinkCustomerToUser);
        $ownerA = CustomersTestOwner::query()->create(['name' => 'Owner A']);
        $ownerB = CustomersTestOwner::query()->create(['name' => 'Owner B']);
        $email = 'shared-guest-' . uniqid() . '@example.com';

        $customerA = OwnerContext::withOwner($ownerA, fn (): Customer => (new CreateCustomer(new CustomerProfileNormalizer, new LinkCustomerToPerson))->execute(
            $email,
            ['name' => 'Owner A Guest'],
            [],
            null,
            true,
        ));

        $unscopedGuest = OwnerContext::withOwner($ownerB, function () use ($email, $resolver): ?Customer {
            return $resolver->resolveExisting(
                user: null,
                sessionCustomer: null,
                billingData: ['email' => $email],
                shippingData: [],
            );
        });

        $customerB = OwnerContext::withOwner($ownerB, function () use ($email, $resolver): ?Customer {
            return $resolver->resolve(
                user: null,
                sessionCustomer: null,
                billingData: ['email' => $email, 'name' => 'Owner B Guest'],
                shippingData: [],
            );
        });

        expect($unscopedGuest)->toBeNull()
            ->and($customerB)->not->toBeNull()
            ->and($customerB?->getKey())->not->toBe($customerA->getKey())
            ->and(OwnerContext::withOwner($ownerA, fn (): int => Customer::query()
                ->whereHas('contactMethods', fn (Builder $query): Builder => $query->where('type', 'email')->where('value', $email))
                ->count()))->toBe(1)
            ->and(OwnerContext::withOwner($ownerB, fn (): int => Customer::query()
                ->whereHas('contactMethods', fn (Builder $query): Builder => $query->where('type', 'email')->where('value', $email))
                ->count()))->toBe(1);
    });

    it('rejects duplicate customer emails within one owner scope', function (): void {
        config()->set('customers.owner.enabled', true);
        config()->set('customers.owner.include_global', false);

        $owner = CustomersTestOwner::query()->create(['name' => 'Owner']);
        $email = 'duplicate-' . uniqid() . '@example.com';
        $createCustomer = new CreateCustomer(new CustomerProfileNormalizer, new LinkCustomerToPerson);

        $first = OwnerContext::withOwner($owner, fn (): Customer => $createCustomer->execute(
            $email,
            ['name' => 'First Customer'],
            [],
            null,
            true,
        ));
        $second = OwnerContext::withOwner($owner, fn (): Customer => $createCustomer->execute(
            'second-' . uniqid() . '@example.com',
            ['name' => 'Second Customer'],
            [],
            null,
            true,
        ));

        expect(fn () => OwnerContext::withOwner($owner, function () use ($createCustomer, $email): Customer {
            return $createCustomer->execute(
                mb_strtoupper($email),
                ['name' => 'Duplicate Customer'],
                [],
                null,
                true,
            );
        }))->toThrow(ValidationException::class);

        expect(fn () => OwnerContext::withOwner($owner, function () use ($email, $second): void {
            (new UpdateCustomerProfile(new CustomerProfileNormalizer, new LinkCustomerToPerson))->execute(
                $second,
                ['email' => $email],
                [],
                null,
            );
        }))->toThrow(ValidationException::class);
    });
});
