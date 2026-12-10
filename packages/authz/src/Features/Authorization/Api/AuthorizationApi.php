<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Api;

use AIArmada\CommerceSupport\Data\RecordReference;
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

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createUser(string $userModel, array $attributes): RecordReference;

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateUser(RecordReference $record, array $attributes): RecordReference;

    public function clearCache(): void;

    public function shouldScopeRecordsToTenant(): bool;

    /**
     * Returns a scope that restricts a query to records in the active tenant team.
     */
    public function tenantRecordScope(): Closure;
}
