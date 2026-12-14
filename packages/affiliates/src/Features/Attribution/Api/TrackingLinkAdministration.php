<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

interface TrackingLinkAdministration
{
    /** @param array<string, mixed> $attributes */
    public function create(string $affiliateId, string $destinationUrl, array $attributes = []): TrackingLinkData;

    /** @param array<string, mixed> $attributes */
    public function update(string $linkId, array $attributes): TrackingLinkData;

    /** @param array<string, mixed> $attributes */
    public function createForExternalReferral(string $affiliateId, string $destinationUrl, string $verifiedHost, string $parameter, array $attributes = [], ?string $grantId = null): TrackingLinkData;

    public function delete(string $linkId): bool;

    /** @param list<string> $retainedLinkIds */
    public function deleteForAffiliate(string $affiliateId, bool $preservePublicLinks = false, array $retainedLinkIds = []): void;

    public function setEnabled(string $linkId, bool $enabled): void;

    public function synchronizeClicks(string $linkId, string $publicLinkId, string $clickId): void;

    public function recordConversion(string $linkId): void;
}
