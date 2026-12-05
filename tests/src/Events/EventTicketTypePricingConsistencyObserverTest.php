<?php

declare(strict_types=1);

use AIArmada\Events\Exceptions\InconsistentTicketTypePricingException;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Ticketing\Data\PricingMode;
use AIArmada\Ticketing\Features\TicketTypes\Actions\EnsureTicketTypeAction;

it('allows free ticket type on free event', function (): void {
    $event = Event::factory()->free()->create();

    $ticketType = createEventTicketType($event, ['price' => 0]);

    expect($ticketType->fresh()?->price)->toBe(0);
});

it('allows paid ticket type on paid event', function (): void {
    $event = Event::factory()->paid()->create();

    $ticketType = createEventTicketType($event, ['price' => 1500]);

    expect($ticketType->fresh()?->price)->toBe(1500);
});

it('allows paid ticket type on paid occurrence scope', function (): void {
    $event = Event::factory()->free()->create();
    $occurrence = EventOccurrence::factory()->paid()->create(['event_id' => $event->id]);

    $ticketType = createEventTicketType($occurrence, ['price' => 1500]);

    expect($ticketType->fresh()?->price)->toBe(1500);
});

it('allows paid ticket type on paid session scope', function (): void {
    $event = Event::factory()->free()->create();
    $occurrence = EventOccurrence::factory()->free()->create(['event_id' => $event->id]);
    $session = EventSession::factory()->paid()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
    ]);

    $ticketType = createEventTicketType($session, ['price' => 1500]);

    expect($ticketType->fresh()?->price)->toBe(1500);
});

it('rejects paid ticket type on free-only event', function (): void {
    $event = Event::factory()->free()->create();
    
    expect(fn () => app(EnsureTicketTypeAction::class)->handle($event, ['price' => 1500]))
        ->toThrow(InconsistentTicketTypePricingException::class);

    expect($event->ticketTypes()->count())->toBe(0);
});

it('rejects free ticket type on paid-only event', function (): void {
    $event = Event::factory()->paid()->create();
    
    expect(fn () => app(EnsureTicketTypeAction::class)->handle($event, ['price' => 0]))
        ->toThrow(InconsistentTicketTypePricingException::class);

    expect($event->ticketTypes()->count())->toBe(0);
});

it('allows both free and paid ticket types on mixed event', function (): void {
    $event = Event::factory()->pricingMode(PricingMode::Mixed)->create();

    createEventTicketType($event, ['price' => 0]);
    createEventTicketType($event, ['price' => 1500]);

    expect($event->ticketTypes()->orderBy('price')->pluck('price')->all())->toBe([0, 1500]);
});
