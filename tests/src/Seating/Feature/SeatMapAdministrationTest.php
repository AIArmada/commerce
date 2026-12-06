<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Seating\Features\Maps\Actions\DeleteSeatMap;
use AIArmada\Seating\Features\Maps\Actions\SaveSeatMap;
use AIArmada\Seating\Features\Maps\Models\Seat;
use AIArmada\Seating\Features\Maps\Models\SeatMap;
use AIArmada\Seating\Features\Maps\Models\SeatSection;
use AIArmada\Seating\Features\Reservations\Models\SeatAllocation;
use AIArmada\Seating\Features\Reservations\Models\SeatHold;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

it('persists structured layout metadata without double encoding', function (): void {
    $map = app(SaveSeatMap::class)->handle([
        'name' => 'Main hall',
        'slug' => 'main-hall',
        'status' => 'active',
        'layout_metadata' => ['rows' => 3],
    ]);

    expect($map->fresh()->layout_metadata)->toBe(['rows' => 3]);

    app(SaveSeatMap::class)->handle([
        'name' => 'Updated hall',
        'slug' => 'main-hall',
        'status' => 'inactive',
    ], $map);

    expect($map->fresh()->name)->toBe('Updated hall')
        ->and($map->fresh()->layout_metadata)->toBe(['rows' => 3]);

    expect(app(DeleteSeatMap::class)->handle($map))->toBeTrue()
        ->and(SeatMap::query()->whereKey($map->getKey())->exists())->toBeFalse();
});

it('rejects a stale host before creating an attached map', function (): void {
    $host = User::factory()->create();
    $stale = clone $host;
    $host->delete();

    expect(fn () => app(SaveSeatMap::class)->handle([
        'name' => 'Stale hall',
        'slug' => 'stale-hall',
        'status' => 'active',
    ], host: $stale))->toThrow(AuthorizationException::class)
        ->and(SeatMap::query()->where('slug', 'stale-hall')->exists())->toBeFalse();
});

it('preserves reservation history when deleting individual seats and sections', function (): void {
    $map = SeatMap::factory()->create();
    $section = SeatSection::factory()->create(['seat_map_id' => $map->id]);
    $seat = Seat::factory()->available()->create(['seat_section_id' => $section->id]);
    $hold = SeatHold::factory()->create(['seat_id' => $seat->id, 'expires_at' => now()->subMinute()]);
    $allocation = SeatAllocation::factory()->create(['seat_id' => $seat->id, 'status' => 'released', 'released_at' => now()]);

    expect(fn () => $seat->delete())->toThrow(ValidationException::class)
        ->and(fn () => $section->delete())->toThrow(ValidationException::class)
        ->and($seat->fresh())->not->toBeNull()
        ->and($section->fresh())->not->toBeNull()
        ->and($hold->fresh())->not->toBeNull()
        ->and($allocation->fresh())->not->toBeNull();
});

it('rejects scalar layout metadata', function (): void {
    expect(fn () => app(SaveSeatMap::class)->handle([
        'name' => 'Invalid hall',
        'slug' => 'invalid-hall',
        'status' => 'active',
        'layout_metadata' => 'not an array',
    ]))->toThrow(ValidationException::class);
});

it('protects occupied layouts and retains reservation history on every map deletion', function (): void {
    $map = SeatMap::factory()->create(['layout_metadata' => ['rows' => 3]]);
    $section = SeatSection::factory()->create(['seat_map_id' => $map->id]);
    $seat = Seat::factory()->create(['seat_section_id' => $section->id]);
    $hold = SeatHold::factory()->create(['seat_id' => $seat->id]);

    $data = [
        'name' => 'Updated hall',
        'slug' => $map->slug,
        'status' => 'active',
        'layout_metadata' => ['rows' => 4],
    ];

    expect(fn () => app(SaveSeatMap::class)->handle($data, $map))->toThrow(ValidationException::class)
        ->and($map->fresh()->layout_metadata)->toBe(['rows' => 3]);

    $hold->update(['expires_at' => now()->subMinute()]);
    $allocation = SeatAllocation::factory()->create(['seat_id' => $seat->id]);

    expect(fn () => app(SaveSeatMap::class)->handle($data, $map))->toThrow(ValidationException::class);

    $allocation->update(['status' => 'released', 'released_at' => now()]);
    expect(app(SaveSeatMap::class)->handle($data, $map)->layout_metadata)->toBe(['rows' => 4]);

    expect(fn () => app(DeleteSeatMap::class)->handle($map))->toThrow(ValidationException::class);

    expect(fn () => $map->fresh()->delete())->toThrow(ValidationException::class)
        ->and($seat->fresh())->not->toBeNull()
        ->and($section->fresh())->not->toBeNull()
        ->and($hold->fresh())->not->toBeNull()
        ->and($allocation->fresh())->not->toBeNull()
        ->and($map->fresh())->not->toBeNull();
});
