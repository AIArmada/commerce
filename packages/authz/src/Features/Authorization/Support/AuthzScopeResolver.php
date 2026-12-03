<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Support;

use AIArmada\Authz\Exceptions\ScopeResolutionException;
use AIArmada\Authz\Features\Authorization\Actions\EnsureScopeForModel;
use AIArmada\Authz\Features\Authorization\Models\AuthzScope;
use Illuminate\Database\Eloquent\Model;

final class AuthzScopeResolver
{
    /**
     * Resolve a scope reference to an Authz scope identifier.
     *
     * Explicit null is the deliberate global scope. Every other value must
     * resolve to a scope identifier or throw: a scope that cannot be
     * resolved must never fall back to the global permission context.
     *
     * @throws ScopeResolutionException when a non-null scope cannot resolve.
     */
    public static function resolveId(mixed $scope): string | int | null
    {
        if ($scope === null) {
            return null;
        }

        if ($scope instanceof AuthzScope) {
            if ($scope->getKey() === null || ! $scope->exists || ! AuthzScope::query()->whereKey($scope->getKey())->exists()) {
                throw ScopeResolutionException::forScope($scope, 'the Authz scope record does not exist');
            }

            return $scope->getKey();
        }

        if ($scope instanceof Model) {
            return self::resolveModelId($scope);
        }

        if (is_string($scope) && $scope !== '') {
            return $scope;
        }

        if (is_int($scope)) {
            return $scope;
        }

        throw ScopeResolutionException::forScope(
            $scope,
            'expected a persisted model, an Authz scope record, or a non-empty scope identifier',
        );
    }

    public static function findModelId(Model $scope): string | int | null
    {
        if ($scope instanceof AuthzScope) {
            return self::resolveId($scope);
        }

        $scopeableType = $scope->getMorphClass();
        $scopeableId = $scope->getKey();

        if (! $scope->exists || $scopeableType === '' || $scopeableId === null || $scopeableId === '') {
            throw ScopeResolutionException::forScope($scope, 'the model scope is not persisted');
        }

        $attributes = [
            'scopeable_type' => $scopeableType,
            'scopeable_id' => $scopeableId,
        ];

        return AuthzScope::query()->where($attributes)->value('id');
    }

    private static function resolveModelId(Model $scope): string | int
    {
        $existingId = self::findModelId($scope);

        if ($existingId !== null) {
            return $existingId;
        }

        if (! config('authz.scopes.auto_create', true)) {
            throw ScopeResolutionException::forScope(
                $scope,
                'no Authz scope exists for the model and automatic scope creation is disabled',
            );
        }

        $label = null;

        if (method_exists($scope, 'getAuthzScopeLabel')) {
            $label = $scope->getAuthzScopeLabel();
        }

        return app(EnsureScopeForModel::class)->execute($scope, $label)->getKey();
    }
}
