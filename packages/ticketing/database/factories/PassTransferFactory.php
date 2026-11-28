<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Database\Factories;

use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\Passes\Models\PassTransfer;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;

/**
 * @extends Factory<PassTransfer>
 */
final class PassTransferFactory extends Factory
{
    protected $model = PassTransfer::class;

    public function forHost(Model $host): static
    {
        return $this->state(fn (): array => [
            'pass_id' => fn (): string => Pass::factory()->forHost($host)->create()->getKey(),
        ]);
    }

    public function definition(): array
    {
        return [
            'pass_id' => null,
            'from_holder_id' => null,
            'to_holder_id' => null,
            'reason' => null,
            'transferred_by_type' => null,
            'transferred_by_id' => null,
        ];
    }
}
