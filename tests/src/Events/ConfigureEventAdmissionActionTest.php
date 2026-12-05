<?php

declare(strict_types=1);

use AIArmada\Events\Data\RegistrationMode;
use AIArmada\Events\Features\Catalog\Actions\ConfigureEventAdmissionAction;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Seating\Features\Maps\Models\SeatMap;
use AIArmada\Ticketing\Data\PricingMode;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketTypeSeatingOption;

it('rolls back admission configuration when seating capacity is invalid', function (): void {
    $event = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $ticket = [
        'code' => 'GENERAL',
        'name' => 'General',
        'description' => null,
        'price' => 0,
        'max_quantity' => 2,
        'quota' => 10,
        'seating_mode' => 'general_admission',
    ];
    $seating = [
        'mode' => 'general_admission',
        'sections' => [['name' => 'Hall', 'capacity' => 5]],
    ];
    $action = app(ConfigureEventAdmissionAction::class);
    $priorCapacity = $occurrence->capacity;
    $priorPolicies = $event->accessPolicies()->count();

    expect(fn () => $action->handle($event->id, RegistrationMode::Required, PricingMode::Free, [$ticket], $seating))
        ->toThrow(InvalidArgumentException::class, 'Ticket capacity cannot exceed the seating map capacity.');

    expect($occurrence->fresh()->capacity)->toBe($priorCapacity)
        ->and($occurrence->ticketTypes()->exists())->toBeFalse()
        ->and($event->accessPolicies()->count())->toBe($priorPolicies)
        ->and(SeatMap::query()->forHost($event)->exists())->toBeFalse();

    $seating['sections'][0]['capacity'] = 10;
    $action->handle($event->id, RegistrationMode::Required, PricingMode::Free, [$ticket], $seating);
    $ticketType = $occurrence->ticketTypes()->firstOrFail();

    expect($occurrence->fresh()->capacity)->toBe(10)
        ->and($event->accessPolicies()->whereNull('event_occurrence_id')->whereNull('event_session_id')->firstOrFail()->seating_required)->toBeTrue()
        ->and(TicketTypeSeatingOption::query()->where('ticket_type_id', $ticketType->getKey())->count())->toBe(1);

    $mapId = SeatMap::query()->forHost($event)->sole()->id;
    $action->handle($event->id, RegistrationMode::Required, PricingMode::Free, [$ticket], $seating);

    expect(SeatMap::query()->forHost($event)->sole()->id)->toBe($mapId)
        ->and($occurrence->ticketTypes()->sole()->id)->toBe($ticketType->id)
        ->and(TicketTypeSeatingOption::query()->where('ticket_type_id', $ticketType->getKey())->count())->toBe(1);

    $ticket['quota'] = 9;
    expect(fn () => $action->handle($event->id, RegistrationMode::Required, PricingMode::Free, [$ticket], $seating))
        ->toThrow(InvalidArgumentException::class, 'Event admission has already been configured with different inputs.')
        ->and($occurrence->fresh()->capacity)->toBe(10);
});
