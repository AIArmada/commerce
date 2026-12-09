<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers\Affiliates;

use AIArmada\AffiliateNetwork\Contracts\CatalogReader;
use AIArmada\AffiliateNetwork\Contracts\MerchantProgramCatalog;
use AIArmada\AffiliateNetwork\Data\SiteCatalogEndpoint;
use AIArmada\AffiliateNetwork\Exceptions\OfferNotFoundException;
use AIArmada\CommerceSupport\Support\OwnerContext;

final class AffiliatesCatalogDriver implements CatalogReader
{
    public function __construct(
        private readonly MerchantProgramCatalog $catalog,
    ) {}

    public function snapshot(SiteCatalogEndpoint $site, string $programId): array
    {
        $payload = OwnerContext::withOwner(
            OwnerContext::fromTypeAndId($site->ownerType, $site->ownerId),
            fn (): ?array => $this->catalog->snapshotPayload($programId),
        );

        if ($payload === null) {
            throw new OfferNotFoundException('Program not found for catalog snapshot.');
        }

        return $payload;
    }

    public function programIds(SiteCatalogEndpoint $site): array
    {
        $maxPrograms = max(1, (int) config('affiliate-network.sync.max_programs', 100));

        return OwnerContext::withOwner(
            OwnerContext::fromTypeAndId($site->ownerType, $site->ownerId),
            fn (): array => $this->catalog->mirrorableProgramIds($maxPrograms),
        );
    }
}
