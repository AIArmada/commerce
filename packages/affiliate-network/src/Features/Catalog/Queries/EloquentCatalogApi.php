<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Catalog\Queries;

use AIArmada\AffiliateNetwork\Data\OfferPerformanceMetrics;
use AIArmada\AffiliateNetwork\Data\OfferStatus;
use AIArmada\AffiliateNetwork\Data\RestrictionContext;
use AIArmada\AffiliateNetwork\Features\Catalog\Actions\ArchiveOffer;
use AIArmada\AffiliateNetwork\Features\Catalog\Actions\CreateCategory;
use AIArmada\AffiliateNetwork\Features\Catalog\Actions\CreateCreative;
use AIArmada\AffiliateNetwork\Features\Catalog\Actions\CreateOffer;
use AIArmada\AffiliateNetwork\Features\Catalog\Actions\DeleteCreative;
use AIArmada\AffiliateNetwork\Features\Catalog\Actions\DeleteOffer;
use AIArmada\AffiliateNetwork\Features\Catalog\Actions\PublishOffer;
use AIArmada\AffiliateNetwork\Features\Catalog\Actions\SyncSiteOffers;
use AIArmada\AffiliateNetwork\Features\Catalog\Actions\UpdateCategory;
use AIArmada\AffiliateNetwork\Features\Catalog\Actions\UpdateCreative;
use AIArmada\AffiliateNetwork\Features\Catalog\Actions\UpdateOffer;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CategoryRecord;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CreativeRecord;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\OfferRecord;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOfferCategory;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOfferCreative;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\AffiliateNetwork\Platform\ScopesByBelongsToOwner;
use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use LogicException;

final class EloquentCatalogApi implements CatalogApi
{
    public function __construct(
        private readonly ResolvePublicOfferQuery $publicOffers,
        private readonly EvaluateOfferRestrictions $restrictions,
        private readonly EvaluateActivePromotion $promotions,
        private readonly SitesApi $sites,
        private readonly CreateCategory $createCategory,
        private readonly UpdateCategory $updateCategory,
        private readonly CreateOffer $createOffer,
        private readonly UpdateOffer $updateOffer,
        private readonly PublishOffer $publishOffer,
        private readonly ArchiveOffer $archiveOffer,
        private readonly CreateCreative $createCreative,
        private readonly UpdateCreative $updateCreative,
        private readonly DeleteCreative $deleteCreative,
        private readonly SyncSiteOffers $syncSiteOffers,
    ) {}

    public function findOfferUnscoped(string $offerId): ?OfferRecord
    {
        return AffiliateOffer::query()
            ->withoutGlobalScopes()
            ->whereKey($offerId)
            ->first()
            ?->toRecord();
    }

    public function offerNamesUnscoped(array $offerIds): array
    {
        return AffiliateOffer::query()
            ->withoutGlobalScopes()
            ->whereKey($offerIds)
            ->pluck('name', 'id')
            ->all();
    }

    public function lockOfferUnscoped(string $offerId, int $connectionId): ?OfferRecord
    {
        $query = AffiliateOffer::query()->withoutGlobalScopes();
        $connection = $query->getConnection();

        if (spl_object_id($connection) !== $connectionId || $connection->transactionLevel() === 0) {
            throw new LogicException('Offer locking requires the conversion transaction connection.');
        }

        return $query->whereKey($offerId)->lockForUpdate()->first()?->toRecord();
    }

    public function findCreativeUnscoped(string $creativeId): ?CreativeRecord
    {
        return AffiliateOfferCreative::query()
            ->withoutGlobalScopes()
            ->with('media')
            ->whereKey($creativeId)
            ->first()
            ?->toRecord();
    }

    public function findPublicOffer(string $offerId): ?OfferRecord
    {
        return $this->publicOffers->find($offerId)?->toRecord();
    }

    public function wasOfferActiveAt(string $offerId, CarbonImmutable $at): bool
    {
        $offer = AffiliateOffer::query()
            ->withoutGlobalScopes()
            ->whereKey($offerId)
            ->first();

        return $offer instanceof AffiliateOffer && $offer->wasActiveAt($at);
    }

    public function evaluateRestrictions(OfferRecord $offer, RestrictionContext $context): ?string
    {
        return $this->restrictions->evaluate($offer, $context);
    }

    public function evaluateActivePromotion(OfferRecord $offer, CarbonImmutable $at): ?array
    {
        return $this->promotions->evaluate($offer, $at);
    }

