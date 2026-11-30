<?php

declare(strict_types=1);

namespace AIArmada\Tax\Database\Factories;

use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\Tax\Models\TaxZone;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TaxZone>
 */
class TaxZoneFactory extends Factory
{
    protected $model = TaxZone::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => $this->faker->country(),
            'code' => $this->faker->unique()->countryCode(),
            'description' => $this->faker->optional()->sentence(),
            'country_id' => null,
            'state_id' => null,
            'priority' => 0,
            'is_default' => false,
            'is_active' => true,
            'prices_include_tax' => null,
            'shipping_taxable' => null,
        ];
    }

    public function default(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_default' => true,
        ]);
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_active' => false,
        ]);
    }

    public function forMalaysia(): static
    {
        return $this->state(fn (array $attributes) => [
            'name' => 'Malaysia',
            'code' => 'MY',
            'country_id' => AddressCountry::query()->firstOrCreate(['iso2' => 'MY'], ['name' => 'Malaysia'])->id,
        ]);
    }

    public function forSingapore(): static
    {
        return $this->state(fn (array $attributes) => [
            'name' => 'Singapore',
            'code' => 'SG',
            'country_id' => AddressCountry::query()->firstOrCreate(['iso2' => 'SG'], ['name' => 'Singapore'])->id,
        ]);
    }

    public function withPriority(int $priority): static
    {
        return $this->state(fn (array $attributes) => [
            'priority' => $priority,
        ]);
    }
}
