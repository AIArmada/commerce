<?php

declare(strict_types=1);

namespace AIArmada\Authz;

use AIArmada\Authz\Contracts\AdminUserProvisioner;
use AIArmada\Authz\Drivers\EloquentAdminUserProvisioner;
use AIArmada\Authz\Features\Authorization\EntryPoints\Console\SuperAdminCommand;
use AIArmada\Authz\Features\Authorization\EntryPoints\Console\SyncAuthzCommand;
use AIArmada\Authz\Features\Authorization\Models\Permission as AuthzPermission;
use AIArmada\Authz\Features\Authorization\Models\Role as AuthzRole;
use AIArmada\Authz\Features\Authorization\Support\AuthzScopeTeamResolver;
use AIArmada\Authz\Features\Impersonation\Api\ImpersonationApi;
use AIArmada\Authz\Features\Impersonation\EntryPoints\Auth\SessionGuard;
use AIArmada\Authz\Platform\ExtensionRegistry;
use AIArmada\Authz\Platform\FeatureCatalog;
use AIArmada\Authz\Platform\FeatureModule;
use AIArmada\Authz\Services\PermissionKeyBuilder;
use AIArmada\Authz\Services\WildcardPermissionResolver;
use AIArmada\Authz\Support\UserRoleChecker;
use AIArmada\Authz\Support\UserWildcardPermissions;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerContextTeamResolver;
use Illuminate\Auth\AuthManager;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Application;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\Compilers\BladeCompiler;
use InvalidArgumentException;
use Laravel\Octane\Events\RequestReceived;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Spatie\Permission\Contracts\PermissionsTeamResolver;
use Spatie\Permission\DefaultTeamResolver;
use Spatie\Permission\Models\Permission as SpatiePermission;
use Spatie\Permission\Models\Role as SpatieRole;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

final class AuthzServiceProvider extends PackageServiceProvider
{
    /** @var array<string, FeatureModule>|null */
    private ?array $featureModules = null;

    public function configurePackage(Package $package): void
    {
        $package
            ->name('authz')
            ->hasConfigFile()
            ->runsMigrations()
            ->discoversMigrations()
            ->hasCommands([
                SuperAdminCommand::class,
                SyncAuthzCommand::class,
            ]);
    }

    public function packageRegistered(): void
    {
        $this->configureSpatiePermissions();
        $this->app->bind(AdminUserProvisioner::class, EloquentAdminUserProvisioner::class);

        $catalog = FeatureCatalog::load(dirname(__DIR__), __NAMESPACE__);
        $this->app->singleton(ExtensionRegistry::class, fn ($app): ExtensionRegistry => new ExtensionRegistry($app, $catalog['extensions']));

        foreach (array_keys($catalog['features']) as $feature) {
            $this->featureModule($feature)->register($this->app);
        }

        $this->registerTeamResolver();
        $this->registerAuthDriver();
        $this->registerOctaneListeners();
        $this->registerCacheBoundaryListeners();
    }

    public function packageBooted(): void
    {
        foreach (array_keys(FeatureCatalog::load(dirname(__DIR__), __NAMESPACE__)['features']) as $feature) {
            $this->featureModule($feature)->boot($this->app);
        }

        $this->assertConfiguration();

        $this->registerBladeDirectives();
        $this->registerImpersonationEventListeners();
        $this->registerGateHooks();
        UserRoleChecker::flushGlobalRoleCache();
        UserWildcardPermissions::flushCache();
        UserRoleChecker::registerMutationListener();
    }

    public function bootingPackage(): void
    {
        if (! isset($this->package)) {
            $this->register();
        }
    }

    private function featureModule(string $feature): FeatureModule
    {
        $this->featureModules ??= [];

        if (isset($this->featureModules[$feature])) {
            return $this->featureModules[$feature];
        }

        $class = __NAMESPACE__ . '\\Features\\' . $feature . '\\FeatureModule';
        $module = $this->app->make($class);

        if (! $module instanceof FeatureModule) {
            throw new InvalidArgumentException("Invalid Authz feature module [{$class}].");
        }

        return $this->featureModules[$feature] = $module;
    }

