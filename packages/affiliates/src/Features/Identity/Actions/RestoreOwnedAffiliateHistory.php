<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Identity\Actions;

use AIArmada\Affiliates\Features\Identity\Api\AffiliateHistoryRow;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use LogicException;
use RuntimeException;

final readonly class RestoreOwnedAffiliateHistory
{
    public function handle(AffiliateHistoryRow $row): bool
    {
        $owner = OwnerContext::resolve();
        $connection = (new Affiliate)->getConnection();

        if ($owner === null || ! $owner->exists || $owner->getMorphClass() !== $row->affiliate->ownerType
            || (string) $owner->getKey() !== $row->affiliate->ownerId || ! $row->matchesOwner()) {
            throw new AuthorizationException('Affiliate restoration requires the exact persisted owner.');
        }

        if ($owner->getConnection() !== $connection) {
            throw new LogicException('Affiliate restoration requires a shared owner database connection.');
        }

        if ($row->id() !== $row->affiliate->id || ($row->attributes['identity_sealed_at'] ?? null) !== null
            || ($row->attributes['parent_affiliate_id'] ?? null) !== null || ($row->attributes['rank_id'] ?? null) !== null) {
            return false;
        }

        return $connection->transaction(function () use ($row, $owner): bool {
            $owner->newQuery()->whereKey($owner->getKey())->lockForUpdate()->firstOrFail();

            if ((new Affiliate)->newQueryWithoutScopes()->whereKey($row->affiliate->id)->exists()) {
                return false;
            }

            $attributes = $row->attributes;
            $attributes['deactivated_at'] ??= CarbonImmutable::now()->toDateTimeString();
            $attributes['network_depth'] = 0;
            $attributes['direct_downline_count'] = 0;
            $attributes['total_downline_count'] = 0;
            $affiliate = new Affiliate;
            $affiliate->timestamps = false;
            $affiliate->setRawAttributes($attributes, true);

            if (! $affiliate->saveQuietly()) {
                throw new RuntimeException('Affiliate history restoration failed.');
            }

            return true;
        });
    }
}