    public function deleteOffersForSite(string $siteId): void
    {
        $offers = AffiliateOffer::query()
            ->withoutGlobalScopes()
            ->where('site_id', $siteId)
            ->lazyById(500);

        foreach ($offers as $offer) {
            app(DeleteOffer::class)->execute($offer);
        }
    }

    public function fallbackUrlForOffer(string $offerId): ?string
    {
        $offer = AffiliateOffer::query()
            ->withoutGlobalScopes()
            ->whereKey($offerId)
            ->first();

        if (! $offer instanceof AffiliateOffer) {
            return null;
        }

        /** @var AffiliateOffer $offer */
        $fallbackUrl = $offer->getAttribute('fallback_url');

        if (is_string($fallbackUrl) && $fallbackUrl !== '') {
            return $fallbackUrl;
        }

        $fallbackOfferId = $offer->getAttribute('fallback_offer_id');

        if (is_string($fallbackOfferId) && $fallbackOfferId !== '') {
            $fallback = AffiliateOffer::query()
                ->withoutGlobalScopes()
                ->whereKey($fallbackOfferId)
                ->first();

            if ($fallback instanceof AffiliateOffer
                && $fallback->isActive()
                && $this->sites->isVerified((string) $fallback->site_id)) {
                $landing = $fallback->getAttribute('landing_url');

                if (is_string($landing) && $landing !== '') {
                    return $landing;
                }
            }
        }

        $default = config('affiliate-network.links.default_fallback_url');

        return is_string($default) && $default !== '' ? $default : null;
    }

    public function countPublishedOffersUnscoped(): int
    {
        return AffiliateOffer::withoutGlobalScope(ScopesByBelongsToOwner::class)->where('status', OfferStatus::Published)->count();
    }

    public function offerModelClass(): string
    {
        return AffiliateOffer::class;
    }

    public function categoryModelClass(): string
    {
        return AffiliateOfferCategory::class;
    }

    public function creativeModelClass(): string
    {
        return AffiliateOfferCreative::class;
    }

    public function countPublishedOffers(): int
    {
        return AffiliateOffer::query()->where('status', OfferStatus::Published)->count();
    }

    public function createCategory(array $data): CategoryRecord
    {
        return $this->createCategory->execute($data)->toRecord();
    }

    public function updateCategory(string $categoryId, array $data): CategoryRecord
    {
        return $this->updateCategory->execute($this->category($categoryId), $data)->toRecord();
    }

    public function assertCategoryExistsUnscoped(string $categoryId): void
    {
        OwnerContext::withOwner(null, static function () use ($categoryId): void {
            AffiliateOfferCategory::query()
                ->withoutOwnerScope()
                ->whereKey($categoryId)
                ->firstOrFail();
        });
    }

    public function categoryParentIdUnscoped(string $categoryId): ?string
    {
        $parentId = OwnerContext::withOwner(null, static fn (): mixed => AffiliateOfferCategory::query()
            ->withoutOwnerScope()
            ->whereKey($categoryId)
            ->value('parent_id'));

        return is_string($parentId) ? $parentId : null;
    }

    public function createOffer(string $siteId, array $data): OfferRecord
    {
        $site = $this->sites->findByIdUnscoped($siteId);

        if ($site === null) {
            throw (new ModelNotFoundException)->setModel(ModelClassGuard::assertModelClass($this->sites->siteModelClass()), [$siteId]);
        }

        $owner = OwnerContext::fromTypeAndIdOrFail($site->ownerType, $site->ownerId);

        return OwnerContext::withOwner($owner, fn (): OfferRecord => $this->createOffer->execute($site, $data)->toRecord());
    }

    public function updateOffer(string $offerId, array $data): OfferRecord
    {
        $offer = AffiliateOffer::query()
            ->withoutGlobalScopes()
            ->whereKey($offerId)
            ->firstOrFail();
        $site = $this->sites->findByIdUnscoped((string) $offer->site_id);
        $owner = $site === null
            ? null
            : OwnerContext::fromTypeAndId($site->ownerType, $site->ownerId);

        return OwnerContext::withOwner($owner, fn (): OfferRecord => $this->updateOffer->execute($offer, $data)->toRecord());
    }

    public function publishOffer(string $offerId): OfferRecord
    {
        return $this->publishOffer->execute($this->offer($offerId))->toRecord();
    }

    public function archiveOffer(string $offerId): OfferRecord
    {
        return $this->archiveOffer->execute($this->offer($offerId))->toRecord();
    }

