<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Attribution\Queries;

use AIArmada\AffiliateNetwork\Contracts\AffiliateIdentityResolver;
use AIArmada\AffiliateNetwork\Contracts\ManagedProgramCommission;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferLink;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;

final readonly class ManagedPromotionEligibility
{
    public function __construct(private CatalogApi $catalog, private SitesApi $sites, private AffiliateIdentityResolver $identities) {}

    public function allows(string $offerId, string $affiliateId): bool
    {
        $offer = $this->catalog->findOfferUnscoped($offerId);

        if ($offer === null) {
            return false;
        }

        if ($offer->managedProgramId === null) {
            return true;
        }

        $identity = $this->identities->find($affiliateId);
        if ($identity === null || ! app()->bound(ManagedProgramCommission::class)) {
            return false;
        }

        try {
            $owner = OwnerContext::fromTypeAndIdOrFail($identity->ownerType, $identity->ownerId);
            $connection = (new AffiliateOfferLink)->getConnection();

            return OwnerContext::withOwner($owner, fn (): bool => $connection->transaction(function () use ($offer, $affiliateId, $connection): bool {
                $site = $this->sites->findByIdUnscoped($offer->siteId);
                if ($site === null || ! $site->isVerified()) {
                    return false;
                }

                app(ManagedProgramCommission::class)->assertEligible(
                    $offer->managedProgramId ?? throw new InvalidArgumentException('Managed program required.'),
                    $site->ownerType,
                    $site->ownerId,
                    $affiliateId,
                    $offer->currency,
                    CarbonImmutable::now(),
                    spl_object_id($connection),
                );

                return true;
            }));
        } catch (AuthorizationException | InvalidArgumentException | ModelNotFoundException) {
            return false;
        }
    }
}
