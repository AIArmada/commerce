<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Support;

use AIArmada\Cart\Data\CartSnapshotData;
use AIArmada\Cart\Features\Snapshots\Api\SnapshotsApi;
use AIArmada\CommerceSupport\Exceptions\NoCurrentOwnerException;
use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Vouchers\Features\Lifecycle\Api\LifecycleApi;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

final class CartSnapshotAccess
{
    /** @var class-string<Model>|null */
    private static ?string $snapshotClass = null;

    private static function enabled(): bool
    {
        return OwnerScopeConfigFactory::fromConfig('cart.owner')->enabled || OwnerScopeConfigFactory::fromConfig('vouchers.owner')->enabled;
    }

    /**
     * @return class-string<Model>
     */
    public static function snapshotModelClass(): string
    {
        return self::$snapshotClass ??= ModelClassGuard::assertModelClass(app(SnapshotsApi::class)->snapshotModelClass());
    }

    public static function snapshotData(Model $record): CartSnapshotData
    {
        $ownerType = $record->getAttribute('owner_type');
        $ownerId = $record->getAttribute('owner_id');
        $updatedAt = $record->getAttribute('updated_at');
        $checkoutStartedAt = $record->getAttribute('checkout_started_at');
        $checkoutAbandonedAt = $record->getAttribute('checkout_abandoned_at');

        return new CartSnapshotData(
            id: (string) $record->getKey(),
            identifier: (string) $record->getAttribute('identifier'),
            instance: (string) $record->getAttribute('instance'),
            ownerType: is_string($ownerType) ? $ownerType : null,
            ownerId: is_string($ownerId) || is_int($ownerId) ? $ownerId : null,
            subtotal: (int) $record->getAttribute('subtotal'),
            total: (int) $record->getAttribute('total'),
            quantity: (int) $record->getAttribute('quantity'),
            itemsCount: (int) $record->getAttribute('items_count'),
            currency: (string) $record->getAttribute('currency'),
            updatedAt: $updatedAt instanceof DateTimeImmutable ? $updatedAt : null,
            checkoutStartedAt: $checkoutStartedAt instanceof DateTimeImmutable ? $checkoutStartedAt : null,
            checkoutAbandonedAt: $checkoutAbandonedAt instanceof DateTimeImmutable ? $checkoutAbandonedAt : null,
            savings: (int) $record->getAttribute('savings'),
        );
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function scope(Builder $query): Builder
    {
        if (! self::enabled()) {
            return $query;
        }

        $snapshotConfig = OwnerScopeConfigFactory::forModelClass(self::snapshotModelClass());
        $config = $snapshotConfig->enabled
            ? $snapshotConfig
            : OwnerScopeConfigFactory::forModelClass(ModelClassGuard::assertModelClass(app(LifecycleApi::class)->voucherModelClass()));
        $owner = OwnerContext::resolveConfigured($config);
        OwnerContext::assertResolvedOrExplicitGlobal($owner);

        return OwnerQuery::applyToEloquentBuilder($query, $owner, false);
    }

    public static function canApply(Model $record): bool
    {
        $snapshotClass = self::snapshotModelClass();

        if (! $record instanceof $snapshotClass) {
            return false;
        }

        if (Gate::getPolicyFor($record) !== null) {
            return Gate::allows('update', $record);
        }

        return FilamentPermission::hasAbility('voucher.apply');
    }

    public static function allows(Model $record): bool
    {
        $snapshotClass = self::snapshotModelClass();

        if (! $record instanceof $snapshotClass) {
            return false;
        }

        if (! self::enabled()) {
            return true;
        }

        try {
            return self::scope($snapshotClass::query())->whereKey($record->getKey())->exists();
        } catch (NoCurrentOwnerException) {
            return false;
        }
    }
}
