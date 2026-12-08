<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Growth;

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Growth\Actions\AggregateExperimentMetrics;
use AIArmada\Growth\Enums\ExperimentStatus;
use AIArmada\Growth\Models\Experiment;
use AIArmada\Growth\Models\Variant;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function unionCastOwner(): User
{
    return User::query()->create([
        'name' => 'Union Cast Owner ' . Str::random(6),
        'email' => 'union-cast-' . Str::lower(Str::random(8)) . '@example.com',
        'password' => 'secret',
    ]);
}

describe('Batch union null casts', function (): void {
    it('emits PostgreSQL null casts and runs the batched union', function (): void {
        $owner = unionCastOwner();

        $experiment = OwnerContext::withOwner($owner, function (): Experiment {
            $trackedProperty = TrackedProperty::query()->create([
                'name' => 'Union Cast Property ' . Str::random(6),
                'slug' => 'union-cast-' . Str::lower(Str::random(8)),
                'write_key' => Str::random(40),
                'type' => 'website',
                'timezone' => 'UTC',
                'currency' => 'MYR',
                'is_active' => true,
            ]);

            /** @var Experiment $experiment */
            $experiment = Experiment::factory()->create([
                'tracked_property_id' => $trackedProperty->getKey(),
                'status' => ExperimentStatus::Active,
            ]);

            Variant::factory()->create([
                'experiment_id' => $experiment->getKey(),
                'code' => 'A',
                'name' => 'Control',
                'traffic_percentage' => 100,
                'position' => 1,
                'is_control' => true,
            ]);

            return $experiment->fresh(['variants', 'trackedProperty']) ?? $experiment;
        });

        $unionSql = [];

        DB::listen(function ($query) use (&$unionSql): void {
            if (str_contains($query->sql, 'union all')) {
                $unionSql[] = $query->sql;
            }
        });

        $batch = OwnerContext::withOwner(
            $owner,
            fn (): array => app(AggregateExperimentMetrics::class)->handleMany(new EloquentCollection([$experiment]))
        );

        $sql = implode("\n", $unionSql);

        expect($unionSql)->toHaveCount(1)
            ->and(mb_substr_count($sql, 'CAST(NULL AS uuid) AS tracked_property_id'))->toBe(2)
            ->and(mb_substr_count($sql, 'CAST(NULL AS uuid) AS variant_id'))->toBe(2)
            ->and(mb_substr_count($sql, 'CAST(NULL AS timestamptz) AS assigned_at'))->toBe(2)
            ->and(mb_substr_count($sql, 'CAST(NULL AS uuid) AS experiment_id'))->toBe(1)
            ->and(mb_substr_count($sql, 'CAST(NULL AS timestamptz) AS occurred_at'))->toBe(2)
            ->and(mb_substr_count($sql, 'CAST(NULL AS bigint) AS revenue_minor'))->toBe(2)
            ->and(mb_substr_count($sql, 'CAST(NULL AS jsonb) AS properties'))->toBe(2)
            ->and($batch['results'])->toHaveKey((string) $experiment->getKey());
    });
});
