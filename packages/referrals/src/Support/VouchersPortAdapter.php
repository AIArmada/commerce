<?php

declare(strict_types=1);

namespace AIArmada\Referrals\Support;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\Referrals\Contracts\ReferralVoucherPort;
use AIArmada\Referrals\Data\ReferralVoucherCreation;
use AIArmada\Referrals\Data\ReferralVoucherExpiry;
use AIArmada\Referrals\Data\ReferralVoucherSnapshot;
use AIArmada\Vouchers\Data\VoucherData;
use AIArmada\Vouchers\Features\Lifecycle\Api\VoucherCreator;
use AIArmada\Vouchers\Features\Lifecycle\Api\VoucherExpiry;
use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

final class VouchersPortAdapter implements ReferralVoucherPort
{
    private const string VOUCHER_MODEL = 'AIArmada\Vouchers\Features\Lifecycle\Models\Voucher';

    public function creatorAvailable(): bool
    {
        return interface_exists(VoucherCreator::class) && class_exists(self::VOUCHER_MODEL);
    }

    public function expiryAvailable(): bool
    {
        return interface_exists(VoucherExpiry::class) && class_exists(self::VOUCHER_MODEL);
    }

    public function connectionName(): string
    {
        if (! class_exists(self::VOUCHER_MODEL)) {
            return '';
        }

        return (string) $this->voucherModel()->getConnection()->getName();
    }

    public function findByCode(string $code, ?string $ownerType, ?string $ownerId): ?ReferralVoucherSnapshot
    {
        $voucher = $this->voucherQuery($ownerType, $ownerId)->where('code', $code)->first();

        return $voucher instanceof Model ? $this->snapshot($voucher) : null;
    }

    public function create(array $data, ?string $ownerType, ?string $ownerId): ReferralVoucherCreation
    {
        $action = app(VoucherCreator::class);

        if (! method_exists($action, 'handle')) {
            return new ReferralVoucherCreation(code: null, handleMissing: true);
        }

        $voucher = OwnerScopeConfigFactory::fromConfig('vouchers.owner')->enabled
            ? OwnerContext::withOwner($this->owner($ownerType, $ownerId), fn () => $action->handle($data))
            : $action->handle($data);

        if (! $voucher instanceof VoucherData) {
            return new ReferralVoucherCreation(code: null, handleMissing: false);
        }

        return new ReferralVoucherCreation(code: $voucher->code, handleMissing: false);
    }

    public function expire(string $code, ?string $ownerType, ?string $ownerId): ReferralVoucherExpiry
    {
        $action = app(VoucherExpiry::class);

        if (! method_exists($action, 'handle')) {
            return new ReferralVoucherExpiry(handleMissing: true, expired: false);
        }

        $voucher = $this->voucherQuery($ownerType, $ownerId)->where('code', $code)->first();

        if (! $voucher instanceof Model) {
            return new ReferralVoucherExpiry(handleMissing: false, expired: false);
        }

        OwnerContext::withOwner($this->owner($ownerType, $ownerId), fn () => OwnerScopeOverride::withoutIncludeGlobal(
            fn () => $action->handle($code),
        ));

        $refreshed = $voucher->fresh();

        return new ReferralVoucherExpiry(
            handleMissing: false,
            expired: $refreshed instanceof Model && $this->isExpired($refreshed),
        );
    }

    private function voucherModel(): Model
    {
        /** @var Model $model */
        $model = app(self::VOUCHER_MODEL);

        return $model;
    }

    /**
     * @return Builder<Model>
     */
    private function voucherQuery(?string $ownerType, ?string $ownerId): Builder
    {
        $query = $this->voucherModel()->newQuery();

        if (! OwnerScopeConfigFactory::fromConfig('vouchers.owner')->enabled) {
            return $query;
        }

        return OwnerQuery::applyToEloquentBuilder(
            $query->withoutGlobalScope(OwnerScope::class),
            $this->owner($ownerType, $ownerId),
            false,
        );
    }

    private function owner(?string $ownerType, ?string $ownerId): ?Model
    {
        if (($ownerType === null) !== ($ownerId === null)) {
            throw new RuntimeException('The referral reward owner tuple is incomplete.');
        }

        return OwnerContext::fromTypeAndId($ownerType, $ownerId);
    }

    private function snapshot(Model $voucher): ReferralVoucherSnapshot
    {
        $metadata = $voucher->getAttribute('metadata');
        $type = $voucher->getAttribute('type');

        return new ReferralVoucherSnapshot(
            metadata: is_array($metadata) ? $metadata : null,
            usageLimit: $voucher->getAttribute('usage_limit'),
            usageLimitPerUser: $voucher->getAttribute('usage_limit_per_user'),
            value: $voucher->getAttribute('value'),
            currency: $voucher->getAttribute('currency'),
            type: $type instanceof BackedEnum ? $type->value : $type,
            redeemable: method_exists($voucher, 'canBeRedeemed') ? (bool) $voucher->canBeRedeemed() : false,
            expired: $this->isExpired($voucher),
        );
    }

    private function isExpired(Model $voucher): bool
    {
        $status = $voucher->getAttribute('status');

        return is_object($status) && str_ends_with($status::class, '\\Expired');
    }
}
