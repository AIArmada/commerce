<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\TicketTypes;

use AIArmada\Seating\Features\Maps\Api\SeatSectionReferenceGuard;
use AIArmada\Ticketing\Features\TicketTypes\Api\TicketTypeApi;
use AIArmada\Ticketing\Features\TicketTypes\Queries\EloquentTicketTypeApi;
use AIArmada\Ticketing\Features\TicketTypes\Queries\TicketSectionReferenceGuard;
use AIArmada\Ticketing\Support\TicketableTypeRegistry;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TicketableTypeRegistry::class);
        $this->app->bind(TicketTypeApi::class, EloquentTicketTypeApi::class);
        $this->app->tag(TicketSectionReferenceGuard::class, SeatSectionReferenceGuard::class);
    }
}
