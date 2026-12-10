<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Merchant;

use AIArmada\Affiliates\Features\Merchant\Api\MerchantReferralReader;
use AIArmada\Affiliates\Features\Merchant\EntryPoints\Middleware\CaptureNetworkReferral;
use AIArmada\Affiliates\Features\Merchant\Queries\SessionMerchantReferralReader;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(MerchantReferralReader::class, SessionMerchantReferralReader::class);
    }

    public function boot(): void
    {
        $app = $this->app;

        if (! $app->bound('router')) {
            return;
        }

        /** @var Router $router */
        $router = $app->make('router');
        $router->aliasMiddleware('affiliates.network_referral', CaptureNetworkReferral::class);

        if (config('affiliates.merchant.auto_register_middleware', false) && $app->bound(Kernel::class)) {
            /** @var \Illuminate\Foundation\Http\Kernel $kernel */
            $kernel = $app->make(Kernel::class);
            $kernel->appendMiddlewareToGroup((string) config('affiliates.merchant.middleware_group', 'web'), CaptureNetworkReferral::class);
        }
    }
}
