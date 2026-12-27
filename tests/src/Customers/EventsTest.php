<?php

declare(strict_types=1);

use AIArmada\Customers\Events\CustomerCreated;
use AIArmada\Customers\Events\CustomerUpdated;
use AIArmada\Customers\Features\Identity\Actions\MergeCustomers;
use AIArmada\Customers\Features\Segmentation\Events\CustomerAddedToSegment;
use AIArmada\Customers\Features\Segmentation\Events\CustomerSegmentChanged;
use AIArmada\Customers\Features\Segmentation\Models\Segment;
use AIArmada\Customers\Models\Customer;
use Illuminate\Support\Facades\Event;

it('preserves customer identity in lifecycle events', function (): void {
    $customer = new Customer;

    expect((new CustomerCreated($customer))->customer)->toBe($customer)
        ->and((new CustomerUpdated($customer))->customer)->toBe($customer);
});

it('preserves customer, segment and action in segmentation events', function (): void {
    $customer = new Customer;
    $segment = new Segment;

    $added = new CustomerAddedToSegment($customer, $segment);
    $changed = new CustomerSegmentChanged($customer, $segment, 'added');
    $removed = new CustomerSegmentChanged($customer, $segment, 'removed');

    expect($added->customer)->toBe($customer)
        ->and($added->segment)->toBe($segment)
        ->and($changed->customer)->toBe($customer)
        ->and($changed->segment)->toBe($segment)
        ->and($changed->action)->toBe('added')
        ->and($removed->customer)->toBe($customer)
        ->and($removed->segment)->toBe($segment)
        ->and($removed->action)->toBe('removed');
});

it('dispatches CustomerUpdated once when merging customers with metadata', function (): void {
    $source = Customer::query()->create([
        'first_name' => 'Merge',
        'last_name' => 'Source',
        'status' => 'active',
    ]);
    $source->forceFill(['metadata' => ['tag' => 'moved']])->saveOrFail();
    $target = Customer::query()->create([
        'first_name' => 'Merge',
        'last_name' => 'Target',
        'status' => 'active',
    ]);

    Event::fake([CustomerUpdated::class]);

    $merged = app(MergeCustomers::class)->execute($target, $source);

    Event::assertDispatchedTimes(CustomerUpdated::class, 1);
    expect($merged->metadata)->toBe(['tag' => 'moved']);
});
