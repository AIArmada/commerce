<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Extensions;

use AIArmada\Affiliates\Features\Attribution\Api\ExternalReferralAuthorization;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateAccessGuard;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateLifecycleReader;
use AIArmada\Affiliates\Features\Programs\Api\TrackingProgramGuard;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\Links\Contracts\LinkGateInterface;
use AIArmada\Links\Data\LinkGateContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

if (! \interface_exists(LinkGateInterface::class)) {
    return;
}

final class AffiliateLinkGate implements LinkGateInterface
{
    public function blockedReason(LinkGateContext $link): ?string
    {
        if ($link->subjectType !== (new AffiliateLink)->getMorphClass()) {
            return null;
        }

        if ($link->subjectId === null || ! Str::isUuid($link->subjectId)) {
            return 'link_unknown';
        }

        $affiliateLink = AffiliateLink::query()->withoutGlobalScope('affiliate_owner')
            ->find($link->subjectId);

        if ($affiliateLink === null || ! $affiliateLink->trackedLink()->withoutGlobalScope(OwnerScope::class)->whereKey($link->id)->exists()) {
            return 'link_unknown';
        }

        app(AffiliateAccessGuard::class)->assertConnection(spl_object_id($affiliateLink->getConnection()));
        $affiliate = app(AffiliateLifecycleReader::class)->findById($affiliateLink->affiliate_id);

        if ($affiliate === null) {
            return 'link_unknown';
        }

        if ($affiliateLink->external_referral_parameter !== null
            && (! app()->bound(ExternalReferralAuthorization::class)
                || ! app(ExternalReferralAuthorization::class)->allows((string) $affiliateLink->getKey(), $link->id))) {
            return 'link_unknown';
        }

        if (! $affiliateLink->isEnabled() || ! $affiliate->canBeAttributed) {
            return 'affiliate_link_inactive';
        }

        if ($affiliateLink->program_id !== null
            && ! app(TrackingProgramGuard::class)->isEligibleForTracking(
                (string) $affiliateLink->affiliate_id,
                (string) $affiliateLink->program_id,
                CarbonImmutable::now(),
                (string) $affiliateLink->getKey(),
            )) {
            return 'affiliate_link_inactive';
        }

        return null;
    }
}