    public function createCreative(string $offerId, array $data): CreativeRecord
    {
        return $this->createCreative->execute($this->offer($offerId), $data)->toRecord();
    }

    public function updateCreative(string $offerId, string $creativeId, array $data): CreativeRecord
    {
        $creative = $this->offer($offerId)->creatives()->whereKey($creativeId)->firstOrFail();

        return $this->updateCreative->execute($creative, $data)->toRecord();
    }

    public function deleteCreative(string $offerId, string $creativeId): bool
    {
        $creative = $this->offer($offerId)->creatives()->whereKey($creativeId)->firstOrFail();

        return $this->deleteCreative->execute($creative);
    }

    public function creativeAssetUrl(string $creativeId): ?string
    {
        $creative = AffiliateOfferCreative::query()
            ->withoutGlobalScope(ScopesByBelongsToOwner::class)
            ->with('media')
            ->whereKey($creativeId)
            ->first();

        return $creative?->getAssetUrl();
    }

    public function syncSiteOffers(string $siteId): array
    {
        $site = $this->sites->findByIdUnscoped($siteId);

        if ($site === null) {
            throw (new ModelNotFoundException)->setModel(ModelClassGuard::assertModelClass($this->sites->siteModelClass()), [$siteId]);
        }

        $result = $this->syncSiteOffers->execute($site);

        return [
            'programs' => (int) ($result['programs'] ?? 0),
            'created' => (int) ($result['created'] ?? 0),
            'updated' => (int) ($result['updated'] ?? 0),
            'skipped' => (int) ($result['skipped'] ?? 0),
            'locked' => (int) ($result['locked'] ?? 0),
            'failed' => (int) ($result['failed'] ?? 0),
        ];
    }

    public function offerMetrics(string $offerId): OfferPerformanceMetrics
    {
        $offer = $this->findOfferUnscoped($offerId);

        if ($offer === null) {
            throw (new ModelNotFoundException)->setModel(AffiliateOffer::class, [$offerId]);
        }

        return app(OfferMetricsQuery::class)->forOffer($offer);
    }

    public function offerMetricsBatch(array $offerIds): array
    {
        if ($offerIds === []) {
            return [];
        }

        $offers = AffiliateOffer::withoutGlobalScope(ScopesByBelongsToOwner::class)
            ->whereKey($offerIds)
            ->get()
            ->map(static fn (AffiliateOffer $offer): OfferRecord => $offer->toRecord())
            ->all();

        return app(OfferMetricsQuery::class)->batch(array_values($offers));
    }

    public function publishedOfferOptions(?string $excludeOfferId = null): array
    {
        $options = [];

        $offers = AffiliateOffer::withoutGlobalScope(ScopesByBelongsToOwner::class)
            ->where('status', OfferStatus::Published)
            ->when($excludeOfferId !== null, fn (Builder $query): Builder => $query->whereKeyNot($excludeOfferId))
            ->orderBy('name')
            ->get(['id', 'name']);

        foreach ($offers as $offer) {
            $options[(string) $offer->getKey()] = (string) $offer->name;
        }

        return $options;
    }

    public function offerNameOptions(string $search, int $limit = 50): array
    {
        $options = [];

        $query = AffiliateOffer::withoutGlobalScope(ScopesByBelongsToOwner::class);
        LikeSearch::whereLike($query, 'name', LikeSearch::contains($search));

        $offers = $query->orderBy('name')->limit(max(1, $limit))->get(['id', 'name']);

        foreach ($offers as $offer) {
            $options[(string) $offer->getKey()] = (string) $offer->name;
        }

        return $options;
    }

    public function topPublishedOfferIdsByClicks(int $limit = 10): array
    {
        return OwnerContext::withOwner(null, static fn (): array => AffiliateOffer::withoutGlobalScope(ScopesByBelongsToOwner::class)
            ->where('status', OfferStatus::Published)
            ->withSum(['links' => static fn (Builder $query): Builder => $query->withoutGlobalScope(ScopesByBelongsToOwner::class)], 'clicks')
            ->orderByDesc('links_sum_clicks')
            ->limit(max(1, $limit))
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    private function offer(string $offerId): AffiliateOffer
    {
        return AffiliateOffer::query()->findOrFail($offerId);
    }

    private function category(string $categoryId): AffiliateOfferCategory
    {
        return AffiliateOfferCategory::query()->findOrFail($categoryId);
    }
}
