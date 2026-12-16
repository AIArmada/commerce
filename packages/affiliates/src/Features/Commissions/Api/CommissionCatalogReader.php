<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Commissions\Api;

interface CommissionCatalogReader
{
    /**
     * Bounded keyset page of fallback subjects derived from active
     * product/category rule conditions, ordered by (subject_type, subject_key).
     *
     * @return array{data: list<array{subject_type: string, subject_key: string, title: string, url: string, amount_minor: int|null, currency: string|null, context: array<string, mixed>}>, next_cursor: string|null, has_more: bool, complete: bool, total: int, revision: string}
     */
    public function fallbackSubjectsPage(string $programId, ?string $cursor = null, int $limit = 100): array;

    /** @return array<int, array<string, mixed>> */
    public function activePromotions(string $programId): array;
}
