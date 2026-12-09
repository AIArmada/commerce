<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Catalog\Api;

use AIArmada\AffiliateNetwork\Data\OfferPerformanceMetrics;
use AIArmada\AffiliateNetwork\Data\RestrictionContext;
use Carbon\CarbonImmutable;

interface CatalogApi
{
    public function findOfferUnscoped(string $offerId): ?OfferRecord;

    /**
     * @param  list<string>  $offerIds
     * @return array<string, string>
     */
    public function offerNamesUnscoped(array $offerIds): array;

    public function lockOfferUnscoped(string $offerId, int $connectionId): ?OfferRecord;

    public function findCreativeUnscoped(string $creativeId): ?CreativeRecord;

    public function findPublicOffer(string $offerId): ?OfferRecord;

    public function wasOfferActiveAt(string $offerId, CarbonImmutable $at): bool;

    public function evaluateRestrictions(OfferRecord $offer, RestrictionContext $context): ?string;

    /**
     * @return array<string, mixed>|null
     */
    public function evaluateActivePromotion(OfferRecord $offer, CarbonImmutable $at): ?array;

    public function deleteOffersForSite(string $siteId): void;

    public function fallbackUrlForOffer(string $offerId): ?string;

    public function countPublishedOffersUnscoped(): int;

    public function offerModelClass(): string;

    public function categoryModelClass(): string;

    public function creativeModelClass(): string;

    public function countPublishedOffers(): int;

    /** @param array<string, mixed> $data */
    public function createCategory(array $data): CategoryRecord;

    /** @param array<string, mixed> $data */
    public function updateCategory(string $categoryId, array $data): CategoryRecord;

    public function assertCategoryExistsUnscoped(string $categoryId): void;

    public function categoryParentIdUnscoped(string $categoryId): ?string;

    /** @param array<string, mixed> $data */
    public function createOffer(string $siteId, array $data): OfferRecord;

    /** @param array<string, mixed> $data */
    public function updateOffer(string $offerId, array $data): OfferRecord;

    public function publishOffer(string $offerId): OfferRecord;

    public function archiveOffer(string $offerId): OfferRecord;

    /** @param array<string, mixed> $data */
    public function createCreative(string $offerId, array $data): CreativeRecord;

    /** @param array<string, mixed> $data */
    public function updateCreative(string $offerId, string $creativeId, array $data): CreativeRecord;

    public function deleteCreative(string $offerId, string $creativeId): bool;

    public function creativeAssetUrl(string $creativeId): ?string;

    /**
     * @return array{programs: int, created: int, updated: int, skipped: int, locked: int, failed: int}
     */
    public function syncSiteOffers(string $siteId): array;

    public function offerMetrics(string $offerId): OfferPerformanceMetrics;

    /**
     * @param  list<string>  $offerIds
     * @return array<string, OfferPerformanceMetrics>
     */
    public function offerMetricsBatch(array $offerIds): array;

    /**
     * @return array<string, string>
     */
    public function publishedOfferOptions(?string $excludeOfferId = null): array;

    /**
     * @return array<string, string>
     */
    public function offerNameOptions(string $search, int $limit = 50): array;

    /**
     * @return list<string>
     */
    public function topPublishedOfferIdsByClicks(int $limit = 10): array;
}
