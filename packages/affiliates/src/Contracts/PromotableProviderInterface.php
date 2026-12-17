<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Contracts;

interface PromotableProviderInterface
{
    public function type(): string;

    /**
     * Authoritative revision and total for every subject this provider can
     * expose for the program. Return null values when the provider cannot
     * attest exhaustive stable content.
     *
     * @return array<string, mixed>
     */
    public function manifest(?string $programId = null): array;

    /**
     * Bounded keyset page ordered ascending by subject_key. Return only rows
     * whose subject_key is strictly greater than $afterSubjectKey, at most
     * $limit rows in total.
     *
     * @return array<int, mixed>
     */
    public function page(?string $programId = null, ?string $afterSubjectKey = null, int $limit = 100): array;
}
