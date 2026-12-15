<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsEventDeliveryProducerTestCase;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Contracts\RegistrationServiceInterface;
use AIArmada\Events\Events\EventRegistrationCreated;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Ticketing\Data\PassIssuanceContext;
use AIArmada\Ticketing\Events\PassIssued;
use AIArmada\Ticketing\Features\Passes\Actions\IssuePassesAction;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\Passes\Queries\MapPassData;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

uses(SignalsEventDeliveryProducerTestCase::class);

it('records actual event registration and pass issuance with distinct transaction boundaries and no participant data', function (): void {
    Queue::fake();
    $owner = User::factory()->create();
    OwnerContext::withOwner($owner, function (): void {
        $property = TrackedProperty::query()->create(['name' => 'Event producer', 'slug' => 'event-producer']);
        $event = Event::factory()->create();
        $ticketType = TicketType::factory()->forHost($event)->create();
        $produce = static function () use ($event, $ticketType): array {
            $registrationId = app(RegistrationServiceInterface::class)->register([
                'event_id' => $event->id,
                'registration_type' => 'individual',
                'status' => 'pending',
                'source' => 'website',
                'total_participants' => 1,
                'participants' => [['name' => 'Private Participant', 'email' => 'participant@example.com', 'is_primary' => true]],
                'items' => [['ticket_type_id' => $ticketType->id, 'quantity' => 1]],
            ]);
            $registration = EventRegistration::query()->findOrFail($registrationId);
            $pass = app(IssuePassesAction::class)->handle(new PassIssuanceContext(
                ticketTypeId: $ticketType->id,
                quantity: 1,
            ))->sole();

            return [$registration, $pass];
        };

        $produce();
        expect(EventRegistration::query()->count())->toBe(1)
            ->and(Pass::query()->count())->toBe(1)
            ->and($property->events()->count())->toBe(0);

        $consent = app(ManageSignalConsent::class);
        request()->attributes->set('signals.consent_token', $consent->grant($property->id, 'event-subject', ['analytics'], CarbonImmutable::now()->addDay()));

        expect(fn () => DB::transaction(function () use ($produce, $property): void {
            $produce();
            expect(SignalInbox::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->where('status', 'pending')->count())->toBe(1)
                ->and($property->events()->where('event_name', 'event.registration.created')->count())->toBe(0)
                ->and($property->events()->where('event_name', 'ticket.pass.issued')->count())->toBe(0);

            throw new RuntimeException('rollback registration and pass');
        }))->toThrow(RuntimeException::class, 'rollback registration and pass');
        expect(EventRegistration::query()->count())->toBe(1)
            ->and(Pass::query()->count())->toBe(1)
            ->and($property->events()->count())->toBe(0);

        [$registration, $pass] = $produce();

        app(ProcessSignalInbox::class)->run();

        expect($property->events()->count())->toBe(2)
            ->and($property->events()->where('event_name', 'event.registration.created')->count())->toBe(1)
            ->and($property->events()->where('event_name', 'ticket.pass.issued')->count())->toBe(1);
        event(new EventRegistrationCreated($registration->id, $event->id, null, null, $property->owner_type, $property->owner_id, CarbonImmutable::instance($registration->created_at)));
        event(new PassIssued(app(MapPassData::class)->handle($pass), CarbonImmutable::instance($pass->issued_at), $property->owner_type, $property->owner_id));

        foreach (['event.registration.created' => $registration->id, 'ticket.pass.issued' => $pass->id] as $name => $sourceId) {
            $signal = $property->events()->where('event_name', $name)->sole();
            expect($signal->source_event_id)->toBe(hash('sha256', $sourceId))
                ->and($signal->owner_id)->toBe($property->owner_id)
                ->and($signal->owner_type)->toBe($property->owner_type)
                ->and($signal->properties)->toBeNull()
                ->and($signal->revenue_minor)->toBe(0)
                ->and($signal->refunded_minor)->toBe(0);
        }

        $consent->withdraw($property->id, 'event-subject');
        $produce();
        expect(EventRegistration::query()->count())->toBe(3)
            ->and(Pass::query()->count())->toBe(3)
            ->and($property->events()->count())->toBe(2);
    });
});
