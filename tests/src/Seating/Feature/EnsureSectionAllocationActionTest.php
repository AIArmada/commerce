<?php

declare(strict_types=1);

use AIArmada\Seating\Exceptions\SectionCapacityExceededException;
use AIArmada\Seating\Features\Maps\Models\SeatMap;
use AIArmada\Seating\Features\Maps\Models\SeatSection;
use AIArmada\Seating\Features\Reservations\Actions\EnsureSectionAllocationAction;
use AIArmada\Seating\Features\Reservations\Models\SeatAllocation;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $map = SeatMap::factory()->create();
    $this->section = SeatSection::factory()->create([
        'seat_map_id' => $map->id,
        'capacity' => 2,
    ]);
});

it('creates allocation when under capacity', function (): void {
    $allocation = app(EnsureSectionAllocationAction::class)->handle(
        sectionId: $this->section->id,
        allocToType: 'pass',
        allocToId: (string) Str::orderedUuid(),
    );

    expect($allocation->fresh()->seat_section_id)->toBe($this->section->id)
        ->and($allocation->fresh()->seat_id)->toBeNull()
        ->and(SeatAllocation::query()->count())->toBe(1);
});

it('throws when section is at capacity', function (): void {
    SeatAllocation::factory()->create([
        'seat_section_id' => $this->section->id,
        'status' => 'active',
    ]);
    SeatAllocation::factory()->create([
        'seat_section_id' => $this->section->id,
        'status' => 'active',
    ]);

    app(EnsureSectionAllocationAction::class)->handle(
        sectionId: $this->section->id,
        allocToType: 'pass',
        allocToId: (string) Str::orderedUuid(),
    );
})->throws(SectionCapacityExceededException::class);

it('ignores released allocations when counting capacity', function (): void {
    SeatAllocation::factory()->released()->create([
        'seat_section_id' => $this->section->id,
    ]);

    $allocation = app(EnsureSectionAllocationAction::class)->handle(
        sectionId: $this->section->id,
        allocToType: 'pass',
        allocToId: (string) Str::orderedUuid(),
    );

    expect($allocation->fresh()->seat_section_id)->toBe($this->section->id)
        ->and(SeatAllocation::query()->where('status', 'active')->count())->toBe(1)
        ->and(SeatAllocation::query()->where('status', 'released')->count())->toBe(1);
});
