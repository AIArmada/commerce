<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Enrollment\Actions;

use AIArmada\AffiliateNetwork\Contracts\CommercialAgreementAuthorizer;
use AIArmada\AffiliateNetwork\Data\AgreementStatus;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferAgreement;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;
use RuntimeException;

final class AcceptOfferAgreement
{
    public function __construct(private readonly ?CommercialAgreementAuthorizer $authorizer = null) {}

    public function execute(string $agreementId, ?string $actorReference = null): AffiliateOfferAgreement
    {
        $actorReference = $actorReference === null ? null : mb_trim($actorReference);

        if ($actorReference === null || $actorReference === '' || $this->authorizer === null) {
            throw new AuthorizationException('Commercial agreement acceptance authority is not configured for an actor.');
        }

        $connection = (new AffiliateOfferAgreement)->getConnection();

        return $connection->transaction(function () use ($agreementId, $actorReference): AffiliateOfferAgreement {
            $agreement = AffiliateOfferAgreement::query()->whereKey($agreementId)->lockForUpdate()->firstOrFail();
            AffiliateOffer::query()->whereKey($agreement->offer_id)->lockForUpdate()->firstOrFail();

            if ($agreement->status !== AgreementStatus::Proposed) {
                throw new InvalidArgumentException('Only proposed commercial agreements can be accepted.');
            }

            if ($agreement->proposed_by === $actorReference) {
                throw new AuthorizationException('Commercial agreement acceptance requires the counterparty actor.');
            }

            $this->authorizer->assertCanAccept((string) $agreement->getKey(), $agreement->proposed_by, $actorReference);

            $now = CarbonImmutable::now();

            if ($agreement->ends_at !== null && $agreement->ends_at->lte($agreement->starts_at ?? $now)) {
                throw new InvalidArgumentException('Expired commercial agreements cannot be accepted.');
            }

            $prior = AffiliateOfferAgreement::query()
                ->where('offer_id', $agreement->offer_id)
                ->where('affiliate_id', $agreement->affiliate_id)
                ->where('status', AgreementStatus::Accepted)
                ->whereKeyNot($agreement->getKey())
                ->get();

            foreach ($prior as $accepted) {
                if (! $accepted->forceFill([
                    'status' => AgreementStatus::Superseded,
                    'superseded_by_id' => $agreement->getKey(),
                ])->save()) {
                    throw new RuntimeException('Prior commercial agreement supersession was cancelled.');
                }
            }

            if (! $agreement->forceFill([
                'status' => AgreementStatus::Accepted,
                'accepted_at' => $now,
                'accepted_by' => $actorReference,
            ])->save()) {
                throw new RuntimeException('Commercial agreement acceptance was cancelled.');
            }

            return $agreement->refresh();
        });
    }
}