    private function assertConfiguration(): void
    {
        $separator = config('authz.permissions.separator', '.');

        if (! is_string($separator) || mb_strlen($separator) !== 1 || ctype_alnum($separator)) {
            throw new InvalidArgumentException('authz.permissions.separator must be exactly one non-alphanumeric character.');
        }

        $case = config('authz.permissions.case', 'camel');

        if (! in_array($case, PermissionKeyBuilder::SUPPORTED_CASES, true)) {
            throw new InvalidArgumentException('authz.permissions.case must be one of: ' . implode(', ', PermissionKeyBuilder::SUPPORTED_CASES) . '.');
        }

        if (config('authz.scopes.enabled', false) && ! config('permission.teams', false)) {
            throw new InvalidArgumentException('Authz scopes require Spatie permission teams to be enabled.');
        }
    }

    protected function registerGateHooks(): void
    {
        $superAdminRole = (string) config('authz.super_admin_role');

        if ($superAdminRole !== '') {
            Gate::before(static function ($user, string $ability) use ($superAdminRole) {
                if (! method_exists($user, 'hasRole')) {
                    return null;
                }

                return UserRoleChecker::hasGlobalRole($user, $superAdminRole) ? true : null;
            });
        }

        if (config('authz.wildcard_permissions', true)) {
            Gate::before(function ($user, string $ability) {
                if (! is_object($user) || ! method_exists($user, 'getAllPermissions')) {
                    return null;
                }

                $wildcards = UserWildcardPermissions::for($user);

                if ($wildcards === []) {
                    return null;
                }

                $resolver = app(WildcardPermissionResolver::class);

                foreach ($wildcards as $permission) {
                    if ($resolver->isWildcard($permission) && $resolver->matches($permission, $ability)) {
                        return true;
                    }
                }

                return null;
            });
        }
    }

    private function registerTeamResolver(): void
    {
        if (config('authz.scopes.enabled', false)) {
            $this->setTeamResolverConfig(AuthzScopeTeamResolver::class);
            $this->app->singleton(PermissionsTeamResolver::class, AuthzScopeTeamResolver::class);

            return;
        }

        if (! class_exists(OwnerContext::class)) {
            return;
        }

        if (! config('permission.teams', false)) {
            return;
        }

        $this->setTeamResolverConfig(OwnerContextTeamResolver::class);
        $this->app->singleton(PermissionsTeamResolver::class, OwnerContextTeamResolver::class);
    }

    /**
     * Spatie's PermissionRegistrar news its team resolver from the
     * `permission.team_resolver` config value, so the container binding alone
     * is inert. Only fill in the default; an explicit host choice wins.
     *
     * @param  class-string  $resolver
     */
    private function setTeamResolverConfig(string $resolver): void
    {
        $configured = config('permission.team_resolver');

        if ($configured === null || $configured === DefaultTeamResolver::class) {
            config()->set('permission.team_resolver', $resolver);
        }
    }

    private function configureSpatiePermissions(): void
    {
        if (
            config('permission.models.permission') === null
            || config('permission.models.permission') === SpatiePermission::class
        ) {
            config()->set('permission.models.permission', AuthzPermission::class);
        }

        if (
            config('permission.models.role') === null
            || config('permission.models.role') === SpatieRole::class
        ) {
            config()->set('permission.models.role', AuthzRole::class);
        }

        $defaultTables = [
            'roles' => 'roles',
            'permissions' => 'permissions',
            'model_has_permissions' => 'model_has_permissions',
            'model_has_roles' => 'model_has_roles',
            'role_has_permissions' => 'role_has_permissions',
        ];

        foreach ($defaultTables as $key => $defaultTable) {
            $configuredTable = config("permission.table_names.{$key}");

            if ($configuredTable !== null && $configuredTable !== $defaultTable) {
                continue;
            }

            config()->set("permission.table_names.{$key}", authz_table($key));
        }
    }

