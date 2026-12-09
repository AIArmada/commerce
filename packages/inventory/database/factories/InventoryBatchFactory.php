<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Database\Factories;

use AIArmada\Inventory\Enums\BatchStatus;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Inventory\Features\Traceability\Models\InventoryBatch;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InventoryBatch>
 */
class InventoryBatchFactory extends Factory
{
    protected $model = InventoryBatch::class;

    public function definition(): array
    {
        $quantity = $this->faker->numberBetween(50, 500);
        $receivedAt = $this->faker->dateTimeBetween('-6 months', 'now');

        return [
            'inventoryable_type' => static fn (): string => InventoryableFactoryType::resolve(),
            'inventoryable_id' => $this->faker->uuid(),
            'batch_number' => mb_strtoupper($this->faker->unique()->bothify('BATCH-####-??')),
            'lot_number' => $this->faker->optional(0.7)->bothify('LOT-####'),
            'supplier_batch_number' => $this->faker->optional(0.5)->bothify('SUP-####'),
            'location_id' => InventoryLocation::factory(),
            'quantity_received' => $quantity,
            'quantity_on_hand' => $quantity,
            'quantity_reserved' => 0,
            'manufactured_at' => $this->faker->optional(0.8)->dateTimeBetween('-1 year', $receivedAt),
            'received_at' => $receivedAt,
            'expires_at' => $this->faker->optional(0.6)->dateTimeBetween('now', '+2 years'),
            'status' => BatchStatus::Active->value,
            'unit_cost_minor' => $this->faker->numberBetween(100, 10000),
            'currency' => 'USD',
            'metadata' => null,
        ];
    }

    public function forLocation(InventoryLocation | string $location): static
    {
        return $this->state(fn (array $attributes): array => [
            'location_id' => $location instanceof InventoryLocation ? $location->id : $location,
        ]);
    }

    /**
     * @param  class-string  $type
     */
    public function forInventoryable(string $type, string $id): static
    {
        return $this->state(fn (array $attributes): array => [
            'inventoryable_type' => $type,
            'inventoryable_id' => $id,
        ]);
    }

    public function expiringSoon(int $days = 14): static
    {
        return $this->state(fn (array $attributes): array => [
            'expires_at' => now()->addDays($days),
        ]);
    }

    public function expired(): static
    {
        return $this->state(fn (array $attributes): array => [
            'expires_at' => now()->subDays($this->faker->numberBetween(1, 30)),
            'status' => BatchStatus::Expired->value,
        ]);
    }

    public function quarantined(string $reason = 'Quality issue'): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => BatchStatus::Quarantined->value,
            'quarantine_reason' => $reason,
            'quarantined_at' => now(),
        ]);
    }

    public function recalled(string $reason = 'Safety recall'): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => BatchStatus::Recalled->value,
            'recall_reason' => $reason,
            'recalled_at' => now(),
        ]);
    }

    public function depleted(): static
    {
        return $this->state(fn (array $attributes): array => [
            'quantity_on_hand' => 0,
            'quantity_reserved' => 0,
            'status' => BatchStatus::Depleted->value,
        ]);
    }

    public function withReserved(int $reserved): static
    {
        return $this->state(fn (array $attributes): array => [
            'quantity_reserved' => min($reserved, $attributes['quantity_on_hand']),
        ]);
    }

    public function nonPerishable(): static
    {
        return $this->state(fn (array $attributes): array => [
            'expires_at' => null,
        ]);
    }
}
