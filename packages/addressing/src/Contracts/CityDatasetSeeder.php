<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Contracts;

interface CityDatasetSeeder
{
    /**
     * @param  array<int, mixed>|null  $cities
     * @param  (callable(string, int, int, string|null=): void)|null  $progress
     * @return array<string, int>
     */
    public function execute(?array $cities = null, ?callable $progress = null): array;
}
