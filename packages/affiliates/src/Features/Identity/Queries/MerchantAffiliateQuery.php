<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Identity\Queries;

use AIArmada\Affiliates\Contracts\MerchantIdentity;
use AIArmada\Affiliates\Data\MerchantAffiliate;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\States\Active;
use AIArmada\CommerceSupport\Data\OwnerTableReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Merchant affiliate recognition.
 *
 * Merchant rows resolve by id; verified general contact email maps to
 * Active affiliates, preferring the current owner when one is resolved.
 * Unknown ids resolve to null — recognition never gates.
 */
final class MerchantAffiliateQuery implements MerchantIdentity
{
    public function ownerTable(): OwnerTableReference
    {
        $affiliate = new Affiliate;

        return new OwnerTableReference($affiliate->getTable(), $affiliate->getKeyName(), spl_object_id($affiliate->getConnection()));
    }

    public function find(string $id): ?MerchantAffiliate
    {
        if (! Str::isUuid($id)) {
            return null;
        }

        $affiliate = Affiliate::query()->withoutOwnerScope()->whereKey($id)->first();

        return $affiliate instanceof Affiliate ? self::toMerchantAffiliate($affiliate) : null;
    }

    public function findAccessible(string $id): ?MerchantAffiliate
    {
        if (! Str::isUuid($id)) {
            return null;
        }

        if (! OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
            return $this->find($id);
        }

        try {
            $affiliate = OwnerWriteGuard::findOrFailForOwner(
                Affiliate::class,
                $id,
                includeGlobal: false,
            );
        } catch (AuthorizationException) {
            return null;
        }

        return self::toMerchantAffiliate($affiliate);
    }

    public function accessibleCodes(array $ids): array
    {
        $ids = array_values(array_filter($ids, static fn (string $id): bool => Str::isUuid($id)));

        if ($ids === []) {
            return [];
        }

        $query = Affiliate::query()->withoutOwnerScope();
        $config = Affiliate::ownerScopeConfig();

        if ($config->enabled) {
            try {
                $owner = OwnerContext::resolveConfigured($config);
                OwnerContext::assertResolvedOrExplicitGlobal($owner);
            } catch (AuthorizationException) {
                return [];
            }

            $query = OwnerQuery::applyToEloquentBuilder(
                $query,
                $owner,
                false,
                $config->ownerTypeColumn,
                $config->ownerIdColumn,
            );
        }

        return $query->whereKey($ids)->pluck('code', 'id')->all();
    }

    public function findIdForEmail(string $email): ?string
    {
        $normalized = mb_strtolower(mb_trim($email));

        if ($normalized === '') {
            return null;
        }

        $query = Affiliate::query()
            ->withoutOwnerScope()
            ->whereHas('contactMethods', function (Builder $query) use ($normalized): void {
                $query->withoutGlobalScope(OwnerScope::class)
                    ->where('type', 'email')
                    ->where('purpose', 'general')
                    ->where('is_verified', true)
                    ->where(fn (Builder $q) => $q->where('normalized_value', $normalized)
                        ->orWhereRaw('LOWER(TRIM(value)) = ?', [$normalized]));
            })
            ->whereState('status', Active::class);

        $config = OwnerScopeConfigFactory::fromConfig('affiliates.owner');

        if (! $config->enabled) {
            return self::uniqueId(array_values((clone $query)->limit(2)->pluck('id')->all()));
        }

        $owner = OwnerContext::resolve();

        if ($owner !== null) {
            $owned = array_values((clone $query)
                ->where($config->ownerTypeColumn, $owner->getMorphClass())
                ->where($config->ownerIdColumn, $owner->getKey())
                ->limit(2)
                ->pluck('id')
                ->all());

            if ($owned !== []) {
                return self::uniqueId($owned);
            }

            if (! $config->includeGlobal || OwnerScopeOverride::suppressIncludeGlobal()) {
                return null;
            }
        }

        return self::uniqueId(
            array_values((clone $query)
                ->whereNull($config->ownerTypeColumn)
                ->whereNull($config->ownerIdColumn)
                ->limit(2)
                ->pluck('id')
                ->all())
        );
    }

    /** @param list<mixed> $ids */
    private static function uniqueId(array $ids): ?string
    {
        return count($ids) === 1 ? (string) $ids[0] : null;
    }

    private static function toMerchantAffiliate(Affiliate $affiliate): MerchantAffiliate
    {
        /** @var string|null $ownerType */
        $ownerType = $affiliate->owner_type;
        /** @var string|int|null $ownerId */
        $ownerId = $affiliate->owner_id;

        return new MerchantAffiliate(
            id: (string) $affiliate->getKey(),
            code: (string) $affiliate->code,
            handle: $affiliate->handle,
            email: $affiliate->contact_email,
            ownerType: $ownerType,
            ownerId: $ownerId,
        );
    }
}
