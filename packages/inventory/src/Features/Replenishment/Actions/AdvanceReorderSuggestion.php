<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Replenishment\Actions;

use AIArmada\Inventory\Enums\ReorderSuggestionStatus;
use AIArmada\Inventory\Features\Replenishment\Models\InventoryReorderSuggestion;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use InvalidArgumentException;
use LogicException;

final readonly class AdvanceReorderSuggestion
{
    public function markOrdered(InventoryReorderSuggestion $suggestion, string $orderId): bool
    {
        if (mb_trim($orderId) === '') {
            throw new InvalidArgumentException('Order ID must not be empty.');
        }

        return $this->connection($suggestion)->transaction(function () use ($suggestion, $orderId): bool {
            $locked = $this->lock($suggestion);

            return $locked->status === ReorderSuggestionStatus::Approved && $locked->update([
                'status' => ReorderSuggestionStatus::Ordered,
                'order_id' => $orderId,
                'ordered_at' => CarbonImmutable::now(),
            ]);
        }, 3);
    }

    public function markReceived(InventoryReorderSuggestion $suggestion): bool
    {
        return $this->connection($suggestion)->transaction(function () use ($suggestion): bool {
            $locked = $this->lock($suggestion);

            return $locked->status === ReorderSuggestionStatus::Ordered && $locked->update([
                'status' => ReorderSuggestionStatus::Received,
            ]);
        }, 3);
    }

    public function expire(InventoryReorderSuggestion $suggestion, ?CarbonImmutable $cutoff = null): bool
    {
        return $this->connection($suggestion)->transaction(function () use ($suggestion, $cutoff): bool {
            $locked = $this->lock($suggestion);

            if ($cutoff !== null && ($locked->created_at === null || $locked->created_at >= $cutoff)) {
                return false;
            }

            return $locked->isActionable() && $locked->update([
                'status' => ReorderSuggestionStatus::Expired,
            ]);
        }, 3);
    }

    private function connection(InventoryReorderSuggestion $suggestion): Connection
    {
        $connection = (new InventoryReorderSuggestion)->getConnection();

        if ($suggestion->getConnection() !== $connection) {
            throw new LogicException('Reorder suggestion transitions require the configured inventory connection.');
        }

        return $connection;
    }

    private function lock(InventoryReorderSuggestion $suggestion): InventoryReorderSuggestion
    {
        return InventoryOwnerScope::forMutation($suggestion->newQuery())
            ->whereKey($suggestion->getKey())
            ->lockForUpdate()
            ->firstOrFail();
    }
}
