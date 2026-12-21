<?php

declare(strict_types=1);

namespace AIArmada\Promotions;

use AIArmada\Orders\Events\OrderFulfillmentRequired;
use AIArmada\Promotions\EntryPoints\Listeners\MarkPromotionAsUsedOnFulfillment;
use AIArmada\Promotions\Models\Promotion;
use AIArmada\Promotions\Policies\PromotionPolicy;
use AIArmada\Promotions\Runtime\PromotionServiceInterface;
use AIArmada\Promotions\Services\PromotionService;
use AIArmada\Promotions\Support\IssuedVoucherTrackingState;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class PromotionsServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('promotions')
            ->hasConfigFile()
            ->runsMigrations()
            ->discoversMigrations();
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(PromotionServiceInterface::class, PromotionService::class);
        $this->app->scoped(IssuedVoucherTrackingState::class);
    }

    public function packageBooted(): void
    {
        Gate::policy(Promotion::class, PromotionPolicy::class);

        $this->registerEventListeners();
    }

    private function registerEventListeners(): void
    {
        if (class_exists(OrderFulfillmentRequired::class)) {
            Event::listen(OrderFulfillmentRequired::class, MarkPromotionAsUsedOnFulfillment::class);
        }
    }
}
