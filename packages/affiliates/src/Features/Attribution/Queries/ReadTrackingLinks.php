<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Queries;

use AIArmada\Affiliates\Features\Attribution\Api\ProgramLinkVolume;
use AIArmada\Affiliates\Features\Attribution\Api\TrackingLinkReader;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Conversions\Api\LinkConversionReader;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateMetadataSelectionReader;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScope;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use LogicException;

final readonly class ReadTrackingLinks implements TrackingLinkReader
{
    public function __construct(private LinkConversionReader $conversions) {}

    /** @param  list<array<string, mixed>>  $selections */
    public function findByGlobalToken(string $token, array $selections): ?AffiliateLink
    {
        $link = new AffiliateLink;
        $ids = app(AffiliateMetadataSelectionReader::class)->globalMatchingIdsQuery($selections, spl_object_id($link->getConnection()));

        return $token === '' ? null : AffiliateLink::query()->withoutGlobalScope('affiliate_owner')
            ->where('custom_slug', $token)
            ->whereIn('affiliate_id', $ids)
            ->first();
    }

    /** @param  list<array<string, mixed>>  $selections */
    public function findByGlobalId(string $id, array $selections): ?AffiliateLink
    {
        $link = new AffiliateLink;
        $ids = app(AffiliateMetadataSelectionReader::class)->globalMatchingIdsQuery($selections, spl_object_id($link->getConnection()));

        return Str::isUuid($id) ? AffiliateLink::query()->withoutGlobalScope('affiliate_owner')
            ->whereKey($id)
            ->whereIn('affiliate_id', $ids)
            ->first() : null;
    }

    public function tokenExistsGlobally(string $token): bool
    {
        if (! OwnerContext::isExplicitGlobal()) {
            throw new AuthorizationException('Cross-owner token collision checks require explicit global context.');
        }

        return $token !== '' && AffiliateLink::query()->withoutGlobalScope('affiliate_owner')
            ->where('custom_slug', $token)->exists();
    }

    public function hasRecords(string $affiliateId): bool
    {
        return Str::isUuid($affiliateId) && AffiliateLink::query()->where('affiliate_id', $affiliateId)->exists();
    }

    public function belongsTo(string $linkId, string $affiliateId): bool
    {
        return Str::isUuid($linkId) && Str::isUuid($affiliateId)
            && AffiliateLink::query()->where('affiliate_id', $affiliateId)->whereKey($linkId)->exists();
    }

    public function lockExternalReferral(string $linkId, string $affiliateId, string $programId, int $connectionIdentity, ?string $grantId = null): bool
    {
        if (spl_object_id((new AffiliateLink)->getConnection()) !== $connectionIdentity || (new AffiliateLink)->getConnection()->transactionLevel() === 0) {
            throw new LogicException('External referral posting requires a shared database connection.');
        }

        if (! Str::isUuid($linkId) || ! Str::isUuid($affiliateId) || ! Str::isUuid($programId)) {
            return false;
        }

        return AffiliateLink::query()->whereKey($linkId)
            ->where('affiliate_id', $affiliateId)->where('program_id', $programId)
            ->where('participation_grant_id', $grantId)->whereNotNull('external_referral_parameter')->lockForUpdate()->first() !== null;
    }

    public function isActiveExternalReferral(string $linkId, string $affiliateId, string $publicLinkId, string $programId, ?string $grantId): bool
    {
        if (! Str::isUuid($linkId) || ! Str::isUuid($affiliateId) || ! Str::isUuid($publicLinkId) || ! Str::isUuid($programId)) {
            return false;
        }

        $link = AffiliateLink::query()->withoutGlobalScope('affiliate_owner')
            ->whereKey($linkId)->where('affiliate_id', $affiliateId)
            ->where('program_id', $programId)->where('participation_grant_id', $grantId)
            ->whereNotNull('external_referral_parameter')->whereNull('deactivated_at')->first();

        if ($link === null) {
            return false;
        }

        $tracked = $link->trackedLink()->withoutGlobalScope(OwnerScope::class)->whereKey($publicLinkId)->first();

        return $tracked !== null && ! $tracked->isExpired();
    }

    public function latestForDestination(string $affiliateId, string $destination): ?string
    {
        if (! Str::isUuid($affiliateId)) {
            return null;
        }

        $value = AffiliateLink::query()->where('affiliate_id', $affiliateId)
            ->where('destination_url', $destination)->whereNull('deactivated_at')
            ->latest()->orderByDesc('id')->value('tracking_url');

        return is_string($value) ? $value : null;
    }

    public function programVolume(string $affiliateId, string $programId, string $fallbackCurrency, ?DateTimeImmutable $since = null, bool $approvedOnly = false, ?DateTimeImmutable $until = null): ProgramLinkVolume
    {
        if (! Str::isUuid($affiliateId) || ! Str::isUuid($programId)) {
            return new ProgramLinkVolume(0, []);
        }

        $connection = (new AffiliateLink)->getConnection();

        if ($connection !== (new AffiliateAttribution)->getConnection()) {
            throw new LogicException('Program link volume requires a shared database connection.');
        }

        return $this->conversions->programVolume($affiliateId, $programId, $fallbackCurrency, spl_object_id($connection), $since, $approvedOnly, $until);
    }
}
