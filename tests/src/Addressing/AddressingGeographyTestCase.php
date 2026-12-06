<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Addressing;

use AIArmada\Addressing\AddressingServiceProvider;
use AIArmada\Addressing\Contracts\AddressAreaSource;
use AIArmada\Addressing\Contracts\CountryAddressAreaMetadataProvider;
use AIArmada\Addressing\Contracts\CountryGeographyProvider;
use AIArmada\Addressing\Contracts\CountryGeographySeeder;
use AIArmada\Addressing\Contracts\CountryHierarchyProvider;
use AIArmada\Addressing\Data\AddressAreaData;
use AIArmada\Addressing\Features\Geography\Models\AddressArea;
use AIArmada\Addressing\Features\Geography\Models\AddressAreaName;
use AIArmada\Addressing\Features\Geography\Models\AddressAreaRelationship;
use AIArmada\Addressing\Features\Geography\Models\AddressAreaRole;
use AIArmada\Addressing\Features\Geography\Models\AddressAreaStateLink;
use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\Addressing\Features\Geography\Models\State;
use AIArmada\Addressing\Geography\Philippines\PhilippinesGeographyProvider;
use AIArmada\Addressing\Support\ArrayAddressAreaSource;
use AIArmada\Commerce\Tests\Support\RefreshPostgresDatabase;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Events\EventServiceProvider;
use JsonException;
use Orchestra\Testbench\TestCase as Orchestra;
use RuntimeException;
use Throwable;

/**
 * Minimal boot for geography provider/formatter tests.
 *
 * The monorepo TestCase boots every package plus Filament/Livewire and
 * rebuilds unrelated tables per test (~2.2s overhead each). Geography
 * tests only touch addressing models, so this case boots addressing
 * alone with addressing migrations only.
 */
abstract class AddressingGeographyTestCase extends Orchestra
{
    use RefreshPostgresDatabase;

    /** @var array<string, array<string, mixed>> */
    private static array $countryRows = [];

    /**
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            DatabaseServiceProvider::class,
            EventServiceProvider::class,
            AddressingServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', $this->postgresConfiguration());
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../../../packages/addressing/database/migrations');
    }

    /**
     * Seed a single country row with real attributes from countries.json.
     *
     * Geography tests exercise one country at a time; seeding all 250
     * rows via CountryDatasetSeeder is pure overhead here.
     *
     * @throws JsonException
     */
    protected function seedCountry(string $iso2): AddressCountry
    {
        $iso2 = mb_strtoupper($iso2);

        if (self::$countryRows === []) {
            $path = __DIR__ . '/../../../packages/addressing/resources/data/countries.json';
            $raw = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

            if (! is_array($raw)) {
                throw new RuntimeException('Country data file must contain a JSON array.');
            }

            foreach ($raw as $row) {
                if (isset($row['iso2'])) {
                    self::$countryRows[$row['iso2']] = $row;
                }
            }
        }

        $row = self::$countryRows[$iso2] ?? null;

        if ($row === null) {
            throw new RuntimeException("Unknown country code [{$iso2}].");
        }

        return AddressCountry::query()->firstOrCreate(
            ['iso2' => $row['iso2']],
            [
                'name' => $row['name'],
                'phone_code' => $row['phone_code'] ?? null,
                'iso3' => $row['iso3'] ?? null,
                'numeric_code' => $row['numeric_code'] ?? null,
                'native' => $row['native'] ?? null,
                'capital' => $row['capital'] ?? null,
                'region' => $row['region'] ?? null,
                'subregion' => $row['subregion'] ?? null,
                'tld' => $row['tld'] ?? null,
                'latitude' => is_numeric($row['latitude'] ?? null) ? (float) $row['latitude'] : null,
                'longitude' => is_numeric($row['longitude'] ?? null) ? (float) $row['longitude'] : null,
                'emoji' => $row['emoji'] ?? null,
                'emojiU' => $row['emojiU'] ?? null,
                'translations' => $row['translations'] ?? null,
            ]
        );
    }

