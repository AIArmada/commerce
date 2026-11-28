<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Database\Factories;

use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\Passes\Models\PassHolder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;

/**
 * @extends Factory<PassHolder>
 */
final class PassHolderFactory extends Factory
{
    protected $model = PassHolder::class;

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
            'holder_type' => null,
            'holder_id' => null,
            'name' => $this->faker->name(),
            'email' => $this->faker->email(),
            'is_current' => true,
            'transferred_at' => null,
        ];
    }
}
