<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Seating\Features\Maps\Models\Seat;
use AIArmada\Seating\Features\Maps\Models\SeatMap;
use AIArmada\Seating\Features\Maps\Models\SeatSection;
use AIArmada\Seating\Features\Reservations\EntryPoints\Console\ReleaseExpiredHoldsCommand;
use AIArmada\Seating\Features\Reservations\Models\SeatHold;
use Carbon\CarbonImmutable;

beforeEach(function (): void {
    $map = SeatMap::factory()->create();
    $section = SeatSection::factory()->create(['seat_map_id' => $map->id]);
    $this->seat = Seat::factory()->available()->create(['seat_section_id' => $section->id]);
});

it('releases expired holds', function (): void {
    $expired = SeatHold::factory()->expired()->create(['seat_id' => $this->seat->id]);
    $active = SeatHold::factory()->create(['seat_id' => $this->seat->id]);

    $this->artisan(ReleaseExpiredHoldsCommand::class)
        ->assertSuccessful();

    expect(SeatHold::query()->whereKey($expired->id)->exists())->toBeFalse()
        ->and(SeatHold::query()->whereKey($active->id)->exists())->toBeTrue();
});

it('reports zero when no holds are expired', function (): void {
    SeatHold::factory()->create(['seat_id' => $this->seat->id]);

    $this->artisan(ReleaseExpiredHoldsCommand::class)
        ->assertSuccessful();

    expect(SeatHold::count())->toBe(1);
});

it('releases expired holds across owners when no request owner is active', function (): void {
    $ownerA = User::query()->create([
        'name' => 'Seating Owner A',
        'email' => 'seating-owner-a@example.com',
        'password' => 'secret',
    ]);

    $ownerB = User::query()->create([
        'name' => 'Seating Owner B',
        'email' => 'seating-owner-b@example.com',
        'password' => 'secret',
    ]);

    $makeSeat = function (): Seat {
        $map = SeatMap::factory()->create();
        $section = SeatSection::factory()->create(['seat_map_id' => $map->id]);

        return Seat::factory()->available()->create(['seat_section_id' => $section->id]);
    };

    $expiredA = OwnerContext::withOwner($ownerA, fn (): SeatHold => SeatHold::factory()->expired()->create([
        'seat_id' => $makeSeat()->id,
    ]));
    $expiredB = OwnerContext::withOwner($ownerB, fn (): SeatHold => SeatHold::factory()->expired()->create([
        'seat_id' => $makeSeat()->id,
    ]));
    $activeB = OwnerContext::withOwner($ownerB, fn (): SeatHold => SeatHold::factory()->create([
        'seat_id' => $makeSeat()->id,
    ]));

    $this->artisan(ReleaseExpiredHoldsCommand::class)
        ->assertSuccessful();

    OwnerContext::withOwner(null, function () use ($expiredA, $expiredB, $activeB): void {
        expect(SeatHold::query()->withoutOwnerScope()->whereKey($expiredA->id)->exists())->toBeFalse()
            ->and(SeatHold::query()->withoutOwnerScope()->whereKey($expiredB->id)->exists())->toBeFalse()
            ->and(SeatHold::query()->withoutOwnerScope()->whereKey($activeB->id)->exists())->toBeTrue();
    });
});

it('preserves expired holds that have already been converted', function (): void {
    $converted = SeatHold::factory()->expired()->converted()->create(['seat_id' => $this->seat->id]);
    $expired = SeatHold::factory()->expired()->create(['seat_id' => $this->seat->id]);

    $this->artisan(ReleaseExpiredHoldsCommand::class, ['--chunk' => 1])
        ->assertSuccessful();

    expect(SeatHold::query()->whereKey($converted->id)->exists())->toBeTrue()
        ->and(SeatHold::query()->whereKey($expired->id)->exists())->toBeFalse();
});

it('releases holds at the exact expiry timestamp', function (): void {
    $expiry = CarbonImmutable::now()->startOfSecond();
    $expired = SeatHold::factory()->create(['seat_id' => $this->seat->id, 'expires_at' => $expiry]);
    $active = SeatHold::factory()->create(['seat_id' => $this->seat->id, 'expires_at' => $expiry->addSecond()]);

    CarbonImmutable::setTestNow($expiry);

    try {
        $this->artisan(ReleaseExpiredHoldsCommand::class)->assertSuccessful();

        expect(SeatHold::query()->whereKey($expired->id)->exists())->toBeFalse()
            ->and(SeatHold::query()->whereKey($active->id)->exists())->toBeTrue();
    } finally {
        CarbonImmutable::setTestNow();
    }
});