    /**
     * Round-robin shard of the configured geography providers.
     *
     * Seeding all providers takes ~95s in one process, so the seed contract
     * test is sharded across files for parallel runs.
     *
     * @return list<class-string>
     */
    protected function geographySeedShard(int $shard, int $total): array
    {
        $providers = array_values(array_filter(
            config('addressing.geography.providers', []),
            is_string(...),
        ));

        $shardProviders = [];

        foreach ($providers as $index => $providerClass) {
            if ($index % $total === $shard) {
                $shardProviders[] = $providerClass;
            }
        }

        return $shardProviders;
    }

    /**
     * Seed one provider and check structural consistency.
     *
     * Exact row counts are intentionally not pinned: provider data changes
     * legitimately, and the seeder itself throws on dangling mappings or
     * failed rows. Returns failure messages, empty on success.
     *
     * @param  class-string  $providerClass
     * @return list<string>
     */
    protected function seedProviderConsistently(string $providerClass, bool $fullScale = false): array
    {
        $provider = app($providerClass);

        if ($provider instanceof PhilippinesGeographyProvider && ! $fullScale) {
            $provider = $this->samplePhilippinesProvider($provider);
            $this->app->instance($providerClass, $provider);
        }

        if (! $provider instanceof CountryGeographyProvider || ! $provider instanceof CountryHierarchyProvider) {
            return ["{$providerClass} does not implement the geography provider contracts."];
        }

        $code = $provider->countryCode();

        try {
            $country = $this->seedCountry($code);
            $result = app(CountryGeographySeeder::class)->execute($code);
        } catch (Throwable $exception) {
            return ["{$code}: seeding threw {$exception->getMessage()}."];
        }

        $failures = [];

        if (! in_array($code, $result['seeded'], true)) {
            $failures[] = "{$code}: seeding did not report the country as seeded.";
        }

        $stateCount = State::query()->where('country_id', $country->getKey())->count();
        $areaCount = AddressArea::query()->where('country_id', $country->getKey())->where('is_active', true)->count();
        $linkCount = AddressAreaStateLink::query()->whereHas(
            'addressArea',
            fn ($query) => $query->where('country_id', $country->getKey()),
        )->count();
        $mappingCount = count($provider->stateAreaMappings());

        if ($stateCount === 0) {
            $failures[] = "{$code}: seeding produced no states.";
        }

        if ($areaCount === 0) {
            $failures[] = "{$code}: seeding produced no active areas.";
        }

        if ($linkCount < $mappingCount) {
            $failures[] = "{$code}: {$linkCount} state links for {$mappingCount} mappings.";
        }

        if (! $provider instanceof CountryAddressAreaMetadataProvider) {
            return $failures;
        }

        $shipped = $provider->addressAreaSource()->areas()
            ->map(static fn (AddressAreaData $area): string => $area->sourceId)
            ->flip()
            ->all();

        if ($provider instanceof PhilippinesGeographyProvider) {
            $expectedStateCount = count($provider->stateSeedData()->states);
            $expectedLinkCount = count($provider->stateAreaMappings());

            if ($stateCount !== $expectedStateCount) {
                $failures[] = "{$code}: {$stateCount} states persisted for {$expectedStateCount} declared states.";
            }

            if ($areaCount !== count($shipped)) {
                $failures[] = "{$code}: {$areaCount} active areas persisted for " . count($shipped) . ' shipped areas.';
            }

            if ($linkCount !== $expectedLinkCount) {
                $failures[] = "{$code}: {$linkCount} links persisted for {$expectedLinkCount} declared mappings.";
            }
        }

        $declaredRoles = $provider->areaRoles();
        $declaredNames = $provider->areaNames();
        $declaredRelationships = $provider->areaRelationships();

        foreach (array_keys($declaredRoles) as $sourceId) {
            if (! isset($shipped[$sourceId])) {
                $failures[] = "{$code}: role references an unshipped area [{$sourceId}].";
            }
        }

        foreach (array_keys($declaredNames) as $sourceId) {
            if (! isset($shipped[$sourceId])) {
                $failures[] = "{$code}: alias references an unshipped area [{$sourceId}].";
            }
        }

        foreach ($declaredRelationships as $childSourceId => $relationships) {
            if (! isset($shipped[$childSourceId])) {
                $failures[] = "{$code}: relationship references an unshipped child [{$childSourceId}].";
            }

            foreach ($relationships as $relationship) {
                if (! isset($shipped[$relationship['parent_source_id']])) {
                    $failures[] = "{$code}: relationship [{$childSourceId}] references an unshipped parent [{$relationship['parent_source_id']}].";
                }
            }
        }

        $providerKey = $provider->providerKey();
        $countryKey = $country->getKey();

        $countDeclared = static fn (array $declared): int => array_sum(array_map(count(...), $declared));

        $persistedRoles = AddressAreaRole::query()
            ->where('source', $providerKey)
            ->whereHas('area', fn ($query) => $query->where('country_id', $countryKey))
            ->count();

        if ($persistedRoles !== $countDeclared($declaredRoles)) {
            $failures[] = "{$code}: {$persistedRoles} roles persisted for {$countDeclared($declaredRoles)} declared.";
        }

        $persistedNames = AddressAreaName::query()
            ->where('source', $providerKey)
            ->whereHas('area', fn ($query) => $query->where('country_id', $countryKey))
            ->count();

        if ($persistedNames !== $countDeclared($declaredNames)) {
            $failures[] = "{$code}: {$persistedNames} aliases persisted for {$countDeclared($declaredNames)} declared.";
        }

        $persistedRelationships = AddressAreaRelationship::query()
            ->where('source', $providerKey)
            ->whereHas('child', fn ($query) => $query->where('country_id', $countryKey))
            ->count();

        if ($persistedRelationships !== $countDeclared($declaredRelationships)) {
            $failures[] = "{$code}: {$persistedRelationships} relationships persisted for {$countDeclared($declaredRelationships)} declared.";
        }

        return $failures;
    }

