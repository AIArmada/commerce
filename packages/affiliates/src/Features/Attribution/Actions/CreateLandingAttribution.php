<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Actions;

use AIArmada\Affiliates\Features\Attribution\Data\CreateLandingAttributionData;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Queries\AttributionWriteGuard;
use Illuminate\Auth\Access\AuthorizationException;
use RuntimeException;

final readonly class CreateLandingAttribution
{
    public function __construct(private AttributionWriteGuard $guard) {}

    public function handle(CreateLandingAttributionData $data, int $ttlDays): AffiliateAttribution
    {
        $profile = $this->guard->affiliate($data->affiliateId, $data->affiliateCode, $data->affiliateLinkId);
        if ($profile->reference->ownerType !== $data->ownerType || $profile->reference->ownerId !== $data->ownerId) {
            throw new AuthorizationException('Attribution owner does not match the affiliate.');
        }

        $acceptedAt = now()->toImmutable()->startOfSecond();
        $attribution = new AffiliateAttribution([
            'affiliate_id' => $data->affiliateId,
            'affiliate_code' => $data->affiliateCode,
            'subject_type' => $data->subjectType,
            'subject_key' => $data->subjectKey,
            'subject_id' => $data->subjectId,
            'subject_instance' => 'default',
            'subject_title_snapshot' => $data->subjectTitleSnapshot,
            'cookie_value' => $data->cookieValue,
            'landing_url' => $data->landingUrl,
            'referrer_url' => null,
            'user_agent' => null,
            'ip_address' => $data->ipAddressHash,
            'user_id' => null,
            'first_seen_at' => $acceptedAt,
            'last_seen_at' => $acceptedAt,
            'last_cookie_seen_at' => $acceptedAt,
            'expires_at' => $ttlDays > 0 ? $acceptedAt->addDays($ttlDays) : null,
            'affiliate_link_id' => $data->affiliateLinkId,
            'attribution_type' => 'landing',
            'visitor_key' => $data->visitorKey,
            'channel' => $data->channel,
            'origin' => $data->origin,
            'sharer_user_id' => $data->sharerUserId,
            'metadata' => $data->campaignMetadata,
        ]);

        $attribution->owner_type = $data->ownerType;
        $attribution->owner_id = $data->ownerId;
        if (! $attribution->save()) {
            throw new RuntimeException('Persistence was vetoed.');
        }

        return $attribution;
    }
}
