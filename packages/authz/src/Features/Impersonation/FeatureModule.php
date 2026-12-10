<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Impersonation;

use AIArmada\Authz\Features\Impersonation\Actions\ImpersonateManager;
use AIArmada\Authz\Features\Impersonation\Api\ImpersonationApi;
use AIArmada\Authz\Features\Impersonation\EntryPoints\Auth\SessionGuard;
use AIArmada\Authz\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Auth\AuthManager;
use Illuminate\Contracts\Foundation\Application;
use InvalidArgumentException;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $app->scoped(ImpersonateManager::class);
        $app->scoped(ImpersonationApi::class, static fn (Application $app): ImpersonationApi => $app->make(ImpersonateManager::class));
        $this->registerAuthDriver($app);
    }

    private function registerAuthDriver(Application $app): void
    {
        /** @var AuthManager $auth */
        $auth = $app->make('auth');

        $auth->extend('authz-session', function (Application $app, string $name, array $config) use ($auth) {
            $provider = $auth->createUserProvider($config['provider'] ?? null)
                ?? throw new InvalidArgumentException('The authz-session guard requires a valid user provider.');

            $guard = new SessionGuard(
                $name,
                $provider,
                $app->make('session.store'),
                $app->bound('request') ? $app->make('request') : null
            );

            $guard->setCookieJar($app->make('cookie'));
            $guard->setDispatcher($app->make('events'));
            $guard->setRequest($app->refresh('request', $guard, 'setRequest'));

            if (isset($config['remember'])) {
                $guard->setRememberDuration($config['remember']);
            }

            return $guard;
        });
    }

    public function boot(Application $app): void
    {
        if ($app->routesAreCached()) {
            return;
        }

        require __DIR__ . '/Routes/web.php';
    }
}
