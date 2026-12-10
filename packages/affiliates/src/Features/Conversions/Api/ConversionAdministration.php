<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Api;

interface ConversionAdministration
{
    public function conversionModelClass(): string;

    /** @return array<string, string> */
    public function conversionStatusOptions(): array;

    public function conversionStatusColor(string $status): string;

    public function conversionStatusLabel(string $status): string;

    public function conversionCanTransitionTo(string $currentStatus, string $targetStatus): bool;

    public function normalizeConversionStatus(string $status): string;

    public function transition(string $conversionId, string $status): bool;

    public function reverse(string $conversionId, string $reason): void;

    public function voidConversion(string $conversionId, string $reason): void;
}
