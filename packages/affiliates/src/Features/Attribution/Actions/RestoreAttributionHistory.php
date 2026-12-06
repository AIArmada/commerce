<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Actions;

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateHistoryRow;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramReferenceReader;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;

final readonly class RestoreAttributionHistory
{
    public function __construct(private AffiliateProfileReader $profiles, private ProgramReferenceReader $programs) {}

    public function restoreLink(AffiliateHistoryRow $row): bool
    {
        return $this->restore(new AffiliateLink, $row);
    }

    public function restoreAttribution(AffiliateHistoryRow $row): bool
    {
        return $this->restore(new AffiliateAttribution, $row);
    }

    public function restoreTouchpoint(AffiliateHistoryRow $row): bool
    {
        return $this->restore(new AffiliateTouchpoint, $row);
    }

    private function restore(AffiliateLink|AffiliateAttribution|AffiliateTouchpoint $model, AffiliateHistoryRow $row): bool
    {
        $connection = $model->getConnection();

        if ($connection !== (new AffiliateLink)->getConnection() || $connection !== (new AffiliateAttribution)->getConnection()
            || $connection !== (new AffiliateTouchpoint)->getConnection()) {
            throw new LogicException('Attribution history restoration requires a shared database connection.');
        }

        return $connection->transaction(function () use ($model, $row, $connection): bool {
            $owner = OwnerContext::resolve();
            if ($owner === null || ! $owner->exists || $owner->getMorphClass() !== $row->affiliate->ownerType
                || (string) $owner->getKey() !== $row->affiliate->ownerId || $owner->getConnection() !== $connection) {
                throw new AuthorizationException('Affiliate history restoration requires the exact persisted owner.');
            }

            $profile = $this->profiles->lock($row->affiliate->id, spl_object_id($connection));

            if ($profile === null || $row->affiliate->ownerId === null || ! $row->affiliate->matches($profile->reference)) {
                throw new AuthorizationException('Affiliate history restoration requires the exact owned profile.');
            }

            $id = $row->id();
            $attributes = $row->attributes;

            if ($id === null || ! $row->matchesAffiliate() || $model->newQueryWithoutScopes()->whereKey($id)->exists()) {
                return false;
            }

            if (! $model instanceof AffiliateLink
                && (! $row->matchesOwner() || ($attributes['affiliate_code'] ?? null) !== $profile->code)) {
                return false;
            }

            $programId = $attributes[$model instanceof AffiliateLink ? 'program_id' : 'affiliate_program_id'] ?? null;
            if ($programId !== null && (! is_string($programId) || ! Str::isUuid($programId)
                || ! $this->programs->existsForOwner($programId, $row->affiliate->ownerType, $row->affiliate->ownerId, spl_object_id($connection), includeGlobal: true))) {
                return false;
            }

            if (! $model instanceof AffiliateLink) {
                $linkId = $attributes['affiliate_link_id'] ?? null;
                if ($linkId !== null && (! is_string($linkId) || ! Str::isUuid($linkId)
                    || ! AffiliateLink::query()->whereKey($linkId)->where('affiliate_id', $row->affiliate->id)->exists())) {
                    return false;
                }
            }

            if ($model instanceof AffiliateTouchpoint) {
                $attributionId = $attributes['affiliate_attribution_id'] ?? null;
                if (! is_string($attributionId) || ! Str::isUuid($attributionId)
                    || ! AffiliateAttribution::query()->whereKey($attributionId)->where('affiliate_id', $row->affiliate->id)
                        ->where('owner_type', $row->affiliate->ownerType)->where('owner_id', $row->affiliate->ownerId)->exists()) {
                    return false;
                }
            }

            if ($model instanceof AffiliateLink) {
                $attributes['deactivated_at'] ??= CarbonImmutable::now()->toDateTimeString();
            } elseif ($model instanceof AffiliateAttribution) {
                $now = CarbonImmutable::now();
                $expiresAt = $attributes['expires_at'] ?? null;
                if (! is_string($expiresAt) || CarbonImmutable::parse($expiresAt)->greaterThan($now)) {
                    $attributes['expires_at'] = $now->toDateTimeString();
                }
            }

            $model->timestamps = false;
            $model->setRawAttributes($attributes, true);

            if (! $model->saveQuietly()) {
                throw new RuntimeException('Attribution history restoration failed.');
            }

            return true;
        });
    }
}
