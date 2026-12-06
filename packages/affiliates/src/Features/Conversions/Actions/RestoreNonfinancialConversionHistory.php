<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Actions;

use AIArmada\Affiliates\Features\Attribution\Api\AttributionConversionReader;
use AIArmada\Affiliates\Features\Attribution\Api\TrackingLinkReader;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\PendingConversion;
use AIArmada\Affiliates\Features\Conversions\States\RejectedConversion;
use AIArmada\Affiliates\Features\Conversions\States\ReversedConversion;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateHistoryRow;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramReferenceReader;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class RestoreNonfinancialConversionHistory
{
    public function __construct(
        private AffiliateProfileReader $profiles,
        private AttributionConversionReader $attributions,
        private TrackingLinkReader $links,
        private ProgramReferenceReader $programs,
    ) {}

    public function handle(AffiliateHistoryRow $row): bool
    {
        $connection = (new AffiliateConversion)->getConnection();

        return $connection->transaction(function () use ($row, $connection): bool {
            $owner = OwnerContext::resolve();
            if ($owner === null || ! $owner->exists || $owner->getMorphClass() !== $row->affiliate->ownerType
                || (string) $owner->getKey() !== $row->affiliate->ownerId || $owner->getConnection() !== $connection) {
                throw new AuthorizationException('Affiliate history restoration requires the exact persisted owner.');
            }

            $profile = $this->profiles->lock($row->affiliate->id, spl_object_id($connection));

            if ($profile === null || $row->affiliate->ownerId === null || ! $row->affiliate->matches($profile->reference)) {
                throw new AuthorizationException('Conversion history restoration requires the exact owned profile.');
            }

            $attributes = $row->attributes;
            $id = $row->id();

            if ($id === null || ! $row->matchesAffiliate() || ! $row->matchesOwner()
                || ($attributes['affiliate_code'] ?? null) !== $profile->code
                || ($attributes['affiliate_payout_id'] ?? null) !== null || ($attributes['paid_at'] ?? null) !== null
                || ! in_array($attributes['status'] ?? null, [PendingConversion::$name, ApprovedConversion::$name, RejectedConversion::$name, ReversedConversion::$name], true)
                || (new AffiliateConversion)->newQueryWithoutScopes()->whereKey($id)->exists()) {
                return false;
            }

            foreach (['commission_minor', 'held_minor', 'value_minor', 'subtotal_minor'] as $field) {
                if (! in_array($attributes[$field] ?? 0, [0, '0'], true)) {
                    return false;
                }
            }

            $attributionId = $attributes['affiliate_attribution_id'] ?? null;
            if ($attributionId !== null && (! is_string($attributionId) || ! Str::isUuid($attributionId)
                || $this->attributions->evidence($attributionId, $row->affiliate->ownerType, $row->affiliate->ownerId, spl_object_id($connection))?->affiliateId !== $row->affiliate->id)) {
                return false;
            }

            $linkId = $attributes['affiliate_link_id'] ?? null;
            if ($linkId !== null && (! is_string($linkId) || ! Str::isUuid($linkId) || ! $this->links->belongsTo($linkId, $row->affiliate->id))) {
                return false;
            }

            $programId = $attributes['affiliate_program_id'] ?? null;
            if ($programId !== null && (! is_string($programId) || ! Str::isUuid($programId)
                || ! $this->programs->existsForOwner($programId, $row->affiliate->ownerType, $row->affiliate->ownerId, spl_object_id($connection), includeGlobal: true))) {
                return false;
            }

            $parentId = $attributes['parent_conversion_id'] ?? null;
            if ($parentId !== null && (! is_string($parentId) || ! Str::isUuid($parentId)
                || ! AffiliateConversion::query()->whereKey($parentId)->where('affiliate_id', $row->affiliate->id)
                    ->where('owner_type', $row->affiliate->ownerType)->where('owner_id', $row->affiliate->ownerId)->exists())) {
                return false;
            }

            $conversion = new AffiliateConversion;
            $conversion->timestamps = false;
            $conversion->setRawAttributes($attributes, true);

            if (! $conversion->saveQuietly()) {
                throw new RuntimeException('Conversion history restoration failed.');
            }

            return true;
        });
    }
}
