<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Data;

final readonly class CatalogProgramPage
{
    /**
     * @param  list<string>  $programIds
     */
    public function __construct(
        public array $programIds,
        public ?string $nextCursor = null,
        public bool $truncated = false,
    ) {}

    public function hasMore(): bool
    {
        return $this->nextCursor !== null || $this->truncated;
    }
}
