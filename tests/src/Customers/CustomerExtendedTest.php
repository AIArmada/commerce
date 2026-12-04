<?php

declare(strict_types=1);

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address as AddressingAddress;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Customers\Enums\CustomerStatus;
use AIArmada\Customers\Models\Customer;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;

describe('Customer Model - Extended Coverage', function (): void {
    describe('Relationships', function (): void {

        it('can attach a reusable addressing address to the customer', function (): void {
            [$customer, $address] = OwnerContext::withOwner(null, function (): array {
                $customer = Customer::create([
                    'first_name' => 'Address',
                    'last_name' => 'Pilot',
                    'email' => 'address-pilot-' . uniqid() . '@example.com',
                    'status' => CustomerStatus::Active,
                ]);
                $address = AddressingAddress::create([
                    'line1' => '1 Shared Street',
                    'city' => 'Kuala Lumpur',
                    'postcode' => '50000',
                    'country_code' => 'MY',
                ]);

                $customer->attachAddress($address, type: 'shipping', isPrimary: true);

                return [$customer, $address];
            });

            expect(OwnerContext::withOwner(null, fn (): bool => $customer->primaryAddress('shipping')?->is($address) ?? false))
                ->toBeTrue()
                ->and(OwnerContext::withOwner(null, fn (): MorphToMany => $customer->addresses()))
                ->toBeInstanceOf(MorphToMany::class)
                ->and(OwnerContext::withOwner(null, fn (): int => $customer->addresses()->count()))
                ->toBe(1);
        });

        it('exposes segment, note, and group relationships', function (): void {
            $customer = new Customer;

            expect($customer->segments())->toBeInstanceOf(BelongsToMany::class)
                ->and($customer->notes())->toBeInstanceOf(HasMany::class)
                ->and($customer->groups())->toBeInstanceOf(BelongsToMany::class);
        });
    });

    it('returns no primary address for an addressless customer', function (): void {
        $customer = Customer::create([
            'first_name' => 'No',
            'last_name' => 'Address',
            'email' => 'no-address-' . uniqid() . '@example.com',
            'status' => CustomerStatus::Active,
        ]);

        expect($customer->primaryAddress('billing'))->toBeNull()
            ->and($customer->primaryAddress('shipping'))->toBeNull();
    });

    describe('Tag Helpers', function (): void {
        it('can tag for segment', function (): void {
            $customer = Customer::create([
                'first_name' => 'Tag',
                'last_name' => 'Test',
                'email' => 'tag-test-' . uniqid() . '@example.com',
                'status' => CustomerStatus::Active,
            ]);

            $customer->tagForSegment(['vip', 'premium']);

            expect(Customer::withSegmentTag('vip')->pluck('id'))->toContain($customer->id);

            expect($customer->tags->where('type', 'segments')->pluck('name')->toArray())
                ->toContain('vip')
                ->toContain('premium');
        });
    });
});
