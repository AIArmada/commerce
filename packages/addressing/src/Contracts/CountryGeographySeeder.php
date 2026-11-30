<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Contracts;

interface CountryGeographySeeder
{
    /**
     * @param  (callable(string, int, int, string|null=): void)|null  $progress
     * @return array{seeded: list<string>, skipped: list<string>, areas: array<string, array{created: int, updated: int, skipped: int}>}
     */
    public function execute(?string $countryCode = null, ?callable $progress = null): array;
}
