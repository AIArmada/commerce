<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\Api;

interface MerchantCatalog
{
    public function snapshotById(string $programId): ?ProgramSnapshot;

    public function previewById(string $programId): ProgramSnapshot;

    /** @return list<string> */
    public function mirrorableProgramIds(int $limit = 100): array;

    /** @return list<array{program_id: string, name: string, slug: string, status: string, currency: string, cookie_days: int}> */
    public function availablePrograms(): array;

    /**
     * Keyset-paged authoritative program listing for mirrors. Pages are
     * ordered by program id and share one revision covering program terms.
     *
     * @return array{data: list<array{program_id: string, name: string, slug: string, status: string, currency: string, cookie_days: int}>, next_cursor: string|null, has_more: bool, complete: bool, total: int, revision: string}
     */
    public function availableProgramsPage(?string $cursor = null, int $limit = 100): array;

    /**
     * Keyset-paged authoritative program subjects ordered by (subject_type, subject_key).
     * Snapshot and page envelopes share one revision covering program terms, subject
     * identity/content, resolved rule pricing, volume tiers, promotions, creatives and
     * policy terms. `complete` is true only on the final page of an exhaustively
     * attested source; an unattestable source returns one bounded safe-partial page
     * with `complete` false, `has_more` false and no continuation cursor.
     *
     * @return array{data: list<array<string, mixed>>, next_cursor: string|null, has_more: bool, complete: bool, total: int, revision: string}
     */
    public function subjectsPage(string $programId, ?string $cursor = null, int $limit = 100): array;
}
