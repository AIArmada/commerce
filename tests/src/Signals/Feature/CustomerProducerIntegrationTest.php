<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsCustomerProducerTestCase;
use AIArmada\Customers\Events\CustomerCreated;
use AIArmada\Customers\Features\Identity\Actions\CreateCustomer;
use AIArmada\Customers\Models\Customer;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

uses(SignalsCustomerProducerTestCase::class);

it('records real customer creation without copying contact data or escaping the transaction', function (): void {
    Queue::fake();
    $property = TrackedProperty::query()->create(['name' => 'Customer producer', 'slug' => 'customer-producer']);
    $produce = static fn (string $label): Customer => app(CreateCustomer::class)->execute(
        $label . '@example.com',
        ['name' => 'Private Customer', 'company' => 'Private Company'],
        [],
        null,
        true,
    );

    $produce('denied');
    expect(Customer::query()->count())->toBe(1)
        ->and($property->events()->count())->toBe(0);

    $consent = app(ManageSignalConsent::class);
    request()->attributes->set('signals.consent_token', $consent->grant($property->id, 'customer-subject', ['analytics'], CarbonImmutable::now()->addDay()));

    expect(fn () => DB::transaction(function () use ($produce, $property): void {
        $produce('rollback');
        expect(SignalInbox::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->where('status', 'pending')->count())->toBe(1);

        throw new RuntimeException('rollback customer creation');
    }))->toThrow(RuntimeException::class, 'rollback customer creation');
    expect(Customer::query()->count())->toBe(1)
        ->and($property->events()->count())->toBe(0);

    $customer = $produce('allowed');

    app(ProcessSignalInbox::class)->run();

    expect($property->events()->where('event_name', 'customer.created')->count())->toBe(1)
        ->and($customer->resolveEmail())->toBe('allowed@example.com');
    event(new CustomerCreated($customer));
    $signal = $property->events()->where('event_name', 'customer.created')->sole();
    expect($signal->source_event_id)->toBe(hash('sha256', $customer->id))
        ->and($signal->owner_id)->toBe($property->owner_id)
        ->and($signal->owner_type)->toBe($property->owner_type)
        ->and($signal->properties)->toBeNull()
        ->and($signal->revenue_minor)->toBe(0);

    $consent->withdraw($property->id, 'customer-subject');
    $produce('withdrawn');
    expect(Customer::query()->count())->toBe(3)
        ->and($property->events()->count())->toBe(1);
});
