<?php

declare(strict_types=1);

namespace AIArmada\Growth\Database\Factories;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Growth\Enums\ExperimentStatus;
use AIArmada\Growth\Models\Experiment;
use AIArmada\Signals\Features\Ingestion\Api\PropertyAdministration;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Experiment>
 */
final class ExperimentFactory extends Factory
{
    protected $model = Experiment::class;

    public function definition(): array
    {
        $name = ucfirst($this->faker->unique()->words(3, true));
        $slug = Str::slug($name);

        return [
            'tracked_property_id' => fn (): string => $this->createTrackedProperty('Experiment Property ', 'experiment-property-'),
            'name' => $name,
            'slug' => $slug,
            'description' => $this->faker->sentence(),
            'module_type' => 'ab_test',
            'status' => ExperimentStatus::Active,
            'goal_event_name' => 'order.paid',
            'goal_event_category' => 'conversion',
            'winner_metric' => 'revenue_per_visitor',
            'audience' => null,
            'settings' => null,
            'started_at' => CarbonImmutable::now(),
            'ended_at' => null,
        ];
    }

    public function global(): static
    {
        return $this->state([
            'tracked_property_id' => fn (): string => OwnerContext::withOwner(
                null,
                fn (): string => $this->createTrackedProperty('Global Property ', 'global-property-'),
            ),
            'owner_type' => null,
            'owner_id' => null,
        ]);
    }

    private function createTrackedProperty(string $namePrefix, string $slugPrefix): string
    {
        return app(PropertyAdministration::class)->create([
            'name' => $namePrefix . Str::random(6),
            'slug' => $slugPrefix . Str::lower(Str::random(8)),
            'write_key' => Str::random(40),
            'type' => 'website',
            'timezone' => 'UTC',
            'currency' => 'MYR',
            'is_active' => true,
        ]);
    }
}
