<?php

declare(strict_types=1);

use AIArmada\Ticketing\Data\PricingMode;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use AIArmada\Ticketing\Support\PricingModeResolver;
use Illuminate\Database\Eloquent\Collection;

it('resolves to mixed when collection has both paid and free types', function (): void {
    $types = new Collection([
        TicketType::factory()->forHost(ticketingHost())->make(['price' => 50000]),
        TicketType::factory()->forHost(ticketingHost())->make(['price' => null]),
    ]);

    expect($types->first()->effectivePricingMode())->toBe(PricingMode::Paid)
        ->and($types->last()->effectivePricingMode())->toBe(PricingMode::Free)
        ->and(PricingModeResolver::resolve($types))->toBe(PricingMode::Mixed);
});

it('resolves to paid when all types have a positive price', function (): void {
    $types = new Collection([
        TicketType::factory()->forHost(ticketingHost())->make(['price' => 10000]),
        TicketType::factory()->forHost(ticketingHost())->make(['price' => 20000]),
    ]);

    $mode = PricingModeResolver::resolve($types);

    expect($mode)->toBe(PricingMode::Paid);
});

it('resolves to free when all types have no price', function (): void {
    $types = new Collection([
        TicketType::factory()->forHost(ticketingHost())->make(['price' => null]),
        TicketType::factory()->forHost(ticketingHost())->make(['price' => 0]),
    ]);

    $mode = PricingModeResolver::resolve($types);

    expect($mode)->toBe(PricingMode::Free);
});
