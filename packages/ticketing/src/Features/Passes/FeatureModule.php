<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\Passes;

use AIArmada\Orders\Events\OrderCanceled;
use AIArmada\Orders\Events\OrderFlaggedAsFraud;
use AIArmada\Orders\Events\OrderFulfillmentRequired;
use AIArmada\Orders\Events\OrderRefunded;
use AIArmada\Ticketing\Contracts\PassDeliveryServiceInterface;
use AIArmada\Ticketing\Contracts\PassIssuerInterface;
use AIArmada\Ticketing\Contracts\PassTransferServiceInterface;
use AIArmada\Ticketing\Events\PassTransferred;
use AIArmada\Ticketing\Features\Passes\Actions\EloquentPassesWriteApi;
use AIArmada\Ticketing\Features\Passes\Api\PassesApi;
use AIArmada\Ticketing\Features\Passes\Api\PassesWriteApi;
use AIArmada\Ticketing\Features\Passes\EntryPoints\Listeners\IssuePassesOnFulfillment;
use AIArmada\Ticketing\Features\Passes\EntryPoints\Listeners\RevokePassesOnOrderTerminal;
use AIArmada\Ticketing\Features\Passes\EntryPoints\Listeners\SendTransferNotifications;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\Passes\Persistence\PassIssuer;
use AIArmada\Ticketing\Features\Passes\Persistence\PassTransferWriter;
use AIArmada\Ticketing\Features\Passes\Policies\PassTransferPolicy;
use AIArmada\Ticketing\Features\Passes\Queries\EloquentPassesApi;
use AIArmada\Ticketing\Features\Passes\Services\DefaultPassDeliveryService;
use AIArmada\Ticketing\Platform\FeatureModule as FeatureModuleContract;
use AIArmada\Ticketing\Services\NullPassDeliveryService;
use AIArmada\Ticketing\Support\Integration\TicketingIntegration;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $app->bind(PassesApi::class, EloquentPassesApi::class);
        $app->bind(PassesWriteApi::class, EloquentPassesWriteApi::class);
        $app->bind(PassTransferServiceInterface::class, PassTransferWriter::class);
        $app->bind(PassIssuerInterface::class, PassIssuer::class);
        $app->singleton(PassDeliveryServiceInterface::class, function ($app) {
            return config('ticketing.notifications.ticket.enabled', true)
                ? $app->make(DefaultPassDeliveryService::class)
                : $app->make(NullPassDeliveryService::class);
        });
    }

    public function boot(Application $app): void
    {
        Gate::policy(Pass::class, PassTransferPolicy::class);

        if (config('ticketing.notifications.transfer.enabled', true)) {
            Event::listen(PassTransferred::class, SendTransferNotifications::class);
        }

        if (config('ticketing.features.auto_issue_passes', true) && TicketingIntegration::ordersAvailable() && class_exists(OrderFulfillmentRequired::class)) {
            Event::listen(OrderFulfillmentRequired::class, IssuePassesOnFulfillment::class);
        }

        if (config('ticketing.features.auto_revoke_passes_on_order_terminal', true) && TicketingIntegration::ordersAvailable()) {
            Event::listen(OrderCanceled::class, RevokePassesOnOrderTerminal::class);
            Event::listen(OrderFlaggedAsFraud::class, RevokePassesOnOrderTerminal::class);

            if (class_exists(OrderRefunded::class)) {
                Event::listen(OrderRefunded::class, RevokePassesOnOrderTerminal::class);
            }
        }
    }
}
