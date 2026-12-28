<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Actions;

use AIArmada\Affiliates\Features\Attribution\Data\OutboundShareTouchpointData;
use AIArmada\Affiliates\Features\Attribution\Data\VisitTouchpointData;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Affiliates\Features\Attribution\Queries\AttributionWriteGuard;
use RuntimeException;

final readonly class RecordAffiliateTouchpoint
{
    public function __construct(private AttributionWriteGuard $guard) {}

    public function recordOutboundShare(OutboundShareTouchpointData $data): void
    {
        $attribution = $this->guard->attribution($data->attributionId, $data->affiliateId, $data->affiliateCode, $data->linkId);
        $touchpoint = new AffiliateTouchpoint([
            'affiliate_attribution_id' => $data->attributionId,
            'affiliate_id' => $data->affiliateId,
            'affiliate_code' => $data->affiliateCode,
            'ip_address' => $data->ipAddressHash,
            'user_agent' => null,
            'touchpoint_type' => 'outbound_share',
            'affiliate_link_id' => $data->linkId,
            'subject_type' => $data->subjectType,
            'subject_key' => $data->subjectKey,
            'subject_id' => $data->subjectId,
            'subject_instance' => $data->subjectInstance,
            'subject_title_snapshot' => $data->subjectTitleSnapshot,
            'visitor_key' => $data->visitorKey,
            'channel' => $data->channel,
            'origin' => $data->origin,
            'referrer_url' => null,
            'touched_at' => now()->utc(),
        ]);
        $touchpoint->owner_type = $attribution->owner_type;
        $touchpoint->owner_id = $attribution->owner_id;
        if (! $touchpoint->save()) {
            throw new RuntimeException('Touchpoint persistence was vetoed.');
        }
    }

    public function recordVisit(VisitTouchpointData $data): void
    {
        $attribution = $this->guard->attribution($data->attributionId, $data->affiliateId, $data->affiliateCode, $data->linkId);
        $touchpoint = new AffiliateTouchpoint([
            'affiliate_attribution_id' => $data->attributionId,
            'affiliate_id' => $data->affiliateId,
            'affiliate_code' => $data->affiliateCode,
            'source' => $data->source,
            'medium' => $data->medium,
            'campaign' => $data->campaign,
            'term' => $data->term,
            'content' => $data->content,
            'ip_address' => $data->ipAddressHash,
            'user_agent' => $data->userAgent,
            'fingerprint' => $data->fingerprint,
            'touchpoint_type' => 'visit',
            'metadata' => ['visit_kind' => $data->visitKind],
            'affiliate_link_id' => $data->linkId,
            'visitor_key' => $data->visitorKey,
            'channel' => $data->channel,
            'origin' => $data->origin,
            'url' => $data->url,
            'referrer_url' => null,
            'subject_type' => $data->subjectType,
            'subject_key' => $data->subjectKey,
            'subject_id' => $data->subjectId,
            'touched_at' => $data->touchedAt,
        ]);
        $touchpoint->owner_type = $attribution->owner_type;
        $touchpoint->owner_id = $attribution->owner_id;
        if (! $touchpoint->save()) {
            throw new RuntimeException('Touchpoint persistence was vetoed.');
        }
    }
}
