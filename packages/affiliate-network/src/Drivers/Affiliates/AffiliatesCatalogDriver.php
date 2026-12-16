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
        $owner = OwnerContext::fromTypeAndId($site->ownerType, $site->ownerId);

        if (is_callable([$this->catalog, 'subjectsPage'])) {
            $snapshot = OwnerContext::withOwner($owner, fn (): ?\AIArmada\Affiliates\Features\Programs\Api\ProgramSnapshot => $this->catalog->snapshotById($programId));

            if ($snapshot === null) {
                throw new OfferNotFoundException('Program not found for catalog snapshot.');
            }

            $envelope = OwnerContext::withOwner($owner, fn (): mixed => call_user_func([$this->catalog, 'subjectsPage'], $programId, $cursor, max(1, $limit)));

            if (! is_array($envelope) || ! isset($envelope['data']) || ! is_array($envelope['data']) || ! array_is_list($envelope['data'])) {
                throw new OfferNotFoundException('Invalid paged Affiliates subjects payload.');
            }

            $next = $envelope['next_cursor'] ?? null;

            if ($next !== null && (! is_string($next) || $next === '')) {
                throw new OfferNotFoundException('Invalid Affiliates subjects continuation cursor.');
            }

            $hasMore = ($envelope['has_more'] ?? false) === true;
            $complete = ($envelope['complete'] ?? false) === true;

            if ($hasMore && $next === null) {
                throw new OfferNotFoundException('Affiliates subjects payload indicates more records without a cursor.');
            }

            if ($complete && $next !== null) {
                throw new OfferNotFoundException('Affiliates subjects payload is complete but has a continuation cursor.');
            }

            $payload = $snapshot->payload;
            $revision = is_string($envelope['revision'] ?? null) ? $envelope['revision'] : null;
            $snapshotRevision = is_string($payload['revision'] ?? null) ? $payload['revision'] : null;

            if ($revision !== null && $snapshotRevision !== null && $revision !== $snapshotRevision) {
                throw new OfferNotFoundException('Affiliates subjects revision does not match the program snapshot.');
            }

            if ($revision !== null) {
                $payload['revision'] = $revision;
            }

            $payload['subjects'] = $envelope['data'];

            return new CatalogSubjectPage($payload, $next, ! $complete && $next === null);
        }

        $snapshot = OwnerContext::withOwner($owner, fn (): ?\AIArmada\Affiliates\Features\Programs\Api\ProgramSnapshot => $this->catalog->snapshotById($programId));

        if ($snapshot === null) {
            throw new OfferNotFoundException('Program not found for catalog snapshot.');
        }

        $payload = $snapshot->payload;
        $subjects = is_array($payload['subjects'] ?? null) ? array_values($payload['subjects']) : [];
        $offset = $this->offset($cursor);
        $page = array_slice($subjects, $offset, max(1, $limit));
        $nextOffset = $offset + count($page);
        $maxSubjects = max(1, (int) config('affiliates.catalog.max_subjects', 500));
        $truncated = count($subjects) >= $maxSubjects || ($payload['subjects_complete'] ?? true) === false;
        $nextCursor = ! $truncated && $nextOffset < count($subjects) ? (string) $nextOffset : null;
        $payload['subjects'] = $page;

        return new CatalogSubjectPage($payload, $nextCursor, $truncated);
    }

    public function programIdsPage(SiteCatalogEndpoint $site, ?string $cursor = null, int $limit = 100): CatalogProgramPage
    {
        $owner = OwnerContext::fromTypeAndId($site->ownerType, $site->ownerId);

        if (is_callable([$this->catalog, 'availableProgramsPage'])) {
            $envelope = OwnerContext::withOwner($owner, fn (): mixed => call_user_func([$this->catalog, 'availableProgramsPage'], $cursor, max(1, $limit)));

            if (! is_array($envelope) || ! isset($envelope['data']) || ! is_array($envelope['data']) || ! array_is_list($envelope['data'])) {
                throw new OfferNotFoundException('Invalid paged program list payload.');
            }

            $ids = [];

            foreach ($envelope['data'] as $row) {
                if (! is_array($row) || ! is_string($row['program_id'] ?? null) || $row['program_id'] === '' || in_array($row['program_id'], $ids, true)) {
                    throw new OfferNotFoundException('Invalid paginated program identity.');
                }

                $ids[] = $row['program_id'];
            }

            $next = $envelope['next_cursor'] ?? null;

            if ($next !== null && (! is_string($next) || $next === '')) {
                throw new OfferNotFoundException('Invalid program list continuation cursor.');
            }

            $hasMore = ($envelope['has_more'] ?? false) === true;
            $complete = ($envelope['complete'] ?? false) === true;

            if ($hasMore && $next === null) {
                throw new OfferNotFoundException('Program list indicates more records without a cursor.');
            }

            if ($complete && $next !== null) {
                throw new OfferNotFoundException('Program list is complete but has a continuation cursor.');
            }

            return new CatalogProgramPage(
                $ids,
                $next,
                ! $complete && $next === null,
                is_string($envelope['revision'] ?? null) ? $envelope['revision'] : null,
                is_int($envelope['total'] ?? null) ? $envelope['total'] : null,
                $complete,
            );
        }

        $programs = OwnerContext::withOwner($owner, fn (): array => $this->catalog->availablePrograms());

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
