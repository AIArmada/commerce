<?php

declare(strict_types=1);

namespace AIArmada\Affiliates;

use AIArmada\Affiliates\Cart\AffiliateDiscountConditionProvider;
use AIArmada\Affiliates\Contracts\AffiliateWebhookTransport;
use AIArmada\Affiliates\Contracts\CreativeAssetFilesystem;
use AIArmada\Affiliates\Contracts\CreativeAssetRemoval;
use AIArmada\Affiliates\Contracts\CreativeAssetReplacement;
use AIArmada\Affiliates\Contracts\NetworkPostbackGateway;
use AIArmada\Affiliates\Contracts\PayoutCsvWriter;
use AIArmada\Affiliates\Contracts\PayoutProcessorRegistry;
use AIArmada\Affiliates\Contracts\TaxRecipientProvider;
use AIArmada\Affiliates\Contracts\TaxWorksheetWriter;
use AIArmada\Affiliates\Drivers\Exports\LocalPayoutCsvWriter;
use AIArmada\Affiliates\Drivers\Media\SpatieCreativeAssetFilesystem;
use AIArmada\Affiliates\Drivers\Media\SpatieCreativeAssetRemoval;
use AIArmada\Affiliates\Drivers\Media\SpatieCreativeAssetReplacement;
use AIArmada\Affiliates\Drivers\Network\HttpNetworkPostbackGateway;
use AIArmada\Affiliates\Drivers\Payouts\PayoutProcessorFactory;
use AIArmada\Affiliates\Drivers\Tax\SpatieTaxWorksheetWriter;
use AIArmada\Affiliates\Drivers\Tax\UnavailableTaxRecipientProvider;
use AIArmada\Affiliates\Drivers\Webhooks\PinnedAffiliateWebhookTransport;
use AIArmada\Affiliates\Events\AffiliateConversionRecorded;
use AIArmada\Affiliates\Events\AffiliateProgramJoined;
use AIArmada\Affiliates\Features\Attribution\EntryPoints\Http\ResolvePublicAffiliateReferralContext;
use AIArmada\Affiliates\Features\Attribution\EntryPoints\Listeners\VoucherIntegrationRegistrar;
use AIArmada\Affiliates\Features\Attribution\EntryPoints\Middleware\CaptureAffiliateReferralFromPath;
use AIArmada\Affiliates\Features\Attribution\EntryPoints\Middleware\HydratePublicAffiliateReferralContext;
use AIArmada\Affiliates\Features\Attribution\EntryPoints\Middleware\TrackAffiliateCookie;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionPromotion;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionRule;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionTemplate;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateVolumeTier;
use AIArmada\Affiliates\Features\Conversions\Api\OrderCommissionRegistration;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBalance;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Fraud\Models\AffiliateFraudSignal;
use AIArmada\Affiliates\Features\Identity\EntryPoints\Listeners\AutoApproveOpenAffiliate;
use AIArmada\Affiliates\Features\Identity\EntryPoints\Listeners\NotifyConversionRecorded;
use AIArmada\Affiliates\Features\Identity\EntryPoints\Listeners\NotifyProgramJoined;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayoutEvent;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayoutHold;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayoutMethod;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramCreative;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramTier;
use AIArmada\Affiliates\Features\Reporting\Models\AffiliateDailyStat;
use AIArmada\Affiliates\Features\Support\Models\AffiliateSupportMessage;
use AIArmada\Affiliates\Features\Support\Models\AffiliateSupportTicket;
use AIArmada\Affiliates\Features\Tax\Models\AffiliateTaxDocument;
use AIArmada\Affiliates\Features\Upline\Models\AffiliateRank;
use AIArmada\Affiliates\Features\Upline\Models\AffiliateRankHistory;
use AIArmada\Affiliates\Features\Upline\Models\AffiliateUpline;
use AIArmada\Affiliates\Support\Integrations\CartBridge;
use AIArmada\Cart\Conditions\ConditionProviderRegistry;
use AIArmada\Cart\Runtime\CartManagerInterface;
use AIArmada\CommerceSupport\Support\SettingsMigrationPath;
use AIArmada\Orders\Events\CommissionAttributionRequired;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\View;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class AffiliatesServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('affiliates')
            ->hasConfigFile('affiliates')
            ->hasViews('affiliates')
            ->runsMigrations()
            ->discoversMigrations()
            ->hasCommands([
                Features\Commissions\EntryPoints\Console\AwardPerformanceBonusesCommand::class,
                Features\Programs\EntryPoints\Console\RetryCreativeAssetCleanupCommand::class,
                Features\Payouts\EntryPoints\Console\ExportAffiliatePayoutCommand::class,
                Features\Reporting\EntryPoints\Commands\AggregateDailyStatsCommand::class,
                Features\Upline\EntryPoints\Console\ProcessRankUpgradesCommand::class,
                Features\Payouts\EntryPoints\Console\ProcessScheduledPayoutsCommand::class,
                Features\Conversions\EntryPoints\Console\ProcessCommissionMaturityCommand::class,
            ]);
    }

    public function packageRegistered(): void
    {
        $this->app->bindIf(CreativeAssetFilesystem::class, SpatieCreativeAssetFilesystem::class);
        $this->app->bindIf(CreativeAssetRemoval::class, SpatieCreativeAssetRemoval::class);
        $this->app->bindIf(CreativeAssetReplacement::class, SpatieCreativeAssetReplacement::class);
        $this->app->bindIf(PayoutCsvWriter::class, LocalPayoutCsvWriter::class);
        $this->app->bindIf(NetworkPostbackGateway::class, HttpNetworkPostbackGateway::class);
        $this->app->bindIf(TaxRecipientProvider::class, UnavailableTaxRecipientProvider::class);
        $this->app->bindIf(TaxWorksheetWriter::class, SpatieTaxWorksheetWriter::class);
        $this->app->bindIf(AffiliateWebhookTransport::class, PinnedAffiliateWebhookTransport::class);

        $this->app->register(Features\Attribution\FeatureServiceProvider::class);
        $this->app->register(Features\Commissions\FeatureServiceProvider::class);
        $this->app->register(Features\Conversions\FeatureServiceProvider::class);
        $this->app->register(Features\Fraud\FeatureServiceProvider::class);
        $this->app->register(Features\Identity\FeatureServiceProvider::class);
        $this->app->register(Features\Merchant\FeatureServiceProvider::class);
        $this->app->register(Features\Payouts\FeatureServiceProvider::class);
        $this->app->register(Features\Programs\FeatureServiceProvider::class);
        $this->app->register(Features\Reporting\FeatureServiceProvider::class);
        $this->app->register(Features\Support\FeatureServiceProvider::class);
        $this->app->register(Features\Tax\FeatureServiceProvider::class);
        $this->app->register(Features\Upline\FeatureServiceProvider::class);
        $this->app->register(Features\Webhooks\FeatureServiceProvider::class);

        $this->app->singleton(PayoutProcessorRegistry::class, PayoutProcessorFactory::class);
        $this->app->singleton(Support\Catalog\PromotableRegistry::class);
        $this->app->singleton(CartBridge::class);

        $this->app->singleton(VoucherIntegrationRegistrar::class);
        $this->app->singleton(AffiliateDiscountConditionProvider::class);

        $this->registerSettingsMigrationPath();
    }

    private function registerSettingsMigrationPath(): void
    {
        SettingsMigrationPath::register($this->app, __DIR__ . '/../database/settings');
    }

    public function packageBooted(): void
    {
        $this->registerMorphMap();
        $this->loadRoutesFrom(__DIR__ . '/Features/Identity/Routes/api.php');
        $this->loadRoutesFrom(__DIR__ . '/Features/Programs/Routes/api.php');

        Blade::anonymousComponentNamespace('affiliates::components', 'affiliates');

        if (config('affiliates.features.voucher_integration.enabled', true)) {
            app(VoucherIntegrationRegistrar::class)->register();
        }

        if (
            config('affiliates.features.cart_integration.enabled', true)
            && class_exists(ConditionProviderRegistry::class)
        ) {
            $this->app->make(ConditionProviderRegistry::class)
                ->register(AffiliateDiscountConditionProvider::class);
        }

        if (
            config('affiliates.features.commission_tracking.enabled', true)
            && class_exists(CommissionAttributionRequired::class)
            && interface_exists(CartManagerInterface::class)
            && ! $this->networkCoordinatesAttribution()
        ) {
            $this->app->make(OrderCommissionRegistration::class)->register();
        }

        Event::listen(AffiliateProgramJoined::class, NotifyProgramJoined::class);
        Event::listen(AffiliateConversionRecorded::class, NotifyConversionRecorded::class);
        Event::listen(AffiliateConversionRecorded::class, AutoApproveOpenAffiliate::class);

        $this->registerPublicPageSupport();

        if (config('affiliates.cookies.enabled', true)) {
            $this->registerCookieTrackingMiddleware();
        }

    }

    private function registerMorphMap(): void
    {
        Relation::morphMap([
            'affiliate' => Affiliate::class,
            'affiliate_attribution' => AffiliateAttribution::class,
            'affiliate_balance' => AffiliateBalance::class,
            'affiliate_commission_promotion' => AffiliateCommissionPromotion::class,
            'affiliate_commission_rule' => AffiliateCommissionRule::class,
            'affiliate_commission_template' => AffiliateCommissionTemplate::class,
            'affiliate_conversion' => AffiliateConversion::class,
            'affiliate_daily_stat' => AffiliateDailyStat::class,
            'affiliate_fraud_signal' => AffiliateFraudSignal::class,
            'affiliate_link' => AffiliateLink::class,
            'affiliate_upline' => AffiliateUpline::class,
            'affiliate_payout' => AffiliatePayout::class,
            'affiliate_payout_event' => AffiliatePayoutEvent::class,
            'affiliate_payout_hold' => AffiliatePayoutHold::class,
            'affiliate_payout_method' => AffiliatePayoutMethod::class,
            'affiliate_program' => AffiliateProgram::class,
            'affiliate_program_creative' => AffiliateProgramCreative::class,
            'affiliate_program_membership' => AffiliateProgramMembership::class,
            'affiliate_program_tier' => AffiliateProgramTier::class,
            'affiliate_rank' => AffiliateRank::class,
            'affiliate_rank_history' => AffiliateRankHistory::class,
            'affiliate_support_message' => AffiliateSupportMessage::class,
            'affiliate_support_ticket' => AffiliateSupportTicket::class,
            'affiliate_tax_document' => AffiliateTaxDocument::class,
            'affiliate_touchpoint' => AffiliateTouchpoint::class,
            'affiliate_volume_tier' => AffiliateVolumeTier::class,
        ]);
    }

    /**
     * Register the affiliate cookie tracking middleware.
     */
    private function registerCookieTrackingMiddleware(): void
    {
        $this->excludeTrackingCookieFromEncryption();

        if (! $this->app->bound('router')) {
            return;
        }

        /** @var Router $router */
        $router = $this->app->make('router');
        $router->aliasMiddleware('affiliates.cookie', TrackAffiliateCookie::class);

        if (config('affiliates.cookies.auto_register_middleware', true) && $this->app->bound(Kernel::class)) {
            $this->app->make(Kernel::class)->pushMiddleware(TrackAffiliateCookie::class);
        }
    }

    /**
     * Keep tracking-cookie reads consistent between middleware and app code.
     *
     * The tracking middleware is global, so it writes the cookie outside
     * Laravel's encryption pass. Without this exclusion EncryptCookies
     * would null the plaintext value before controllers run, silently
     * breaking cookie-to-cart hydration (CartBridge). The value is an
     * opaque random identifier, so plaintext transport matches the
     * middleware's existing write behavior.
     */
    private function excludeTrackingCookieFromEncryption(): void
    {
        if (! class_exists(EncryptCookies::class)) {
            return;
        }

        EncryptCookies::except(
            [(string) config('affiliates.cookies.name', 'affiliate_session')]
        );
    }

    private function registerPublicPageSupport(): void
    {
        if (! config('affiliates.public_pages.enabled', true)) {
            return;
        }

        if ($this->app->bound('router')) {
            /** @var Router $router */
            $router = $this->app->make('router');
            $router->aliasMiddleware('affiliates.public_context', HydratePublicAffiliateReferralContext::class);
            $router->aliasMiddleware('affiliates.referral_path', CaptureAffiliateReferralFromPath::class);

            if (config('affiliates.public_pages.auto_register_middleware', true) && $this->app->bound(Kernel::class)) {
                /** @var \Illuminate\Foundation\Http\Kernel $kernel */
                $kernel = $this->app->make(Kernel::class);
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

    /**
     * Whether the marketplace coordinates listener order.
     *
     * When both packages are installed, the network provider registers
     * the attribution listeners in decision order (network provisional,
     * engine, network finalizer), so the engine must not self-register
     * and double-record. String class check only — the engine imports
     * no network code; standalone behavior is untouched.
     */
    private function networkCoordinatesAttribution(): bool
    {
        $providers = $this->app->getLoadedProviders();

        return isset($providers['AIArmada\AffiliateNetwork\AffiliateNetworkServiceProvider'])
            && config('affiliate-network.checkout.enabled', false)
            && config('affiliate-network.checkout.listen_for_orders', true);
    }
}