    private function registerOctaneListeners(): void
    {
        if (! class_exists(RequestReceived::class)) {
            return;
        }

        $this->app->make('events')->listen(
            RequestReceived::class,
            static function (): void {
                app(PermissionRegistrar::class)->clearPermissionsCollection();
                UserRoleChecker::flushGlobalRoleCache();
                UserWildcardPermissions::flushCache();
            }
        );
    }

    private function registerCacheBoundaryListeners(): void
    {
        $this->app->make('events')->listen(
            TransactionRolledBack::class,
            static function (): void {
                static $flushing = false;

                if ($flushing) {
                    return;
                }

                $flushing = true;
                UserRoleChecker::flushGlobalRoleCache();
                UserWildcardPermissions::flushCache();

                try {
                    $registrar = app(PermissionRegistrar::class);
                    $registrar->clearPermissionsCollection();
                    $store = $registrar->getCacheStore();

                    if (! $store instanceof DatabaseStore) {
                        $registrar->forgetCachedPermissions();

                        return;
                    }

                    $connection = $store->getConnection();
                    $flush = static function () use ($connection, $registrar): void {
                        $storeName = config('permission.cache.store', 'default');

                        if ($storeName === 'default') {
                            $storeName = config('cache.default');
                        }

                        $table = is_string($storeName) ? config("cache.stores.{$storeName}.table") : null;

                        if ($connection instanceof Connection && is_string($table) && ! $connection->getSchemaBuilder()->hasTable($table)) {
                            return;
                        }

                        $registrar->forgetCachedPermissions();
                    };

                    if ($connection->transactionLevel() > 0) {
                        $connection->transaction($flush);
                    } else {
                        $flush();
                    }
                } catch (Throwable $exception) {
                    report($exception);
                } finally {
                    $flushing = false;
                }
            }
        );

        if (class_exists(JobProcessing::class)) {
            $this->app->make('events')->listen(
                JobProcessing::class,
                static function (): void {
                    UserRoleChecker::flushGlobalRoleCache();
                    UserWildcardPermissions::flushCache();
                }
            );
        }
    }

    private function registerAuthDriver(): void
    {
        /** @var AuthManager $auth */
        $auth = $this->app->make('auth');

        $auth->extend('authz-session', function (Application $app, string $name, array $config) use ($auth) {
            $provider = $auth->createUserProvider($config['provider'] ?? null)
                ?? throw new InvalidArgumentException('The authz-session guard requires a valid user provider.');

            $guard = new SessionGuard(
                $name,
                $provider,
                $app['session.store'],
                $app['request'] ?? null
            );

            $guard->setCookieJar($app['cookie']);
            $guard->setDispatcher($app->make('events'));
            $guard->setRequest($app->refresh('request', $guard, 'setRequest'));

            if (isset($config['remember'])) {
                $guard->setRememberDuration($config['remember']);
            }

            return $guard;
        });
    }

    private function registerBladeDirectives(): void
    {
        $this->callAfterResolving('blade.compiler', function (BladeCompiler $blade): void {
            $blade->directive('impersonating', function (): string {
                return '<?php if (\\AIArmada\\Authz\\is_impersonating()) : ?>';
            });

            $blade->directive('endImpersonating', function (): string {
                return '<?php endif; ?>';
            });

            $blade->directive('canImpersonate', function (?string $guard = null): string {
                return "<?php if (\\AIArmada\\Authz\\can_impersonate({$guard})) : ?>";
            });

            $blade->directive('endCanImpersonate', function (): string {
                return '<?php endif; ?>';
            });

            $blade->directive('canBeImpersonated', function (string $expression): string {
                if (mb_trim($expression) === '') {
                    return '<?php if (false) : ?>';
                }

                return "<?php if (\\AIArmada\\Authz\\can_be_impersonated({$expression})) : ?>";
            });

            $blade->directive('endCanBeImpersonated', function (): string {
                return '<?php endif; ?>';
            });
        });
    }

    private function registerImpersonationEventListeners(): void
    {
        Event::listen(Login::class, function (): void {
            app(ImpersonationApi::class)->clear();
        });

        Event::listen(Logout::class, function (): void {
            app(ImpersonationApi::class)->clear();
        });
    }
}
