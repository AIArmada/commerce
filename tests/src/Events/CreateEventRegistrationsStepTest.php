<?php

declare(strict_types=1);

use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Persistence\CheckoutSessionStore;
use AIArmada\CommerceSupport\Support\CanonicalJson;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Contacting\Data\ContactMethodData;
use AIArmada\Customers\Models\Customer;
use AIArmada\Events\Contracts\RegistrationServiceInterface;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Features\Commerce\EntryPoints\Checkout\CreateEventRegistrationsStep;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderItem;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use Illuminate\Support\Str;

use function Pest\Laravel\mock;

if (! function_exists('createEventsCheckoutSession')) {
    function createEventsCheckoutSession(array $attributes): CheckoutSession
    {
        return CheckoutSession::unguarded(fn (): CheckoutSession => CheckoutSession::query()->create($attributes));
    }
}

beforeEach(function (): void {
    config()->set('events.owner.enabled', true);
    config()->set('checkout.owner.enabled', false);
    config()->set('orders.owner.enabled', true);
    config()->set('customers.owner.enabled', false);
});

it('reuses snapshot participants and uses the purchaser when none were assigned', function (): void {
    OwnerContext::withOwner(null, function (): void {
        $customer = Customer::create([
            'first_name' => 'Maya',
            'last_name' => 'Jones',
        ]);
        $customer->forceFill(['is_guest' => false])->save();
        $customer->addContactMethod(ContactMethodData::email('maya@example.com'));
        $customer->addContactMethod(ContactMethodData::phone('+60111222333', countryCode: 'MY'));

        $event = Event::factory()->create();
        $occurrence = EventOccurrence::factory()->create([
            'event_id' => $event->id,
        ]);

        $snapshotTicketType = createEventTicketType($occurrence, ['price' => 1500]);
        $purchaserTicketType = createEventTicketType($occurrence, ['price' => 1500]);

        $order = Order::factory()->create([
            'customer_type' => $customer->getMorphClass(),
            'customer_id' => $customer->id,
        ]);

        OrderItem::query()->create([
            'id' => (string) Str::uuid(),
            'order_id' => $order->id,
            'purchasable_type' => $snapshotTicketType->getMorphClass(),
            'purchasable_id' => $snapshotTicketType->id,
            'name' => $snapshotTicketType->name,
            'sku' => 'SNAPSHOT-' . Str::upper(Str::random(8)),
            'quantity' => 1,
            'unit_price' => $snapshotTicketType->price,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'currency' => $snapshotTicketType->currency,
        ]);

        OrderItem::query()->create([
            'id' => (string) Str::uuid(),
            'order_id' => $order->id,
            'purchasable_type' => $purchaserTicketType->getMorphClass(),
            'purchasable_id' => $purchaserTicketType->id,
            'name' => $purchaserTicketType->name,
            'sku' => 'PURCHASER-' . Str::upper(Str::random(8)),
            'quantity' => 2,
            'unit_price' => $purchaserTicketType->price,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'currency' => $purchaserTicketType->currency,
        ]);

        $session = createEventsCheckoutSession([
            'cart_id' => (string) Str::uuid(),
            'order_id' => $order->id,
            'cart_snapshot' => [
                'items' => [
                    [
                        'id' => $snapshotTicketType->id,
                        'name' => $snapshotTicketType->name,
                        'price' => $snapshotTicketType->price,
                        'quantity' => 1,
                        'attributes' => [
                            'purchasable_id' => $snapshotTicketType->id,
                            'participants' => [
                                [
                                    'name' => 'Alice Example',
                                    'email' => 'alice@example.com',
                                    'phone' => '+60123456789',
                                    'relationship_to_registrant' => 'spouse',
                                    'age' => 29,
                                    'gender' => 'female',
                                    'is_primary' => true,
                                ],
                            ],
                        ],
                        'associated_model' => [
                            'class' => TicketType::class,
                            'id' => $snapshotTicketType->id,
                        ],
                    ],
                    [
                        'id' => $purchaserTicketType->id,
                        'name' => $purchaserTicketType->name,
                        'price' => $purchaserTicketType->price,
                        'quantity' => 2,
                        'attributes' => [
                            'purchasable_id' => $purchaserTicketType->id,
                        ],
                        'associated_model' => [
                            'class' => TicketType::class,
                            'id' => $purchaserTicketType->id,
                        ],
                    ],
                ],
            ],
        ]);

        $captured = [];

        $registrationService = mock(RegistrationServiceInterface::class);
        $registrationService->shouldReceive('register')
            ->times(3)
            ->andReturnUsing(function (array $data) use (&$captured): string {
                $captured[] = [
                    'ticket_type_id' => $data['items'][0]['ticket_type_id'] ?? null,
                    'participant' => $data['participants'][0] ?? null,
                ];

                return (string) EventRegistration::factory()->create([
                    'event_id' => $data['event_id'] ?? null,
                    'event_occurrence_id' => $data['event_occurrence_id'] ?? null,
                    'event_session_id' => $data['event_session_id'] ?? null,
                ])->getKey();
            });

        $step = app(CreateEventRegistrationsStep::class);
        $result = $step->handle($session->fresh());

        expect($result->isSuccessful())->toBeTrue();

        $capturedByTicketType = collect($captured)->groupBy('ticket_type_id');

        expect(CanonicalJson::normalize($capturedByTicketType->get($snapshotTicketType->id)?->pluck('participant')->values()->all()))->toBe(CanonicalJson::normalize([
            [
                'name' => 'Alice Example',
                'email' => 'alice@example.com',
                'phone' => '+60123456789',
                'relationship_to_registrant' => 'spouse',
                'age' => 29,
                'gender' => 'female',
                'is_primary' => true,
            ],
        ]))->and(CanonicalJson::normalize($capturedByTicketType->get($purchaserTicketType->id)?->pluck('participant')->values()->all()))->toBe(CanonicalJson::normalize([
            [
                'name' => 'Maya Jones',
                'email' => 'maya@example.com',
                'phone' => '+60111222333',
                'is_primary' => true,
            ],
            [
                'name' => 'Maya Jones #2',
                'is_primary' => false,
            ],
        ]));
    });
});

