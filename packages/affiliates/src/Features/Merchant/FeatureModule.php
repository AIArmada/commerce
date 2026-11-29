<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Merchant;

use AIArmada\Affiliates\Features\Merchant\Api\MerchantReferralReader;
use AIArmada\Affiliates\Features\Merchant\EntryPoints\Middleware\CaptureNetworkReferral;
use AIArmada\Affiliates\Features\Merchant\Queries\SessionMerchantReferralReader;
use AIArmada\Affiliates\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Routing\Router;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $app->bind(MerchantReferralReader::class, SessionMerchantReferralReader::class);
    }

    public function boot(Application $app): void
    {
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
