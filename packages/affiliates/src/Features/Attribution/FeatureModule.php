<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution;

use AIArmada\Affiliates\Features\Attribution\EntryPoints\Http\ResolvePublicAffiliateReferralContext;
use AIArmada\Affiliates\Features\Attribution\EntryPoints\Listeners\VoucherIntegrationRegistrar;
use AIArmada\Affiliates\Features\Attribution\EntryPoints\Middleware\CaptureAffiliateReferralFromPath;
use AIArmada\Affiliates\Features\Attribution\EntryPoints\Middleware\HydratePublicAffiliateReferralContext;
use AIArmada\Affiliates\Features\Attribution\EntryPoints\Middleware\TrackAffiliateCookie;
use AIArmada\Affiliates\Platform\FeatureModule as FeatureModuleContract;
use AIArmada\Links\Actions\CreatePublicLink;
use AIArmada\Links\Actions\DeleteLink;
use AIArmada\Links\Actions\DetachLinkSubject;
use AIArmada\Links\Contracts\LinkGateInterface;
use AIArmada\Links\Events\LinkClicked;
use AIArmada\Links\LinksServiceProvider;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\View;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $defaultStore = config('cache.default');
        $stores = config('cache.stores', []);

        if (is_array($stores)
            && ! isset($stores['affiliate-tracking-rate-limit'])
            && is_string($defaultStore)
            && isset($stores[$defaultStore])
            && is_array($stores[$defaultStore])) {
            config(['cache.stores.affiliate-tracking-rate-limit' => $stores[$defaultStore]]);
        }

        $app->bind(Api\AttributionLookup::class, Queries\ReadAttributions::class);
        $app->bind(Api\TouchpointReader::class, Queries\ReadTouchpoints::class);
        $app->bind(Api\AttributionActivity::class, Actions\TouchAffiliateAttribution::class);
        $app->bind(Api\AttributionSignalReader::class, Queries\AttributionSignalQuery::class);
        $app->bind(Api\AttributionConversionReader::class, Queries\ReadAttributionConversions::class);
        $app->bind(Api\AttributionReportingReader::class, Queries\ReadAttributionReporting::class);
        $app->singleton(Api\AttributionDistribution::class, Queries\DistributeAttribution::class);
        $app->tag([
            Extensions\LastTouchAttribution::class,
            Extensions\FirstTouchAttribution::class,
            Extensions\LinearAttribution::class,
        ], 'affiliates.attribution_strategy');
        $app->bind(Api\AttributionRemoval::class, Actions\DeleteAttributions::class);
        $app->bind(Api\AttributionTracking::class, Actions\TrackAffiliateVisit::class);
        $app->bind(Api\CartAttribution::class, Actions\AttachAffiliateToCart::class);
        $app->bind(Api\TrackingLinkAdministration::class, Actions\ManageTrackingLinks::class);
        $app->bind(Api\TrackingLinkReader::class, Queries\ReadTrackingLinks::class);
        $app->singleton(VoucherIntegrationRegistrar::class);
    }

    public function boot(Application $app): void
    {
        if (class_exists(LinksServiceProvider::class)) {
            $app->tag([Extensions\AffiliateLinkGate::class], LinkGateInterface::class);
            Event::listen(LinkClicked::class, EntryPoints\Listeners\IncrementAffiliateLinkClicks::class);
        }

        if ($app->providerIsLoaded(LinksServiceProvider::class)) {
            $app->bind(CreatePublicLink::class);
            $app->bind(DeleteLink::class);
            $app->bind(DetachLinkSubject::class);
        }

        Relation::morphMap([
            'affiliate_attribution' => Models\AffiliateAttribution::class,
            'affiliate_link' => Models\AffiliateLink::class,
            'affiliate_touchpoint' => Models\AffiliateTouchpoint::class,
        ], true);

        if (config('affiliates.features.voucher_integration.enabled', true)) {
            $app->make(VoucherIntegrationRegistrar::class)->register();
        }

        $this->registerPublicPageSupport($app);

        if (config('affiliates.cookies.enabled', true)) {
            $this->registerCookieTrackingMiddleware($app);
        }
    }

    private function registerPublicPageSupport(Application $app): void
    {
        if (! config('affiliates.public_pages.enabled', true)) {
            return;
        }

        if ($app->bound('router')) {
            /** @var Router $router */
            $router = $app->make('router');
            $router->aliasMiddleware('affiliates.public_context', HydratePublicAffiliateReferralContext::class);
            $router->aliasMiddleware('affiliates.referral_path', CaptureAffiliateReferralFromPath::class);

            if (config('affiliates.public_pages.auto_register_middleware', true) && $app->bound(Kernel::class)) {
                /** @var \Illuminate\Foundation\Http\Kernel $kernel */
                $kernel = $app->make(Kernel::class);
                $kernel->appendMiddlewareToGroup('web', HydratePublicAffiliateReferralContext::class);
                $kernel->pushMiddleware(CaptureAffiliateReferralFromPath::class);
            }
        }

        View::composer('*', static function ($view): void {
            if (! app()->bound('request')) {
                return;
            }

            $request = request();
            $requestAttributeKey = HydratePublicAffiliateReferralContext::requestAttributeKey();
            $publicReferralContext = $request->attributes->get($requestAttributeKey);

            if (! $request->attributes->has($requestAttributeKey)) {
                $publicReferralContext = app(ResolvePublicAffiliateReferralContext::class)->handle($request);
                $request->attributes->set($requestAttributeKey, $publicReferralContext);
            }

            $view->with(
                (string) config('affiliates.public_pages.view_data_key', 'affiliateReferral'),
                $publicReferralContext
            );
        });
    }

    private function registerCookieTrackingMiddleware(Application $app): void
    {
        $this->excludeTrackingCookieFromEncryption();

        if (! $app->bound('router')) {
            return;
        }

        /** @var Router $router */
        $router = $app->make('router');
        $router->aliasMiddleware('affiliates.cookie', TrackAffiliateCookie::class);

        if (config('affiliates.cookies.auto_register_middleware', true) && $app->bound(Kernel::class)) {
            $app->make(Kernel::class)->pushMiddleware(TrackAffiliateCookie::class);
        }
    }

    private function excludeTrackingCookieFromEncryption(): void
    {
        if (! class_exists(EncryptCookies::class)) {
            return;
        }

        EncryptCookies::except(
            [(string) config('affiliates.cookies.name', 'affiliate_session')]
        );
    }
}
