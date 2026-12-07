<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Seating\Contracts\SeatingMode;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use Illuminate\Database\Eloquent\Relations\Relation;

beforeEach(function (): void {
    $this->originalMorphMap = Relation::morphMap();
    Relation::morphMap(['workshop' => User::class]);
});

afterEach(function (): void {
    Relation::morphMap($this->originalMorphMap, false);
});

it('allows null seating_mode', function (): void {
    $ticketType = TicketType::factory()->forHost(ticketingHost())->create([
        'seating_mode' => null,
        'price' => 0,
    ]);

    expect($ticketType->fresh()->seating_mode)->toBeNull();
});

it('allows each SeatingMode value', function (): void {
    foreach (SeatingMode::cases() as $i => $mode) {
        $tt = TicketType::factory()->forHost(ticketingHost())->create([
            'seating_mode' => $mode->value,
            'price' => 0,
            'name' => 'seat-cast-' . $i,
            'code' => 'seat-cast-' . $i,
        ]);

        expect($tt->fresh()->seating_mode)->toBe($mode);
    }
});
