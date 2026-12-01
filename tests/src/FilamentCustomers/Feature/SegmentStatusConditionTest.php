<?php

declare(strict_types=1);

use AIArmada\Customers\Features\Segmentation\Models\Segment;
use AIArmada\Customers\Models\Customer;

beforeEach(function (): void {
    config()->set('customers.owner.enabled', false);
});

it('honors the adapter-stored value_status condition shape when matching customers', function (): void {
    Customer::query()->create([
        'first_name' => 'Active',
        'last_name' => 'Customer',
        'status' => 'active',
        'accepts_marketing' => false,
    ]);

    $suspendedOnly = Segment::query()->create([
        'name' => 'Suspended Only',
        'slug' => 'suspended-only-' . uniqid(),
        'type' => 'custom',
        'is_automatic' => true,
        'conditions' => [['field' => 'status', 'value_status' => 'suspended']],
    ]);

    expect($suspendedOnly->countMatchingCustomers())->toBe(0);

    $activeOnly = Segment::query()->create([
        'name' => 'Active Only',
        'slug' => 'active-only-' . uniqid(),
        'type' => 'custom',
        'is_automatic' => true,
        'conditions' => [['field' => 'status', 'value_boolean' => false, 'value_status' => 'active']],
    ]);

    expect($activeOnly->countMatchingCustomers())->toBe(1);
});
