<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Impersonation\EntryPoints\Http\Middleware;

use AIArmada\Authz\Features\Impersonation\Api\ImpersonationApi;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Routing\Exception\RouteNotFoundException;

final class AuthenticateLeaveImpersonation extends Authenticate
{
    public function __construct(
        AuthFactory $auth,
        private readonly ImpersonationApi $impersonation,
    ) {
        parent::__construct($auth);
    }

    /**
     * @param  Request  $request
     * @param  array<int, string|null>  $guards
     */
    protected function authenticate($request, array $guards): void
    {
        parent::authenticate($request, $guards !== [] ? $guards : $this->resolveGuards());
    }

    /**
     * @param  Request  $request
     * @param  array<int, string|null>  $guards
     */
    protected function unauthenticated($request, array $guards): never
    {
        if ($request->expectsJson()) {
            throw new AuthenticationException('Unauthenticated.', $guards);
        }

        $redirectTo = $this->redirectTo($request);

        if ($redirectTo === null) {
            throw new HttpException(401, 'Unauthenticated.');
        }

        throw new AuthenticationException('Unauthenticated.', $guards, $redirectTo);
    }

    protected function redirectTo(Request $request): ?string
    {
        try {
            $redirect = parent::redirectTo($request);

            if ($redirect !== null) {
                return $redirect;
            }
        } catch (RouteNotFoundException) {
        }

        return Route::has('login') ? route('login') : null;
    }

    /**
     * @return list<string|null>
     */
    private function resolveGuards(): array
    {
        $candidates = [
            $this->impersonation->getImpersonatedGuardName(),
            config('authz.impersonate.guard', 'web'),
        ];

        $guards = [];

        foreach ($candidates as $candidate) {
            if (! is_string($candidate) || $candidate === '') {
                continue;
            }

            if (! is_array(config("auth.guards.{$candidate}"))) {
                continue;
            }

            if (! in_array($candidate, $guards, true)) {
                $guards[] = $candidate;
            }
        }

        $defaultGuard = config('auth.defaults.guard');

        if (! is_string($defaultGuard) || ! in_array($defaultGuard, $guards, true)) {
            $guards[] = null;
        }

        return $guards;
    }
}
