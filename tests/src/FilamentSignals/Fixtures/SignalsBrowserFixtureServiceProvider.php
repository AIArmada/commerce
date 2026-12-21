<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\FilamentSignals\Fixtures;

use AIArmada\CommerceSupport\Authorization\PermissionKey;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

final class SignalsBrowserFixtureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (getenv('SIGNALS_PANEL_BROWSER') !== '1' || getenv('DB_CONNECTION') !== 'pgsql' || getenv('DB_DATABASE') !== 'signals_panel_ci') {
            throw new RuntimeException('The reporting browser fixture requires its isolated test database.');
        }

        $key = getenv('APP_KEY');
        if (! is_string($key) || $key === '') {
            throw new RuntimeException('The reporting browser fixture requires an application key.');
        }

        $this->app['config']->set([
            'app.key' => $key,
            'app.url' => 'http://127.0.0.1:8788',
            'session.driver' => 'file',
            'cache.default' => 'array',
            'database.default' => 'pgsql',
            'database.connections.pgsql' => [
                'driver' => 'pgsql',
                'host' => getenv('DB_HOST'),
                'port' => getenv('DB_PORT'),
                'database' => 'signals_panel_ci',
                'username' => getenv('DB_USERNAME'),
                'password' => getenv('DB_PASSWORD'),
                'charset' => 'utf8',
                'prefix' => '',
                'search_path' => 'public',
                'sslmode' => 'prefer',
            ],
            'auth.providers.users.model' => SignalsPanelUser::class,
            'activitylog.enabled' => false,
            'logging.default' => 'stderr',
            'signals.owner.enabled' => true,
            'signals.owner.include_global' => false,
            'signals.owner.auto_assign_on_create' => true,
            'signals.integrations.browser.enabled' => false,
            'signals.integrations.browser.auto_register_middleware' => false,
            'signals.http.exports_enabled' => true,
        ]);

        $this->app->bind(OwnerResolverInterface::class, static fn (): OwnerResolverInterface => new class implements OwnerResolverInterface
        {
            public function resolve(): ?RecordReference
            {
                $user = Auth::user();

                return EloquentRecordReference::fromModel($user instanceof Model ? $user : null);
            }
        });
    }

    public function boot(): void
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'pgsql' || $connection->getDatabaseName() !== 'signals_panel_ci') {
            throw new RuntimeException('The reporting browser fixture must use its isolated PostgreSQL database.');
        }

        foreach ([SignalPermission::ReportView, SignalPermission::ReportExport, SignalPermission::ReportSchedule, PermissionKey::forModel(TrackedProperty::class, 'viewAny'), SignalPermission::DashboardManage] as $ability) {
            Gate::define($ability, static fn (SignalsPanelUser $user): bool => $user->email === 'reporting-operator@example.test');
        }
    }
}