    private function samplePhilippinesProvider(PhilippinesGeographyProvider $provider): PhilippinesGeographyProvider
    {
        $source = $provider->addressAreaSource();
        $areas = $source->areas()->collect();
        $byId = $areas->keyBy('sourceId');
        $selected = $areas->where('level', 1)->keyBy('sourceId');

        $examples = $areas->groupBy('type')->map(static fn ($group) => $group->first())->values();
        $examples->push(
            $byId->get('ph:sub_municipality:tondo-i-ii'),
            $byId->get('ph:barangay:50th-district'),
            $byId->get('ph:barangay:araceli:sto-nino'),
            $byId->get('ph:barangay:abra-de-ilog:sta-maria'),
            $byId->get('ph:barangay:city-of-calaca:san-rafael'),
            $byId->get('ph:municipality:sanchez-mira'),
        );

        foreach ($examples as $area) {
            if (! $area instanceof AddressAreaData) {
                throw new RuntimeException('Missing representative Philippine geography area.');
            }

            while (! $selected->has($area->sourceId)) {
                $selected->put($area->sourceId, $area);

                if ($area->parentSourceId === null) {
                    break;
                }

                $parent = $byId->get($area->parentSourceId);

                if (! $parent instanceof AddressAreaData) {
                    throw new RuntimeException("Missing Philippine parent [{$area->parentSourceId}].");
                }

                $area = $parent;
            }
        }

        if ($selected->count() > 150) {
            throw new RuntimeException('Representative Philippine geography must stay bounded to 150 areas.');
        }

        $sample = new ArrayAddressAreaSource($source->key(), $selected->values()->all());

        return new class($sample) extends PhilippinesGeographyProvider
        {
            public function __construct(private readonly AddressAreaSource $sample) {}

            public function addressAreaSource(): AddressAreaSource
            {
                return $this->sample;
            }
        };
    }
}
