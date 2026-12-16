<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Support\Catalog;

use AIArmada\Affiliates\Contracts\PromotableProviderInterface;
use Closure;

final class CallbackPromotableProvider implements PromotableProviderInterface
{
    /**
     * @param  Closure(?string): array{revision: string|null, total: int|null}  $manifest
     * @param  Closure(?string, ?string, int): list<array{subject_key: string, title: string, url: string, amount_minor?: int|null, currency?: string|null, context?: array<string, mixed>}>  $page
     */
    public function __construct(
        private readonly string $type,
        private readonly Closure $manifest,
        private readonly Closure $page,
    ) {}

    public function type(): string
    {
        return $this->type;
    }

    /** @return array{revision: string|null, total: int|null} */
    public function manifest(?string $programId = null): array
    {
        return ($this->manifest)($programId);
    }

    /** @return list<array{subject_key: string, title: string, url: string, amount_minor?: int|null, currency?: string|null, context?: array<string, mixed>}> */
    public function page(?string $programId = null, ?string $afterSubjectKey = null, int $limit = 100): array
    {
        return ($this->page)($programId, $afterSubjectKey, $limit);
    }
}
