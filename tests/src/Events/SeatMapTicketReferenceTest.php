<?php

declare(strict_types=1);

use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Seating\Features\Maps\Actions\DeleteSeatMap;
use AIArmada\Seating\Features\Maps\Actions\ManageSeatMapAttachment;
use AIArmada\Seating\Features\Maps\Models\Seat;
use AIArmada\Seating\Features\Maps\Models\SeatMap;
use AIArmada\Seating\Features\Maps\Models\SeatSection;
use AIArmada\Ticketing\Features\TicketTypes\Actions\AttachTicketTypeSeatSection;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketTypeSeatingOption;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

it('prevents a referenced map or section from being detached or deleted', function (): void {
    $event = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $ticket = createEventTicketType($occurrence);
    $map = SeatMap::factory()->create(['seatable_type' => $event->getMorphClass(), 'seatable_id' => $event->id]);
    $section = SeatSection::factory()->create(['seat_map_id' => $map->id]);
    $seat = Seat::factory()->create(['seat_section_id' => $section->id]);

    app(AttachTicketTypeSeatSection::class)->handle($occurrence, $event, $ticket->id, $map->id, $section->id);

    expect(fn () => app(ManageSeatMapAttachment::class)->detach($event, $map->id))->toThrow(ValidationException::class)
        ->and(fn () => app(DeleteSeatMap::class)->handle($map))->toThrow(ValidationException::class)
        ->and(fn () => $map->delete())->toThrow(ValidationException::class)
        ->and(fn () => $section->delete())->toThrow(ValidationException::class)
        ->and(fn () => DB::transaction(fn () => DB::table($section->getTable())->where('id', $section->id)->delete()))->toThrow(QueryException::class)
        ->and($map->fresh()->seatable_id)->toBe($event->id)
        ->and($seat->fresh())->not->toBeNull();

    TicketTypeSeatingOption::query()->where('ticket_type_id', $ticket->id)->delete();
    app(ManageSeatMapAttachment::class)->detach($event, $map->id);

    expect($map->fresh()->seatable_id)->toBeNull()
        ->and(app(DeleteSeatMap::class)->handle($map))->toBeTrue();
});
