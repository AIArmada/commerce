<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Api;

use Closure;

interface AuthorizationApi
{
    public function buildPermissionKeyUsing(Closure $callback): static;

    public function buildPermissionKey(string $subject, string $action): string;

    /** @return array<string, string> */
    public function getCustomPermissions(): array;

    public function resolveScopeId(mixed $scope): string | int | null;

    /**
     * @param  object|null  $user  Authorizable user object whose cached permission state resets around the callback.
     */
    public function withScope(mixed $scope, callable $callback, ?object $user = null): mixed;

    /**
     * @param  object  $user  Authorizable user object checked against the ability.
     */
    public function userCanInScope(object $user, string $ability, mixed $scope): bool;

    /**
     * @param  object  $user  Authorizable user object checked against the ability.
     */
    public function userHasPermissionAcrossScopes(object $user, string $ability): bool;

    public function clearCache(): void;

    public function shouldScopeRecordsToTenant(): bool;

    /** @return Closure(\Illuminate\Database\Eloquent\Builder): \Illuminate\Database\Eloquent\Builder */
    public function tenantRecordScope(): Closure;
}