it('uses the customer contact methods when purchaser participants are built', function (): void {
    OwnerContext::withOwner(null, function (): void {
        $customer = Customer::create([
            'first_name' => 'Raw',
            'last_name' => 'Source',
        ]);
        $customer->forceFill(['is_guest' => false])->save();

        $customer->addContactMethod(ContactMethodData::email('stale@example.com'));
        $customer->addContactMethod(ContactMethodData::phone('+60987654321', countryCode: 'MY'));

        $event = Event::factory()->create();
        $occurrence = EventOccurrence::factory()->create([
            'event_id' => $event->id,
        ]);

        $ticketType = createEventTicketType($occurrence, ['price' => 1500]);

        $order = Order::factory()->create([
            'customer_type' => $customer->getMorphClass(),
            'customer_id' => $customer->id,
        ]);

        OrderItem::query()->create([
            'id' => (string) Str::uuid(),
            'order_id' => $order->id,
            'purchasable_type' => $ticketType->getMorphClass(),
            'purchasable_id' => $ticketType->id,
            'name' => $ticketType->name,
            'sku' => 'RAW-PURCHASER-' . Str::upper(Str::random(8)),
            'quantity' => 1,
            'unit_price' => $ticketType->price,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'currency' => $ticketType->currency,
        ]);

        $session = createEventsCheckoutSession([
            'cart_id' => (string) Str::uuid(),
            'order_id' => $order->id,
            'cart_snapshot' => [
                'items' => [
                    [
                        'id' => $ticketType->id,
                        'name' => $ticketType->name,
                        'price' => $ticketType->price,
                        'quantity' => 1,
                        'attributes' => [
                            'purchasable_id' => $ticketType->id,
                        ],
                        'associated_model' => [
                            'class' => TicketType::class,
                            'id' => $ticketType->id,
                        ],
                    ],
                ],
            ],
        ]);

        $captured = [];

        $registrationService = mock(RegistrationServiceInterface::class);
        $registrationService->shouldReceive('register')
            ->once()
            ->andReturnUsing(function (array $data) use (&$captured): string {
                $captured[] = $data['participants'][0] ?? null;

                return (string) EventRegistration::factory()->create([
                    'event_id' => $data['event_id'] ?? null,
                    'event_occurrence_id' => $data['event_occurrence_id'] ?? null,
                    'event_session_id' => $data['event_session_id'] ?? null,
                ])->getKey();
            });

        $step = app(CreateEventRegistrationsStep::class);
        $result = $step->handle($session->fresh());

        expect($result->isSuccessful())->toBeTrue()
            ->and($captured)->toHaveCount(1)
            ->and(CanonicalJson::normalize($captured[0]))->toBe(CanonicalJson::normalize([
                'name' => 'Raw Source',
                'email' => 'stale@example.com',
                'phone' => '+60987654321',
                'is_primary' => true,
            ]));
    });
});

