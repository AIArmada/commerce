<?php

declare(strict_types=1);

use AIArmada\Seating\Enums\SeatStatus;
use AIArmada\Seating\Features\Maps\Models\Seat;
use AIArmada\Seating\Features\Maps\Models\SeatMap;
use AIArmada\Seating\Features\Maps\Models\SeatSection;
use AIArmada\Seating\Features\Reservations\Models\SeatHold;
use AIArmada\Seating\Services\SeatLayoutRenderer;
use Illuminate\Support\Facades\DB;

it('clamps the release chunk size instead of failing', function (): void {
    $map = SeatMap::factory()->create();
    $section = SeatSection::factory()->create(['seat_map_id' => $map->id]);
    $seat = Seat::factory()->available()->create(['seat_section_id' => $section->id]);
    SeatHold::factory()->expired()->create(['seat_id' => $seat->id]);

    $this->artisan('seating:release-expired-holds', ['--chunk' => '0'])
        ->assertSuccessful();

    expect(SeatHold::query()->count())->toBe(0);

    SeatHold::factory()->expired()->create(['seat_id' => $seat->id]);

    $this->artisan('seating:release-expired-holds', ['--chunk' => 'not-a-number'])
        ->assertSuccessful();

    expect(SeatHold::query()->count())->toBe(0);

    SeatHold::factory()->expired()->create(['seat_id' => $seat->id]);

    $this->artisan('seating:release-expired-holds', ['--chunk' => '999999'])
        ->assertSuccessful();

    expect(SeatHold::query()->count())->toBe(0);
});

it('cascades unused map deletion through sections and seats', function (): void {
    $map = SeatMap::factory()->create();
    $section = SeatSection::factory()->create(['seat_map_id' => $map->id]);
    $seat = Seat::factory()->available()->create(['seat_section_id' => $section->id]);
    expect($map->delete())->toBeTrue()
        ->and($map->fresh())->toBeNull()
        ->and($section->fresh())->toBeNull()
        ->and($seat->fresh())->toBeNull();
});

it('renders the authorized layout with a single query per level', function (): void {
    $map = SeatMap::factory()->create();

    foreach (['A', 'B', 'C'] as $index => $code) {
        $section = SeatSection::factory()->create(['seat_map_id' => $map->id, 'code' => $code]);
        Seat::factory()->available()->create([
            'seat_section_id' => $section->id,
            'row_label' => $code,
            'row_number' => $index + 1,
            'column_number' => ($index + 1) * 2,
            'seat_label' => (string) ($index + 1),
        ]);
        Seat::factory()->available()->create([
            'seat_section_id' => $section->id,
            'row_label' => $code,
            'row_number' => 1,
            'column_number' => 1,
            'seat_label' => 'x' . $index,
        ]);
    }

    DB::enableQueryLog();

    $layout = app(SeatLayoutRenderer::class)->describe($map->id);

    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($layout['seats'])->toHaveCount(6)
        ->and($layout['bounds'])->toBe(['rows' => 3, 'cols' => 6])
        ->and($queries)->toHaveCount(3);
});

it('defaults status when creating a seat without an explicit status', function (): void {
    $map = SeatMap::factory()->create();
    $section = SeatSection::factory()->create(['seat_map_id' => $map->id]);

    $seat = Seat::query()->create([
        'seat_section_id' => $section->id,
        'row_label' => 'A',
        'seat_label' => '1',
        'row_number' => 1,
        'column_number' => 1,
    ]);

    expect($seat->fresh()->status)->toBe(SeatStatus::Available);
});
