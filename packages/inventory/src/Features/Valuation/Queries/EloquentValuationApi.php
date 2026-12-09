<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Valuation\Queries;

use AIArmada\Inventory\Enums\CostingMethod;
use AIArmada\Inventory\Features\Valuation\Api\ValuationApi;
use AIArmada\Inventory\Features\Valuation\Persistence\ValuationService;

final readonly class EloquentValuationApi implements ValuationApi
{
    public function __construct(
        private ValuationService $valuations,
    ) {}

    public function totalValuation(string $method): array
    {
        return $this->valuations->getTotalValuation(CostingMethod::from($method));
    }
}
