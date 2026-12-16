<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers\Affiliates;

use AIArmada\AffiliateNetwork\Contracts\CatalogReader;
use AIArmada\AffiliateNetwork\Data\CatalogProgramPage;
use AIArmada\AffiliateNetwork\Data\CatalogSubjectPage;
use AIArmada\AffiliateNetwork\Data\SiteCatalogEndpoint;
use AIArmada\AffiliateNetwork\Exceptions\OfferNotFoundException;
use AIArmada\Affiliates\Features\Programs\Api\MerchantCatalog;
use AIArmada\CommerceSupport\Support\OwnerContext;

final class AffiliatesCatalogDriver implements CatalogReader
{
    public function __construct(
        private readonly MerchantCatalog $catalog,
    ) {}

    public function snapshotPage(SiteCatalogEndpoint $site, string $programId, ?string $cursor = null, int $limit = 100): CatalogSubjectPage
    {
        $snapshot = OwnerContext::withOwner(
            OwnerContext::fromTypeAndId($site->ownerType, $site->ownerId),
            fn (): ?\AIArmada\Affiliates\Features\Programs\Api\ProgramSnapshot => $this->catalog->snapshotById($programId),
        );

        if ($snapshot === null) {
            throw new OfferNotFoundException('Program not found for catalog snapshot.');
        }

        $payload = $snapshot->payload;
        $subjects = is_array($payload['subjects'] ?? null) ? array_values($payload['subjects']) : [];
        $offset = $this->offset($cursor);
        $page = array_slice($subjects, $offset, max(1, $limit));
        $nextOffset = $offset + count($page);
        $maxSubjects = max(1, (int) config('affiliates.catalog.max_subjects', 500));
        $truncated = count($subjects) >= $maxSubjects && $nextOffset >= count($subjects);
        $nextCursor = ! $truncated && $nextOffset < count($subjects) ? (string) $nextOffset : null;
        $payload['subjects'] = $page;

        return new CatalogSubjectPage($payload, $nextCursor, $truncated);
    }

    public function programIdsPage(SiteCatalogEndpoint $site, ?string $cursor = null, int $limit = 100): CatalogProgramPage
    {
        $programs = OwnerContext::withOwner(
            OwnerContext::fromTypeAndId($site->ownerType, $site->ownerId),
            fn (): array => $this->catalog->availablePrograms(),
        );

        $ids = array_values(array_map(
            static fn (array $program): string => (string) $program['program_id'],
            array_filter($programs, static fn (array $program): bool => is_string($program['program_id'] ?? null) && $program['program_id'] !== ''),
        ));
        sort($ids, SORT_STRING);
        $offset = $this->offset($cursor);
        $page = array_slice($ids, $offset, max(1, $limit));
        $nextOffset = $offset + count($page);

        return new CatalogProgramPage(
            $page,
            $nextOffset < count($ids) ? (string) $nextOffset : null,
        );
    }

    private function offset(?string $cursor): int
    {
        if ($cursor === null || $cursor === '') {
            return 0;
        }

        if (! ctype_digit($cursor)) {
            throw new OfferNotFoundException('Invalid catalog cursor.');
        }

        return (int) $cursor;
    }
}
