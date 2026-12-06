<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Seating\Features\Maps\Actions\ManageSeatMapAttachment;
use AIArmada\Seating\Features\Maps\Models\Seat;
use AIArmada\Seating\Features\Maps\Models\SeatMap;
use AIArmada\Seating\Features\Maps\Models\SeatSection;
use AIArmada\Seating\Features\Reservations\Models\SeatHold;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

it('requires authorization for both hosts and refuses to transfer reservation history', function (): void {
    config()->set('events.owner.enabled', false);
    config()->set('seating.owner.enabled', false);
    $actor = User::factory()->create();
    $source = Event::factory()->create();
    $destination = Event::factory()->create();
    $map = SeatMap::factory()->create(['seatable_type' => $source->getMorphClass(), 'seatable_id' => $source->id]);
    $section = SeatSection::factory()->create(['seat_map_id' => $map->id]);
    $seat = Seat::factory()->create(['seat_section_id' => $section->id]);
    $allowDestination = false;

    Gate::before(function ($user, string $ability, array $arguments) use ($actor, $destination, &$allowDestination): ?bool {
        if ($ability !== 'update' || ! $user->is($actor)) {
            return null;
        }

        return ! $arguments[0]->is($destination) || $allowDestination;
    });

    $action = app(ManageSeatMapAttachment::class);

    expect(fn () => $action->transfer($source, $destination, $map->id, $actor))->toThrow(AuthorizationException::class)
        ->and($map->fresh()->seatable_id)->toBe($source->id);

    $allowDestination = true;
    $hold = SeatHold::factory()->create(['seat_id' => $seat->id, 'expires_at' => now()->subMinute()]);

    expect(fn () => $action->transfer($source, $destination, $map->id, $actor))->toThrow(ValidationException::class)
        ->and($map->fresh()->seatable_id)->toBe($source->id);

    $hold->delete();
    $action->transfer($source, $destination, $map->id, $actor);
    $action->transfer($source, $destination, $map->id, $actor);

    expect($map->fresh()->seatable_id)->toBe($destination->id)
        ->and($seat->fresh()->seat_section_id)->toBe($section->id);
});
