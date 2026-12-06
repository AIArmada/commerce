<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Stock\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use AIArmada\Inventory\Features\Stock\Persistence\InventoryLevelStore;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

final readonly class UpdateInventoryLevel
{
    public function __construct(private InventoryLevelStore $levels) {}

    /** @param array<string, mixed> $attributes */
    public function execute(InventoryLevel $level, array $attributes): InventoryLevel
    {
        if (InventoryOwnerScope::isEnabled()) {
            OwnerContext::assertResolvedOrExplicitGlobal(
                InventoryOwnerScope::resolveOwner(),
                'Inventory mutations require an owner context or explicit global context.',
            );
        }

        return DB::transaction(function () use ($level, $attributes): InventoryLevel {
            $record = InventoryOwnerScope::forMutation(InventoryLevel::query())
                ->whereKey($level->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            foreach (['inventoryable_type', 'inventoryable_id', 'location_id'] as $identity) {
                if (array_key_exists($identity, $attributes) && $attributes[$identity] !== $record->getAttribute($identity)) {
                    throw new InvalidArgumentException('Inventory level identity cannot be changed. Transfer stock through the owning action instead.');
                }
            }

            $settings = Arr::only($attributes, [
                'quantity_on_hand', 'reorder_point', 'allocation_strategy', 'safety_stock',
                'max_stock', 'unit_of_measure', 'unit_conversion_factor', 'lead_time_days', 'metadata',
            ]);

            if (array_key_exists('quantity_on_hand', $settings) && $record->quantity_on_hand !== (int) $level->getOriginal('quantity_on_hand')) {
                throw new RuntimeException('Inventory level has changed; reload it before adjusting stock.');
            }

            if (array_key_exists('quantity_on_hand', $settings) && (int) $settings['quantity_on_hand'] < $record->quantity_reserved) {
                throw new InvalidArgumentException('On-hand quantity cannot be less than reserved stock.');
            }

            if (! $this->levels->saveSettings($record, $settings)) {
                throw new RuntimeException('Inventory level update was cancelled.');
            }

            return $record;
        });
    }
}
