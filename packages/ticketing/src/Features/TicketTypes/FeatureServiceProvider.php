<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\TicketTypes;

use AIArmada\Cart\Events\ItemAdded;
use AIArmada\Cart\Events\ItemRemoved;
use AIArmada\Cart\Events\ItemUpdated;
use AIArmada\Seating\Features\Maps\Api\SeatSectionReferenceGuard;
use AIArmada\Ticketing\Features\TicketTypes\Api\TicketTypeApi;
use AIArmada\Ticketing\Features\TicketTypes\EntryPoints\Listeners\SyncRequiredTicketBundlesOnCartChange;
use AIArmada\Ticketing\Features\TicketTypes\Queries\EloquentTicketTypeApi;
use AIArmada\Ticketing\Features\TicketTypes\Queries\TicketSectionReferenceGuard;
use AIArmada\Ticketing\Support\Integration\TicketingIntegration;
use AIArmada\Ticketing\Support\TicketableTypeRegistry;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TicketableTypeRegistry::class);
        $this->app->bind(TicketTypeApi::class, EloquentTicketTypeApi::class);
        $this->app->tag(TicketSectionReferenceGuard::class, SeatSectionReferenceGuard::class);
    }

    public function boot(): void
    {
        if (! TicketingIntegration::cartAvailable() || ! TicketingIntegration::productsAvailable()) {
            return;
        }

        Event::listen(ItemAdded::class, SyncRequiredTicketBundlesOnCartChange::class);
        Event::listen(ItemUpdated::class, SyncRequiredTicketBundlesOnCartChange::class);
        Event::listen(ItemRemoved::class, SyncRequiredTicketBundlesOnCartChange::class);
    }
}
