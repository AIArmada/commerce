<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Identity\Api;

interface AffiliateAdministration
{
    /** @return class-string */
    public function affiliateModelClass(): string;

    /** @param array<string, mixed> $data */
    public function create(array $data): string;

    /** @param array<string, mixed> $data */
    public function update(string $affiliateId, array $data): void;
}