it('routes registrations to the matching event scope for event, occurrence, and session ticket types', function (): void {
    OwnerContext::withOwner(null, function (): void {
        $event = Event::factory()->create();
        $occurrence = EventOccurrence::factory()->create([
            'event_id' => $event->id,
        ]);
        $session = EventSession::factory()->create([
            'event_id' => $event->id,
            'event_occurrence_id' => $occurrence->id,
        ]);

        $eventTicketType = createEventTicketType($event, ['price' => 1500]);
        $occurrenceTicketType = createEventTicketType($occurrence, ['price' => 1500]);
        $sessionTicketType = createEventTicketType($session, ['price' => 1500]);

        $order = Order::factory()->create();

        $eventOrderItem = OrderItem::query()->create([
            'id' => (string) Str::uuid(),
            'order_id' => $order->id,
            'purchasable_type' => $eventTicketType->getMorphClass(),
            'purchasable_id' => $eventTicketType->id,
            'name' => $eventTicketType->name,
            'sku' => 'EVENT-' . Str::upper(Str::random(8)),
            'quantity' => 1,
            'unit_price' => $eventTicketType->price,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'currency' => $eventTicketType->currency,
        ]);

        $occurrenceOrderItem = OrderItem::query()->create([
            'id' => (string) Str::uuid(),
            'order_id' => $order->id,
            'purchasable_type' => $occurrenceTicketType->getMorphClass(),
            'purchasable_id' => $occurrenceTicketType->id,
            'name' => $occurrenceTicketType->name,
            'sku' => 'OCC-' . Str::upper(Str::random(8)),
            'quantity' => 1,
            'unit_price' => $occurrenceTicketType->price,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'currency' => $occurrenceTicketType->currency,
        ]);

        $sessionOrderItem = OrderItem::query()->create([
            'id' => (string) Str::uuid(),
            'order_id' => $order->id,
            'purchasable_type' => $sessionTicketType->getMorphClass(),
            'purchasable_id' => $sessionTicketType->id,
            'name' => $sessionTicketType->name,
            'sku' => 'SES-' . Str::upper(Str::random(8)),
            'quantity' => 1,
            'unit_price' => $sessionTicketType->price,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'currency' => $sessionTicketType->currency,
        ]);

        $checkoutSession = createEventsCheckoutSession([
            'cart_id' => (string) Str::uuid(),
            'order_id' => $order->id,
            'cart_snapshot' => [
                'items' => [
                    [
                        'id' => $eventTicketType->id,
                        'name' => $eventTicketType->name,
                        'price' => $eventTicketType->price,
                        'quantity' => 1,
                        'attributes' => [
                            'purchasable_id' => $eventTicketType->id,
                            'participants' => [
                                [
                                    'name' => 'Event Scope',
                                    'is_primary' => true,
                                ],
                            ],
                        ],
                        'associated_model' => [
                            'class' => TicketType::class,
                            'id' => $eventTicketType->id,
                        ],
                    ],
                    [
                        'id' => $occurrenceTicketType->id,
                        'name' => $occurrenceTicketType->name,
                        'price' => $occurrenceTicketType->price,
                        'quantity' => 1,
                        'attributes' => [
                            'purchasable_id' => $occurrenceTicketType->id,
                            'participants' => [
                                [
                                    'name' => 'Occurrence Scope',
                                    'is_primary' => true,
                                ],
                            ],
                        ],
                        'associated_model' => [
                            'class' => TicketType::class,
                            'id' => $occurrenceTicketType->id,
                        ],
                    ],
                    [
                        'id' => $sessionTicketType->id,
                        'name' => $sessionTicketType->name,
                        'price' => $sessionTicketType->price,
                        'quantity' => 1,
                        'attributes' => [
                            'purchasable_id' => $sessionTicketType->id,
                            'participants' => [
                                [
                                    'name' => 'Session Scope',
                                    'is_primary' => true,
                                ],
                            ],
                        ],
                        'associated_model' => [
                            'class' => TicketType::class,
                            'id' => $sessionTicketType->id,
                        ],
                    ],
                ],
            ],
        ]);

        $captured = [];

        $registrationService = mock(RegistrationServiceInterface::class);
        $registrationService->shouldReceive('register')
            ->times(3)
            ->andReturnUsing(function (array $data) use (&$captured): string {
                $captured[] = [
                    'ticket_type_id' => $data['items'][0]['ticket_type_id'] ?? null,
                    'event_id' => $data['event_id'] ?? null,
                    'event_occurrence_id' => $data['event_occurrence_id'] ?? null,
                    'event_session_id' => $data['event_session_id'] ?? null,
                    'participant_name' => $data['participants'][0]['name'] ?? null,
                ];

                return (string) EventRegistration::factory()->create([
                    'event_id' => $data['event_id'] ?? null,
                    'event_occurrence_id' => $data['event_occurrence_id'] ?? null,
                    'event_session_id' => $data['event_session_id'] ?? null,
                ])->getKey();
            });

        $step = app(CreateEventRegistrationsStep::class);
        $result = $step->handle($checkoutSession->fresh());

        expect($result->isSuccessful())->toBeTrue();

        $capturedByTicketType = collect($captured)->keyBy('ticket_type_id');

        expect($capturedByTicketType->get($eventTicketType->id))->toMatchArray([
            'event_id' => $event->id,
            'event_occurrence_id' => null,
            'event_session_id' => null,
            'participant_name' => 'Event Scope',
        ]);

        expect($capturedByTicketType->get($occurrenceTicketType->id))->toMatchArray([
            'event_id' => $event->id,
            'event_occurrence_id' => $occurrence->id,
            'event_session_id' => null,
            'participant_name' => 'Occurrence Scope',
        ]);

        expect($capturedByTicketType->get($sessionTicketType->id))->toMatchArray([
            'event_id' => $event->id,
            'event_occurrence_id' => $occurrence->id,
            'event_session_id' => $session->id,
            'participant_name' => 'Session Scope',
        ]);

        expect($eventOrderItem->fresh()->exists)->toBeTrue()
            ->and($occurrenceOrderItem->fresh()->exists)->toBeTrue()
            ->and($sessionOrderItem->fresh()->exists)->toBeTrue();
    });
});

it('compensates only registrations recorded by the checkout step', function (): void {
    OwnerContext::withOwner(null, function (): void {
        $event = Event::factory()->create();
        $registration = EventRegistration::factory()->create([
            'event_id' => $event->id,
            'registration_type' => 'individual',
            'status' => 'confirmed',
            'source' => 'order',
            'total_participants' => 1,
            'currency' => 'MYR',
        ]);
        $session = createEventsCheckoutSession([
            'cart_id' => (string) Str::uuid(),
            'cart_snapshot' => [],
        ]);
        CheckoutSessionStore::setStepData($session, 'create_event_registrations', [
            'registration_ids' => [$registration->id],
            'order_item_options' => [],
        ]);

        $registrationService = mock(RegistrationServiceInterface::class);
        $registrationService->shouldReceive('cancel')
            ->once()
            ->withArgs(fn (string $registrationId, ?string $reason): bool => $registrationId === (string) $registration->getKey()
                && $reason === 'Checkout compensation');
        app()->instance(RegistrationServiceInterface::class, $registrationService);

        $result = app(CreateEventRegistrationsStep::class)->compensate($session->fresh());

        expect($result->isCompensated())->toBeTrue()
            ->and($result->data['cancelled'])->toBe(1);
    });
});
