<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Actions;

use AIArmada\Affiliates\Features\Attribution\Data\CreateOutboundShareAttributionData;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Queries\AttributionWriteGuard;
use RuntimeException;

final readonly class CreateOutboundAttribution
{
    public function __construct(private AttributionWriteGuard $guard) {}

    public function handle(CreateOutboundShareAttributionData $data): AffiliateAttribution
    {
        $profile = $this->guard->affiliate($data->affiliateId, $data->affiliateCode, $data->affiliateLinkId);
        $attribution = AffiliateAttribution::forOwner()->firstOrNew(
            [
                'affiliate_id' => $data->affiliateId,
                'cookie_value' => null,
                'attribution_type' => 'outbound_share',
                'subject_type' => $data->subjectType,
                'subject_key' => $data->lookupSubjectKey,
                'subject_id' => $data->subjectId,
                'subject_instance' => $data->subjectInstance,
            ],
            [
                'affiliate_code' => $data->affiliateCode,
                'user_id' => $data->userId,
                'affiliate_link_id' => $data->affiliateLinkId,
                'subject_type' => $data->subjectType,
                'subject_id' => $data->subjectId,
                'subject_instance' => $data->subjectInstance,
                'subject_key' => $data->subjectKey,
                'origin' => $data->origin,
                'subject_title_snapshot' => $data->subjectTitleSnapshot,
                'attribution_type' => 'outbound_share',
                'channel' => $data->channel,
                'sharer_user_id' => $data->userId,
                'first_seen_at' => now(),
                'last_seen_at' => now(),
            ],
        );

        if (! $attribution->exists) {
            $attribution->owner_type = $profile->reference->ownerType;
            $attribution->owner_id = $profile->reference->ownerId;
            if (! $attribution->save()) {
                throw new RuntimeException('Attribution persistence was vetoed.');
            }
        }

        return $attribution;
    }
}
