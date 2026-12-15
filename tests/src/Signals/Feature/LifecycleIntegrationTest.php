<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Customers\Events\CustomerCreated;
use AIArmada\Customers\Models\Customer;
use AIArmada\Membership\Events\MembershipApplicationApproved;
use AIArmada\Membership\Models\MembershipApplication;
use AIArmada\Signals\Features\Ingestion\Actions\CommerceSignalsRecorder;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\EntryPoints\Listeners\RecordCommerceSignal;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Illuminate\Support\Str;

uses(SignalsTestCase::class);

it('records opt-in lifecycle events idempotently without copying customer data', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Lifecycle', 'slug' => 'lifecycle', 'type' => 'website', 'currency' => 'USD']);
    $owner = ['owner_type' => $property->owner_type, 'owner_id' => $property->owner_id];
    $customer = (new Customer)->forceFill([...$owner, 'id' => (string) Str::uuid7(), 'first_name' => 'Private name', 'created_at' => now()]);
    $application = (new MembershipApplication)->forceFill([...$owner, 'id' => (string) Str::uuid7(), 'reviewed_at' => now(), 'justification' => 'Private reason']);
    $recorder = app(CommerceSignalsRecorder::class);

    expect($recorder->recordDomainLifecycle(new CustomerCreated($customer)))->toBeNull()
        ->and($recorder->recordDomainLifecycle(new MembershipApplicationApproved($application)))->toBeNull();

    config()->set('signals.integrations.customers.enabled', true);
    config()->set('signals.integrations.membership.enabled', true);

    $listener = app(RecordCommerceSignal::class);
    foreach ([new CustomerCreated($customer), new MembershipApplicationApproved($application)] as $event) {
        $listener->handle($event);
        $listener->handle($event);
    }

    app(ProcessSignalInbox::class)->run();

    $events = SignalEvent::query()->where('tracked_property_id', $property->id)->orderBy('event_name')->get();

    expect($events->pluck('event_name')->all())->toBe(['customer.created', 'membership.application.approved'])
        ->and($events->pluck('source_event_id')->all())->toBe([hash('sha256', $customer->id), hash('sha256', $application->id)])
        ->and($events->sum('revenue_minor'))->toBe(0)
        ->and($events->pluck('currency')->unique()->values()->all())->toBe(['USD']);

    foreach ($events as $event) {
        expect($event->signal_identity_id)->toBeNull()
            ->and($event->properties)->toBeNull()
            ->and($event->idempotency_key)->not->toBeNull();
    }
});
