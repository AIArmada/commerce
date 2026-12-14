<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Contracts;

interface ManagedPromotionLinks
{
    /**
     * @param  array<string, mixed>  $attributes
     * @return array{trackingLinkId: string, publicLinkId: string}
     */
    public function create(string $affiliateId, string $programId, string $destination, string $verifiedHost, string $parameter, array $attributes, int $connectionIdentity): array;

    public function isActive(string $trackingLinkId, string $affiliateId, string $publicLinkId): bool;

    public function delete(string $trackingLinkId): bool;
}
