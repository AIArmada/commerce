<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Support;

use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Cashier\Contracts\BillableContract;
use AIArmada\CommerceSupport\Data\OwnerScopeConfig;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\CommerceSupport\Traits\HasOwner;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

final class BillingOwnerScope
{
    public static function configuredBillableModel(): ?string
    {
        return self::billableModel();
    }

    /** @return class-string<Model>|null */
    public static function billableModel(?string $override = null): ?string
    {
        foreach ([$override, config('cashier.models.billable')] as $candidate) {
            if (! is_string($candidate) || mb_trim($candidate) === '') {
                continue;
            }

            return self::normalizeModelClass($candidate);
        }

        return self::normalizeModelClass(config('auth.providers.users.model'));
    }

    /** @return class-string<Model> */
    public static function requireBillableModel(?string $override = null): string
    {
        $model = self::billableModel($override);

        if ($model === null) {
            throw new RuntimeException('Cashier requires a configured billable Eloquent model class.');
        }

        return $model;
    }

    public static function modelOwnerConfig(string $modelClass): ?OwnerScopeConfig
    {
        if (! class_exists($modelClass) || ! is_a($modelClass, Model::class, true)) {
            return null;
        }

        if (method_exists($modelClass, 'ownerScopeConfig')) {
            $config = $modelClass::ownerScopeConfig();

            return $config instanceof OwnerScopeConfig ? $config : null;
        }

        if (in_array(HasOwner::class, class_uses_recursive($modelClass), true)) {
            return OwnerScopeConfigFactory::forModelClass($modelClass);
        }

        return null;
    }

    public static function effectiveOwnerConfig(string $modelClass): ?OwnerScopeConfig
    {
        $native = self::modelOwnerConfig($modelClass);

        if ($native === null) {
            return null;
        }

        $globalEnabled = OwnerScopeConfigFactory::fromGlobal()->enabled;

        if (! $native->enabled && ! $globalEnabled) {
            return null;
        }

        if ($native->enabled && ! $globalEnabled) {
            return $native;
        }

        return new OwnerScopeConfig(
            enabled: true,
            includeGlobal: $native->includeGlobal,
            owner: $native->owner,
            ownerTypeColumn: $native->ownerTypeColumn,
            ownerIdColumn: $native->ownerIdColumn,
            autoAssignOnCreate: $native->autoAssignOnCreate,
        );
    }

    public static function billableOwnerConfig(?string $override = null): ?OwnerScopeConfig
    {
        $model = self::billableModel($override);

        if ($model === null) {
            return null;
        }

        $globalEnabled = OwnerScopeConfigFactory::fromGlobal()->enabled;
        $overrideModel = self::normalizeModelClass($override);
        $native = $overrideModel === null ? self::modelOwnerConfig($model) : self::modelOwnerConfig($overrideModel);
        $configuredModel = self::configuredBillableModel();
        $configuredNative = $configuredModel === null ? null : self::modelOwnerConfig($configuredModel);

        $enforcedNative = match (true) {
            $native?->enabled === true => $native,
            $configuredNative?->enabled === true => $configuredNative,
            default => null,
        };

        if (! $globalEnabled && $enforcedNative === null) {
            return null;
        }

        $base = $enforcedNative ?? $native ?? $configuredNative;

        if ($base === null) {
            return null;
        }

        return new OwnerScopeConfig(
            enabled: true,
            includeGlobal: $base->includeGlobal,
            owner: $base->owner,
            ownerTypeColumn: $base->ownerTypeColumn,
            ownerIdColumn: $base->ownerIdColumn,
            autoAssignOnCreate: $base->autoAssignOnCreate,
        );
    }

    public static function ownerModeEnabled(?string $override = null): bool
    {
        if (OwnerScopeConfigFactory::fromGlobal()->enabled) {
            return true;
        }

        $overrideModel = self::normalizeModelClass($override);

        if ($overrideModel !== null && self::modelOwnerConfig($overrideModel)?->enabled === true) {
            return true;
        }

        $configured = self::configuredBillableModel();

        return $configured !== null && self::modelOwnerConfig($configured)?->enabled === true;
    }

    public static function resolveOwner(?OwnerScopeConfig $config = null): ?Model
    {
        return $config === null
            ? OwnerContext::resolve()
            : OwnerContext::resolveConfigured($config);
    }

    public static function isConfiguredBillable(Model $billable): bool
    {
        $configured = self::billableModel();

        return $configured !== null && $billable instanceof $configured;
    }

