<?php

declare(strict_types=1);

namespace AIArmada\Ticketing;

use AIArmada\Ticketing\Contracts\PassDeliveryServiceInterface;
use AIArmada\Ticketing\Contracts\PassIssuerInterface;
use AIArmada\Ticketing\Contracts\PassTransferServiceInterface;
use AIArmada\Ticketing\Features\Passes\Services\DefaultPassDeliveryService;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use AIArmada\Ticketing\Services\NullPassDeliveryService;
use AIArmada\Ticketing\Support\TicketableTypeRegistry;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class TicketingServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('ticketing')
            ->hasConfigFile()
            ->runsMigrations()
            ->discoversMigrations();
    }

    public function packageRegistered(): void
    {
        $modelDefaults = [
            'ticketing.models.ticket_type' => TicketType::class,
        ];

        foreach ($modelDefaults as $key => $model) {
            if (! $this->app->make('config')->get($key)) {
                $this->app->make('config')->set($key, $model);
            }
        }

        $this->app->singleton(PassDeliveryServiceInterface::class, function ($app) {
            return config('ticketing.notifications.ticket.enabled', true)
                ? $app->make(DefaultPassDeliveryService::class)
                : $app->make(NullPassDeliveryService::class);
        });
        $this->app->register(Features\Passes\FeatureServiceProvider::class);
        $this->app->register(Features\TicketTypes\FeatureServiceProvider::class);
    }

    /** @return array<int, string> */
    public function provides(): array
    {
        return [
            PassIssuerInterface::class,
            PassDeliveryServiceInterface::class,
            PassTransferServiceInterface::class,
            TicketableTypeRegistry::class,
        ];
    }
}
