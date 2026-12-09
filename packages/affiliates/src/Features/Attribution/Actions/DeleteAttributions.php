<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Actions;

use AIArmada\Affiliates\Features\Attribution\Api\AttributionRemoval;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionAttributionMaintenance;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateAccessGuard;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateLifecycleReference;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

final readonly class DeleteAttributions implements AttributionRemoval
{
    public function __construct(
        private ConversionAttributionMaintenance $conversions,
        private AffiliateAccessGuard $affiliates,
        private AffiliateProfileReader $profiles,
    ) {}

    public function deleteMany(array $attributionIds): void
    {
        if ($attributionIds === []) {
            return;
        }

        $this->remove(AffiliateAttribution::query()->whereIn('id', $attributionIds));
    }

    public function deleteForAffiliate(string $affiliateId): void
    {
        $this->affiliates->assertCanWrite($affiliateId, spl_object_id((new AffiliateAttribution)->getConnection()));
        $this->remove(AffiliateAttribution::query()->where('affiliate_id', $affiliateId));
    }

    /**
     * @param  list<string>  $retainedAttributionIds
     * @param  list<string>  $retainedLinkIds
     */
    public function deleteUnreferencedForAffiliate(AffiliateLifecycleReference $reference, array $retainedAttributionIds, array $retainedLinkIds): void
    {
        $connection = (new AffiliateAttribution)->getConnection();

        if ($connection !== (new AffiliateTouchpoint)->getConnection()) {
            throw new LogicException('Attribution cleanup requires a shared database connection.');
        }

        $connection->transaction(function () use ($reference, $retainedAttributionIds, $retainedLinkIds, $connection): void {
            $profile = $this->profiles->lock($reference->id, spl_object_id($connection));

            if ($profile === null || ! $reference->matches($profile->reference)) {
                throw new AuthorizationException('Affiliate reference is outside the authorized identity.');
            }

            $attributions = AffiliateAttribution::query()
                ->where('affiliate_id', $reference->id)
                ->where('owner_type', $reference->ownerType)
                ->where('owner_id', $reference->ownerId)
                ->whereNotIn('id', $retainedAttributionIds);

            $touchpoints = AffiliateTouchpoint::query()
                ->where('affiliate_id', $reference->id)
                ->where('owner_type', $reference->ownerType)
                ->where('owner_id', $reference->ownerId);

            (clone $attributions)->lockForUpdate()->chunkById(100, function ($rows) use ($connection, $touchpoints): void {
                $ids = array_values($rows->map(fn (AffiliateAttribution $row): string => (string) $row->getKey())->all());
                $this->conversions->assertUnreferenced($ids, spl_object_id($connection));

                (clone $touchpoints)->whereIn('affiliate_attribution_id', $ids)->delete();

                foreach ($rows as $row) {
                    if (! $row->delete()) {
                        throw new LogicException('The affiliate attribution could not be deleted.');
                    }
                }
            });

            $touchpoints->whereNotIn('affiliate_attribution_id', $retainedAttributionIds)
                ->where(static fn ($query) => $query->whereNull('affiliate_link_id')->orWhereNotIn('affiliate_link_id', $retainedLinkIds))
                ->delete();
        });
    }

    /** @param Builder<AffiliateAttribution> $query */
    private function remove(Builder $query): void
    {
        $connection = $query->getModel()->getConnection();

        $this->affiliates->assertConnection(spl_object_id($connection));

        if ($connection !== (new AffiliateTouchpoint)->getConnection()) {
            throw new LogicException('Attribution removal requires a shared database connection.');
        }

        $connection->transaction(function () use ($query, $connection): void {
            (clone $query)->lockForUpdate()->chunkById(100, function ($attributions) use ($connection): void {
                $ids = array_values($attributions->map(fn (AffiliateAttribution $attribution): string => (string) $attribution->getKey())->all());

                AffiliateTouchpoint::query()->whereIn('affiliate_attribution_id', $ids)->delete();
                $this->conversions->detachAttributions($ids, spl_object_id($connection));

                foreach ($attributions as $attribution) {

                    if (! $attribution->delete()) {
                        throw new LogicException('The affiliate attribution could not be deleted.');
                    }
                }
            });
        }, attempts: 3);
    }
}
