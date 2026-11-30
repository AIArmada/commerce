<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Contracts;

interface StateDatasetSeeder
{
    /**
     * @param  array<int, mixed>|null  $states
     * @param  (callable(string, int, int, string|null=): void)|null  $progress
     * @return array<string, int>
     */
    public function execute(?array $states = null, ?callable $progress = null): array;
}
