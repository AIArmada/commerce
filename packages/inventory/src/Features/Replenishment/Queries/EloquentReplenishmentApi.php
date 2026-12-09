<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Replenishment\Queries;

use AIArmada\Inventory\Features\Replenishment\Actions\ApproveReorderSuggestion;
use AIArmada\Inventory\Features\Replenishment\Actions\RejectReorderSuggestion;
use AIArmada\Inventory\Features\Replenishment\Api\ReplenishmentApi;
use AIArmada\Inventory\Features\Replenishment\Models\InventoryReorderSuggestion;
use AIArmada\Inventory\Support\InventoryOwnerScope;

final readonly class EloquentReplenishmentApi implements ReplenishmentApi
{
    public function __construct(
        private ApproveReorderSuggestion $approve,
        private RejectReorderSuggestion $reject,
    ) {}

    public function inventoryReorderSuggestionModelClass(): string
    {
        return InventoryReorderSuggestion::class;
    }

    public function isReorderSuggestionWritable(string $suggestionId): bool
    {
        return InventoryOwnerScope::forMutation(InventoryReorderSuggestion::query())
            ->whereKey($suggestionId)
            ->exists();
    }

    public function approveReorderSuggestion(string $suggestionId, ?string $userId): bool
    {
        return $this->approve->handle($this->suggestion($suggestionId), $userId);
    }

    public function rejectReorderSuggestion(string $suggestionId): bool
    {
        return $this->reject->handle($this->suggestion($suggestionId));
    }

    private function suggestion(string $suggestionId): InventoryReorderSuggestion
    {
        return InventoryReorderSuggestion::query()->findOrFail($suggestionId);
    }
}
