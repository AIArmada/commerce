<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\FilamentAffiliates\Fixtures;

use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimAccess;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimDeadlines;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

final class AffiliateEvidenceBrowserFixtureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (getenv('AFFILIATE_EVIDENCE_BROWSER') !== '1' || getenv('DB_CONNECTION') !== 'pgsql' || getenv('DB_DATABASE') !== 'affiliate_evidence_ci') {
            throw new RuntimeException('The affiliate evidence browser fixture requires its isolated test database.');
        }

        $key = getenv('APP_KEY');
        if (! is_string($key) || $key === '') {
            throw new RuntimeException('The affiliate evidence browser fixture requires an application key.');
        }

        $this->app['config']->set([
            'app.key' => $key,
            'app.url' => 'http://127.0.0.1:8789',
            'session.driver' => 'file',
            'cache.default' => 'array',
            'database.default' => 'pgsql',
            'database.connections.pgsql' => [
                'driver' => 'pgsql',
                'host' => getenv('DB_HOST'),
                'port' => getenv('DB_PORT'),
                'database' => 'affiliate_evidence_ci',
                'username' => getenv('DB_USERNAME'),
                'password' => getenv('DB_PASSWORD'),
                'charset' => 'utf8',
                'prefix' => '',
                'search_path' => 'public',
                'sslmode' => 'prefer',
            ],
            'auth.providers.users.model' => AffiliateEvidencePanelUser::class,
            'activitylog.enabled' => false,
            'logging.default' => 'stderr',
            'affiliates.owner.enabled' => true,
            'affiliates.owner.include_global' => false,
            'affiliates.owner.auto_assign_on_create' => true,
            'affiliates.features.voucher_integration.enabled' => false,
            'affiliates.features.cart_integration.enabled' => false,
            'affiliates.public_pages.enabled' => false,
            'affiliates.cookies.enabled' => false,
            'filament-affiliates.integrations.filament_cart' => false,
            'filament-affiliates.integrations.filament_vouchers' => false,
        ]);

        $this->app->bind(OwnerResolverInterface::class, static fn (): OwnerResolverInterface => new class implements OwnerResolverInterface
        {
            public function resolve(): ?RecordReference
            {
                $user = Auth::user();

                return EloquentRecordReference::fromModel($user instanceof Model ? $user : null);
            }
        });

        $this->app->bind(ConversionEvidenceClaimAccess::class, static fn (): ConversionEvidenceClaimAccess => new class implements ConversionEvidenceClaimAccess
        {
            public function actorReference(string $scopeReference, string $operation, ?string $claimantReference): ?string
            {
                $user = Auth::user();

                if (! $user instanceof AffiliateEvidencePanelUser || $scopeReference !== 'merchant-1'
                    || ! in_array($user->email, ['reviewer@example.test', 'other-reviewer@example.test'], true)) {
                    return null;
                }

                return match ($operation) {
                    'submit' => PHP_SAPI === 'cli' ? 'fixture-customer' : null,
                    'list_scope', 'read', 'reject' => 'reviewer:' . $user->getKey(),
                    default => null,
                };
            }
        });
        $this->app->bind(ConversionEvidenceClaimDeadlines::class, static fn (): ConversionEvidenceClaimDeadlines => new class implements ConversionEvidenceClaimDeadlines
        {
            public function responseDeadline(string $scopeReference, string $submissionReference): CarbonImmutable
            {
                return CarbonImmutable::now()->addDay();
            }

            public function appealDeadline(string $scopeReference, string $claimId, string $actionReference): CarbonImmutable
            {
                return CarbonImmutable::now()->addDay();
            }
        });
    }

    public function boot(): void
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'pgsql' || $connection->getDatabaseName() !== 'affiliate_evidence_ci') {
            throw new RuntimeException('The affiliate evidence browser fixture must use its isolated PostgreSQL database.');
        }

        Gate::define('affiliate.evidence.review', static fn (AffiliateEvidencePanelUser $user): bool => in_array($user->email, ['reviewer@example.test', 'other-reviewer@example.test'], true));
    }
}