    public static function assertBillableInScope(BillableContract $billable): void
    {
        $configuredScopeEnabled = self::ownerModeEnabled();
        $nativeScope = $billable instanceof Model ? self::modelOwnerConfig($billable::class) : null;

        if (! $configuredScopeEnabled && $nativeScope?->enabled !== true) {
            return;
        }

        if (! $billable instanceof Model) {
            throw new AuthorizationException('Cashier owner-scoped billing requires an Eloquent billable model.');
        }

        if ($configuredScopeEnabled && ! self::isConfiguredBillable($billable)) {
            throw new AuthorizationException('Billable is not the configured cashier billable model.');
        }

        $config = $configuredScopeEnabled ? self::billableOwnerConfig() : $nativeScope;
        $owner = self::resolveOwner($config);

        if ($owner !== null) {
            if (self::billableMatchesOwner($billable, $owner, $config)) {
                return;
            }

            throw new AuthorizationException('Cross-owner billing mutation blocked for ' . $billable::class . '.');
        }

        if (OwnerContext::isExplicitGlobal() && self::billableMatchesOwner($billable, null, $config)) {
            return;
        }

        throw new AuthorizationException('Owner context is required for owner-scoped billing mutations.');
    }

    public static function billableMatchesOwner(Model $billable, ?Model $owner, ?OwnerScopeConfig $config = null): bool
    {
        if (! self::hasPersistedIdentity($billable)) {
            return false;
        }

        $config ??= self::identityConfigFor($billable);

        if ($owner === null) {
            return $config !== null && self::hasExplicitGlobalOwnerTuple($billable, $config);
        }

        if (! self::hasPersistedIdentity($owner)) {
            return false;
        }

        if ($config === null) {
            return self::isPersistedSubjectIdentity($billable, $owner);
        }

        $tuple = self::persistedOwnerTuple($billable, $config);

        if ($tuple === null) {
            return false;
        }

        [$ownerType, $ownerId] = $tuple;

        if (! self::isIdentifier($ownerType) || ! self::isIdentifier($ownerId)) {
            return false;
        }

        return (string) $ownerType === $owner->getMorphClass()
            && (string) $ownerId === (string) $owner->getKey();
    }

    public static function constrainQuery(
        Builder $query,
        ?Model $owner,
        OwnerScopeConfig $config,
        bool $includeGlobal = false,
    ): Builder {
        return OwnerQuery::applyToEloquentBuilder(
            $query->withoutGlobalScope(OwnerScope::class),
            $owner,
            $includeGlobal,
            $config->ownerTypeColumn,
            $config->ownerIdColumn,
        );
    }

    /**
     * @return class-string<Model>|null
     */
    private static function normalizeModelClass(mixed $model): ?string
    {
        if (! is_string($model)) {
            return null;
        }

        $model = mb_trim($model);

        if ($model === '' || ! class_exists($model) || ! is_a($model, Model::class, true)) {
            return null;
        }

        /** @var class-string<Model> $model */
        return $model;
    }

    private static function identityConfigFor(Model $billable): ?OwnerScopeConfig
    {
        $native = self::modelOwnerConfig($billable::class);

        if ($native !== null) {
            return $native;
        }

        $configured = self::configuredBillableModel();

        if ($configured === null || self::modelOwnerConfig($configured) === null) {
            return null;
        }

        return self::billableOwnerConfig();
    }

    private static function hasPersistedIdentity(Model $model): bool
    {
        if (! $model->exists) {
            return false;
        }

        $storedKey = $model->getRawOriginal($model->getKeyName());

        return self::isIdentifier($storedKey) && (string) $storedKey === (string) $model->getKey();
    }

    private static function isIdentifier(mixed $value): bool
    {
        return (is_int($value) || is_string($value)) && mb_trim((string) $value) !== '';
    }

    private static function isPersistedSubjectIdentity(Model $billable, Model $owner): bool
    {
        return $billable::class === $owner::class
            && self::hasPersistedIdentity($billable)
            && self::hasPersistedIdentity($owner)
            && (string) $billable->getKey() === (string) $owner->getKey();
    }

    /**
     * @return array{0: mixed, 1: mixed}|null
     */
    private static function persistedOwnerTuple(Model $billable, OwnerScopeConfig $config): ?array
    {
        if (! self::hasPersistedIdentity($billable)) {
            return null;
        }

        $typeColumn = $config->ownerTypeColumn;
        $idColumn = $config->ownerIdColumn;
        $attributes = $billable->getRawOriginal();

        if (! array_key_exists($typeColumn, $attributes) || ! array_key_exists($idColumn, $attributes)) {
            $fresh = $billable->newQueryWithoutScopes()
                ->whereKey($billable->getKey())
                ->first([$billable->getKeyName(), $typeColumn, $idColumn]);

            if (! $fresh instanceof Model) {
                return null;
            }

            $attributes = $fresh->getRawOriginal();
        }

        if (! array_key_exists($typeColumn, $attributes) || ! array_key_exists($idColumn, $attributes)) {
            return null;
        }

        return [$attributes[$typeColumn], $attributes[$idColumn]];
    }

    private static function hasExplicitGlobalOwnerTuple(Model $billable, OwnerScopeConfig $config): bool
    {
        $tuple = self::persistedOwnerTuple($billable, $config);

        return $tuple !== null && $tuple[0] === null && $tuple[1] === null;
    }
}
