<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\AffiliateNetwork;

use AIArmada\AffiliateNetwork\AffiliateNetworkServiceProvider;
use AIArmada\AffiliateNetwork\Contracts\CommercialAgreementAuthorizer;
use AIArmada\AffiliateNetwork\Contracts\MerchantPaymentVerifier;
use AIArmada\AffiliateNetwork\Data\MerchantStatementSummary;
use AIArmada\AffiliateNetwork\Data\VerifiedMerchantPayment;
use AIArmada\Affiliates\AffiliatesServiceProvider;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Support\RefreshPostgresDatabase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Support\PublicHttpUrlGuard;
use AIArmada\CommerceSupport\SupportServiceProvider as CommerceSupportServiceProvider;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\Contacting\ContactingServiceProvider;
use AIArmada\Links\LinksServiceProvider;
use AIArmada\Orders\Features\Lifecycle\FeatureServiceProvider as OrdersLifecycleServiceProvider;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase as Orchestra;
use Spatie\LaravelData\LaravelDataServiceProvider;
use Spatie\MediaLibrary\MediaLibraryServiceProvider;

/**
 * Slim case for the affiliate-network suite: six providers and five
 * migration paths instead of the monorepo-wide base case. Tables and
 * bindings mirror the base case's network-relevant subset (users table,
 * ambient default owner); notifications and permission tables are intentionally absent.
 * Media is registered for offer creative uploads and lifecycle cleanup.
 */
abstract class AffiliateNetworkTestCase extends Orchestra
{
    use RefreshPostgresDatabase;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/affiliate-network/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/affiliates/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/links/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/contacting/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/orders/database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations/fixtures/users');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Model::reguard();
        app()->instance(CommercialAgreementAuthorizer::class, new class implements CommercialAgreementAuthorizer
        {
            public function assertCanPropose(string $offerId, string $affiliateId, ?string $actorReference): void
            {
                if ($actorReference === null || ! (in_array($actorReference, ['merchant-actor', 'operator-actor'], true) || str_starts_with($actorReference, 'admin:'))) {
                    throw new AuthorizationException('Unauthorized agreement proposer.');
                }
            }

            public function assertCanAccept(string $agreementId, ?string $proposedBy, ?string $actorReference): void
            {
                if ($actorReference === null || ! ($actorReference === 'creator-actor' || str_starts_with($actorReference, 'creator:'))) {
                    throw new AuthorizationException('Unauthorized agreement acceptor.');
                }
            }

            public function assertCanManage(string $agreementId, ?string $actorReference): void
            {
                if ($actorReference === null || ! (in_array($actorReference, ['merchant-actor', 'operator-actor'], true) || str_starts_with($actorReference, 'admin:'))) {
                    throw new AuthorizationException('Unauthorized agreement manager.');
                }
            }
        });
        app()->instance(PublicHttpUrlGuard::class, new PublicHttpUrlGuard(static fn (string $host): array => ['93.184.216.34']));

        app()->instance(MerchantPaymentVerifier::class, new class implements MerchantPaymentVerifier
        {
            public function verify(MerchantStatementSummary $statement, string $reference): ?VerifiedMerchantPayment
            {
                return new VerifiedMerchantPayment(
                    $statement->id,
                    $statement->siteId,
                    'test-provider',
                    $reference,
                    $reference,
                    $statement->commissionMinor,
                    $statement->currency,
                    CarbonImmutable::now()->startOfSecond(),
                );
            }
        });

        Factory::guessFactoryNamesUsing(function (string $modelName): string {
            return 'AIArmada\\AffiliateNetwork\\Database\\Factories\\' . Str::afterLast($modelName, '\\') . 'Factory';
        });

        $owner = User::query()->create([
            'name' => 'Default Owner',
            'email' => 'default-owner@example.com',
            'password' => 'secret',
        ]);

        app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

        (new OrdersLifecycleServiceProvider($this->app))->register();
    }

    protected function setUpDatabase(): void
    {
        if (! Schema::hasTable('media')) {
            (require base_path('vendor/spatie/laravel-medialibrary/database/migrations/create_media_table.php.stub'))->up();
        }
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:' . base64_encode(random_bytes(32)));
        $app['config']->set('app.env', 'testing');

        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', $this->postgresConfiguration());

        $app['config']->set('cache.default', 'array');
        $app['config']->set('session.driver', 'array');

        $app['config']->set('auth.providers.users.model', User::class);

        $app['config']->set('data.date_format', DATE_ATOM);
        $app['config']->set('data.date_timezone', null);
        $app['config']->set('data.max_transformation_depth', 512);
        $app['config']->set('data.throw_when_max_transformation_depth_reached', true);

        $app['config']->set('affiliate-network.integrations.affiliates.enabled', true);
        $app['config']->set('affiliate-network.owner.enabled', false);
        $app['config']->set('affiliate-network.owner.include_global', false);
        $app['config']->set('affiliates.owner.enabled', false);

        $app['config']->set('affiliate-network.fees.default_bp', 0);
        $app['config']->set('affiliate-network.sync.verify_destinations', false);
    }

    protected function getPackageProviders($app): array
    {
        return [
            LaravelDataServiceProvider::class,
            MediaLibraryServiceProvider::class,
            CommerceSupportServiceProvider::class,
            ContactingServiceProvider::class,
            LinksServiceProvider::class,
            AffiliatesServiceProvider::class,
            AffiliateNetworkServiceProvider::class,
        ];
    }
}
