<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Replenishment\Api;

interface ReplenishmentApi
{
    public function inventoryReorderSuggestionModelClass(): string;

    public function isReorderSuggestionWritable(string $suggestionId): bool;

    public function approveReorderSuggestion(string $suggestionId, ?string $userId): bool;

    public function rejectReorderSuggestion(string $suggestionId): bool;
}
