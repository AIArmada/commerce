<?php

declare(strict_types=1);

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Customers\Features\Identity\Models\CustomerNote;
use AIArmada\Customers\Features\Segmentation\Models\CustomerGroup;
use AIArmada\Customers\Features\Segmentation\Models\Segment;
use AIArmada\Customers\Models\Customer;

it('guards identity and privileged customer attributes while allowing profile fields', function (): void {
    $customer = new Customer;
    $customer->fill([
        'id' => 'forged-id',
        'user_id' => 'forged-user-id',
        'status' => 'suspended',
        'is_guest' => true,
        'accepts_marketing' => true,
        'created_at' => '2020-01-01 00:00:00',
        'updated_at' => '2020-01-01 00:00:00',
        'first_name' => 'Jane',
        'last_name' => 'Doe',
        'company' => 'Acme',
    ]);

    expect($customer->id)->toBeNull()
        ->and($customer->user_id)->toBeNull()
        ->and($customer->status->value)->toBe('active')
        ->and($customer->is_guest)->toBeFalse()
        ->and($customer->accepts_marketing)->toBeFalse()
        ->and($customer->created_at)->toBeNull()
        ->and($customer->updated_at)->toBeNull()
        ->and($customer->first_name)->toBe('Jane')
        ->and($customer->last_name)->toBe('Doe')
        ->and($customer->company)->toBe('Acme');
});

it('guards id from mass assignment on related models', function (): void {
    foreach ([new Address, new Segment, new CustomerGroup, new CustomerNote] as $model) {
        $model->fill(['id' => 'forged-id']);

        expect($model->getKey())->toBeNull();
    }
});
