<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Impersonation\Actions;

use AIArmada\Authz\Features\Impersonation\Api\ImpersonationApi;
use AIArmada\Authz\Features\Impersonation\EntryPoints\Auth\SessionGuard;
use AIArmada\Authz\Features\Impersonation\Events\LeaveImpersonation;
use AIArmada\Authz\Features\Impersonation\Events\TakeImpersonation;
use AIArmada\Authz\Features\Impersonation\Queries\ImpersonationScopeGuard;
use AIArmada\Authz\Features\Impersonation\Support\BackToUrlSanitizer;
use AIArmada\Authz\Support\UserRoleChecker;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Application;
use InvalidArgumentException;
use LogicException;
use Throwable;

final readonly class ImpersonateManager implements ImpersonationApi
{
    public const SESSION_IMPERSONATOR_ID = 'authz_impersonator_id';

    public const SESSION_IMPERSONATOR_GUARD = 'authz_impersonator_guard';

    public const SESSION_IMPERSONATED_GUARD = 'authz_impersonated_guard';

    public const SESSION_BACK_TO = 'authz_impersonator_back_to';

    public function __construct(
        private Application $app
    ) {}

    public function isImpersonating(): bool
    {
        return session()->has(self::SESSION_IMPERSONATOR_ID);
    }

    public function getImpersonatorId(): mixed
    {
        return session(self::SESSION_IMPERSONATOR_ID);
    }

    public function getImpersonatorGuardName(): ?string
    {
        $guard = session(self::SESSION_IMPERSONATOR_GUARD);

        return is_string($guard) && $guard !== '' ? $guard : null;
    }

    public function getImpersonatedGuardName(): ?string
    {
        $guard = session(self::SESSION_IMPERSONATED_GUARD);

        return is_string($guard) && $guard !== '' ? $guard : null;
    }

    public function getBackTo(): ?string
    {
        $backTo = session(self::SESSION_BACK_TO);

        return is_string($backTo) ? $backTo : null;
    }

    public function getImpersonator(): ?string
    {
        $id = $this->getImpersonatorId();

        if (! is_string($id) && ! is_int($id)) {
            return null;
        }

        $user = $this->findUserById($id, $this->getImpersonatorGuardName());

        return $user === null ? null : (string) $user->getAuthIdentifier();
    }

    /**
     * Take impersonation of a user.
     *
     * Authorization requires the current authenticated identity, an allowed
     * impersonator and target, and an accessible tenant scope.
     */
    public function take(string | int $fromId, string | int $toId, ?string $guardName = null, ?string $backTo = null): bool
    {
        if ($this->isImpersonating()) {
            return false;
        }

        $targetGuardName = $guardName ?? $this->getDefaultGuard();
        $sourceGuardName = $this->getCurrentAuthGuardName();

        if ($sourceGuardName === null) {
            return false;
        }

        $authenticated = $this->app['auth']->guard($sourceGuardName)->user();

        if ($authenticated === null
            || (string) $authenticated->getAuthIdentifier() !== (string) $fromId) {
            return false;
        }

        try {
            $this->getSessionGuard($sourceGuardName);
            $this->getSessionGuard($targetGuardName);
            $target = $this->findUserById($toId, $targetGuardName);
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }

        if ($target === null || ! $this->isAuthorized($authenticated, $target)) {
            return false;
        }

        $from = $authenticated;
        $to = $target;

        try {
            $this->writeImpersonationState($from, $sourceGuardName, $targetGuardName, $backTo);
            $this->switchIdentity($sourceGuardName, $targetGuardName, $to);
            $this->app['events']->dispatch(new TakeImpersonation($from, $to));
            session()->save();
        } catch (Throwable $exception) {
            $this->clearGuardIdentity($targetGuardName);
            $restored = $this->restoreUser($from, $sourceGuardName);

            if (! $restored) {
                $this->clearGuardIdentity($sourceGuardName);
            }

            $this->clear();
            session()->save();
            report($exception);

            return false;
        }

        return true;
    }

    public function leave(): bool
    {
        if (! $this->isImpersonating()) {
            return false;
        }

        $impersonatedGuardName = $this->getImpersonatedGuardName();
        $impersonatorGuardName = $this->getImpersonatorGuardName();
        $impersonatorId = $this->getImpersonatorId();
        $backTo = $this->getBackTo();

        if ($impersonatedGuardName === null || $impersonatorGuardName === null
            || (! is_string($impersonatorId) && ! is_int($impersonatorId))
            || $impersonatorId === ''
            || ! is_array(config("auth.guards.{$impersonatedGuardName}"))
            || ! is_array(config("auth.guards.{$impersonatorGuardName}"))) {
            $this->terminateCorruptedSession();

            return false;
        }

        try {
            $impersonated = $this->getSessionGuard($impersonatedGuardName)->user();
            $this->getSessionGuard($impersonatorGuardName);
            $impersonator = $this->findUserById($impersonatorId, $impersonatorGuardName);
        } catch (Throwable $exception) {
            $this->terminateCorruptedSession();
            report($exception);

            return false;
        }

        if ($impersonated === null || $impersonator === null) {
            $this->clearGuardIdentity($impersonatedGuardName);
            $this->clear();
            $this->rotateSessionId();
            session()->save();

            return false;
        }

        try {
            $this->switchIdentity($impersonatedGuardName, $impersonatorGuardName, $impersonator);
            $this->app['events']->dispatch(new LeaveImpersonation($impersonator, $impersonated));
            $this->clear();
            session()->save();
        } catch (Throwable $exception) {
            $this->clearGuardIdentity($impersonatorGuardName);
            $restored = $this->restoreUser($impersonated, $impersonatedGuardName);

            if ($restored) {
                $this->writeImpersonationState($impersonator, $impersonatorGuardName, $impersonatedGuardName, $backTo);
            } else {
                $this->clearGuardIdentity($impersonatedGuardName);
                $this->clear();
            }

            session()->save();
            report($exception);

            return false;
        }

        return true;
    }

    public function clear(): void
    {
        session()->forget(self::SESSION_IMPERSONATOR_ID);
        session()->forget(self::SESSION_IMPERSONATOR_GUARD);
        session()->forget(self::SESSION_IMPERSONATED_GUARD);
        session()->forget(self::SESSION_BACK_TO);
    }

    public function findUserById(mixed $id, ?string $guardName = null): ?Authenticatable
    {
        $guardName = $guardName ?? $this->getDefaultGuard();
        $providerName = $this->app['config']->get("auth.guards.{$guardName}.provider");

        if (empty($providerName)) {
            return null;
        }

        try {
            $userProvider = $this->app['auth']->createUserProvider($providerName);
        } catch (InvalidArgumentException) {
            return null;
        }

        return $userProvider?->retrieveById($id);
    }

    public function getCurrentAuthGuardName(): ?string
    {
        $guards = array_keys($this->app['config']->get('auth.guards', []));
        $defaultGuard = $this->app['auth']->getDefaultDriver();
        $guards = array_values(array_unique([$defaultGuard, ...$guards]));

        foreach ($guards as $guard) {
            if (! is_string($guard) || ! is_array(config("auth.guards.{$guard}"))) {
                continue;
            }

            if ($this->app['auth']->guard($guard)->check()) {
                return $guard;
            }
        }

        return null;
    }

    public function getDefaultGuard(): string
    {
        return (string) config('authz.impersonate.guard', 'web');
    }

    private function writeImpersonationState(
        Authenticatable $impersonator,
        string $sourceGuardName,
        string $targetGuardName,
        ?string $backTo,
    ): void {
        session()->put(self::SESSION_IMPERSONATOR_ID, $impersonator->getAuthIdentifier());
        session()->put(self::SESSION_IMPERSONATOR_GUARD, $sourceGuardName);
        session()->put(self::SESSION_IMPERSONATED_GUARD, $targetGuardName);
        session()->forget(self::SESSION_BACK_TO);

        if ($backTo !== null) {
            session()->put(self::SESSION_BACK_TO, $this->sanitizeBackToUrl($backTo));
        }
    }

    public function canAccessTarget(string | int $targetId): bool
    {
        $target = $this->findUserById($targetId, $this->getCurrentAuthGuardName())
            ?? $this->findUserById($targetId);

        return $target !== null && ImpersonationScopeGuard::canAccessTarget($target);
    }

    public function sanitizeBackToUrl(?string $url): string
    {
        return BackToUrlSanitizer::sanitize($url);
    }

    /**
     * @return Closure(Builder): Builder
     */
    public function userQueryScope(): Closure
    {
        return static fn (Builder $query): Builder => ImpersonationScopeGuard::applyScopeToUserQuery($query);
    }

    private function isAuthorized(Authenticatable $from, Authenticatable $to): bool
    {
        if ($from::class === $to::class && (string) $from->getAuthIdentifier() === (string) $to->getAuthIdentifier()) {
            return false;
        }

        if (method_exists($from, 'canImpersonate')) {
            if (! (bool) $from->canImpersonate()) {
                return false;
            }
        } else {
            $superAdminRole = (string) config('authz.super_admin_role', '');

            if ($superAdminRole === '' || ! UserRoleChecker::hasGlobalRole($from, $superAdminRole)) {
                return false;
            }
        }

        if (method_exists($to, 'canBeImpersonated') && ! (bool) $to->canBeImpersonated()) {
            return false;
        }

        return ImpersonationScopeGuard::canAccessTarget($to);
    }

    private function switchIdentity(string $sourceGuardName, string $targetGuardName, Authenticatable $target): void
    {
        $this->getSessionGuard($sourceGuardName)->quietLogout();

        if ($sourceGuardName !== $targetGuardName) {
            session()->forget('password_hash_' . $sourceGuardName);
        }

        $this->getSessionGuard($targetGuardName)->quietLogin($target);

        $this->updatePasswordHashInSession($target, $targetGuardName);
        $this->rotateSessionId();
    }

    private function rotateSessionId(): void
    {
        session()->migrate(true);
        session()->regenerateToken();
    }

    private function getSessionGuard(string $guardName): SessionGuard
    {
        $guard = $this->app['auth']->guard($guardName);

        if (! $guard instanceof SessionGuard) {
            throw new LogicException("Authz impersonation requires the authz session guard; [{$guardName}] is not configured with it.");
        }

        return $guard;
    }

    private function updatePasswordHashInSession(Authenticatable $user, string $guardName): void
    {
        $passwordHash = $user->getAuthPassword();

        if (empty($passwordHash)) {
            return;
        }

        $guard = $this->getSessionGuard($guardName);
        $hashedPassword = $guard->hashPasswordForCookie($passwordHash);

        session()->put('password_hash_' . $guardName, $hashedPassword);
    }

    private function restoreUser(Authenticatable $user, string $guardName): bool
    {
        try {
            $this->getSessionGuard($guardName)->quietLogin($user);

            $this->updatePasswordHashInSession($user, $guardName);
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }

        return true;
    }

    private function terminateCorruptedSession(): void
    {
        foreach (array_keys((array) config('auth.guards', [])) as $guardName) {
            if (! is_string($guardName)) {
                continue;
            }

            try {
                if ($this->app['auth']->guard($guardName) instanceof SessionGuard) {
                    $this->clearGuardIdentity($guardName);
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        $this->clear();
        $this->rotateSessionId();
        session()->save();
    }

    private function clearGuardIdentity(string $guardName): void
    {
        try {
            $this->getSessionGuard($guardName)->quietLogout();
        } catch (Throwable $exception) {
            report($exception);
        }

        session()->forget('password_hash_' . $guardName);
    }
}
