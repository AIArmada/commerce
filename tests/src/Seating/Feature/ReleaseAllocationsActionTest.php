<?php

declare(strict_types=1);

use AIArmada\Seating\Events\SeatAllocationReleased;
use AIArmada\Seating\Features\Maps\Models\Seat;
use AIArmada\Seating\Features\Maps\Models\SeatMap;
use AIArmada\Seating\Features\Maps\Models\SeatSection;
use AIArmada\Seating\Features\Reservations\Actions\ReleaseAllocationsAction;
use AIArmada\Seating\Features\Reservations\Models\SeatAllocation;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $map = SeatMap::factory()->create();
    $section = SeatSection::factory()->create(['seat_map_id' => $map->id]);
    $seat = Seat::factory()->available()->create(['seat_section_id' => $section->id]);
    $this->allocToType = 'pass';
    $this->allocToId = (string) Str::orderedUuid();
    SeatAllocation::factory()->create([
        'seat_id' => $seat->id,
        'allocated_to_type' => $this->allocToType,
        'allocated_to_id' => $this->allocToId,
    ]);
});

it('releases active allocations and records their reason without losing metadata', function (): void {
    SeatAllocation::query()->firstOrFail()->update(['metadata' => ['source' => 'checkout']]);

    $count = app(ReleaseAllocationsAction::class)->handle(
        allocToType: $this->allocToType,
        allocToId: $this->allocToId,
        reason: 'Order cancelled',
    );

    expect($count)->toBe(1);
    $allocation = SeatAllocation::query()->first();
    expect($allocation->status)->toBe('released');
    expect($allocation->released_at)->not->toBeNull()
        ->and($allocation->metadata)->toBe([
            'source' => 'checkout',
            'release_reason' => 'Order cancelled',
        ]);
});

it('releases every active allocation in a batch', function (): void {
    SeatAllocation::factory()->count(2)->create([
        'allocated_to_type' => $this->allocToType,
        'allocated_to_id' => $this->allocToId,
    ]);

    $count = app(ReleaseAllocationsAction::class)->handle(
        allocToType: $this->allocToType,
        allocToId: $this->allocToId,
    );

    expect($count)->toBe(3)
        ->and(SeatAllocation::query()->where('status', 'active')->count())->toBe(0)
        ->and(SeatAllocation::query()->where('status', 'released')->count())->toBe(3);
});

it('returns zero when no active allocations', function (): void {
    SeatAllocation::query()->update(['status' => 'released', 'released_at' => now()]);

    $count = app(ReleaseAllocationsAction::class)->handle(
        allocToType: $this->allocToType,
        allocToId: $this->allocToId,
    );

    expect($count)->toBe(0);
});

it('does not release revoked allocations', function (): void {
    SeatAllocation::query()->update(['status' => 'revoked', 'revoked_at' => now()]);

    $count = app(ReleaseAllocationsAction::class)->handle(
        allocToType: $this->allocToType,
        allocToId: $this->allocToId,
    );

    expect($count)->toBe(0);
});

it('rolls back a release batch when allocation persistence is vetoed', function (): void {
    SeatAllocation::factory()->create([
        'allocated_to_type' => $this->allocToType,
        'allocated_to_id' => $this->allocToId,
    ]);
    $vetoedId = SeatAllocation::query()->orderByDesc('id')->firstOrFail()->getKey();
    $attempted = [];
    Event::fake([SeatAllocationReleased::class]);
    SeatAllocation::saving(static function (SeatAllocation $allocation) use ($vetoedId, &$attempted): ?bool {
        $attempted[] = $allocation->getKey();

        return $allocation->getKey() === $vetoedId ? false : null;
    });

    expect(fn () => app(ReleaseAllocationsAction::class)->handle(
        allocToType: $this->allocToType,
        allocToId: $this->allocToId,
        reason: 'Cancelled order',
    ))->toThrow(RuntimeException::class, 'Seat allocation release persistence was cancelled.');

    expect($attempted)->toHaveCount(2)
        ->and($attempted[1])->toBe($vetoedId)
        ->and(SeatAllocation::query()->where('status', 'active')->count())->toBe(2)
        ->and(SeatAllocation::query()->whereNotNull('released_at')->count())->toBe(0);
    Event::assertNotDispatched(SeatAllocationReleased::class);
});

it('defers SeatAllocationReleased until outer commit and skips dispatch on rollback', function (): void {
    expect(SeatAllocationReleased::class)->toImplement(ShouldDispatchAfterCommit::class);

    $rolledBackAllocation = SeatAllocation::query()->firstOrFail();
    $committedAllocToId = (string) Str::orderedUuid();
    $committedAllocation = SeatAllocation::factory()->create([
        'allocated_to_type' => $this->allocToType,
        'allocated_to_id' => $committedAllocToId,
    ]);
    $received = [];

    Event::listen(SeatAllocationReleased::class, function (SeatAllocationReleased $event) use (&$received): void {
        $received[] = $event->allocation->id;
    });

    expect(fn () => $rolledBackAllocation->getConnection()->transaction(function (): void {
        app(ReleaseAllocationsAction::class)->handle(
            allocToType: $this->allocToType,
            allocToId: $this->allocToId,
            reason: 'Outer rollback',
        );

        throw new RuntimeException('outer rollback');
    }))->toThrow(RuntimeException::class, 'outer rollback');

    expect($received)->toBe([])
        ->and($rolledBackAllocation->refresh()->status)->toBe('active');

    $committedAllocation->getConnection()->transaction(function () use ($committedAllocToId, &$received): void {
        $count = app(ReleaseAllocationsAction::class)->handle(
            allocToType: $this->allocToType,
            allocToId: $committedAllocToId,
            reason: 'Outer commit',
        );

        expect($count)->toBe(1)
            ->and($received)->toBe([]);
    });

    expect($received)->toBe([(string) $committedAllocation->getKey()])
        ->and($committedAllocation->refresh()->status)->toBe('released');
});
