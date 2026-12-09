<?php

declare(strict_types=1);

namespace AIArmada\Shipping\Features\Rates\Api;

interface RatesApi
{
    public function zoneModelClass(): string;

    public function rateModelClass(): string;

    /** @return array<string, string> */
    public function zoneOptions(): array;

    public function formattedBaseRate(int $baseRateMinor): string;

    public function deliveryEstimate(?int $estimatedDaysMin, ?int $estimatedDaysMax): ?string;
}
