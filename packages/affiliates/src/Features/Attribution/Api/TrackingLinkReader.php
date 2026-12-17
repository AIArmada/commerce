<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

use DateTimeImmutable;

interface TrackingLinkReader
{
    public function hasRecords(string $affiliateId): bool;

    public function belongsTo(string $linkId, string $affiliateId): bool;

    public function lockExternalReferral(string $linkId, string $affiliateId, string $programId, int $connectionIdentity, ?string $grantId = null): bool;

    public function programReference(string $linkId): ?TrackingLinkProgramRecord;

    public function lockProgramReference(string $linkId, int $connectionIdentity): ?TrackingLinkProgramRecord;

    public function isActiveExternalReferral(string $linkId, string $affiliateId, string $publicLinkId, string $programId, ?string $grantId): bool;

    public function latestForDestination(string $affiliateId, string $destination): ?string;

    public function programVolume(string $affiliateId, string $programId, string $fallbackCurrency, ?DateTimeImmutable $since = null, bool $approvedOnly = false, ?DateTimeImmutable $until = null): ProgramLinkVolume;
}
