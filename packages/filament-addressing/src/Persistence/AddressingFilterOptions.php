<?php

declare(strict_types=1);

namespace AIArmada\FilamentAddressing\Persistence;

use AIArmada\Addressing\Features\Geography\Api\GeographyAdminApi;
use AIArmada\Addressing\Features\ResolutionGaps\Api\ResolutionGapAdminApi;
use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

final class AddressingFilterOptions
{
    private const int TTL_SECONDS = 300;

    /** @return array<string, string> */
    public static function areaTypes(): array
    {
        $areaClass = config('filament-addressing.resources.areas.model') ?? app(GeographyAdminApi::class)->areaModelClass();

        return Cache::remember(
            self::key('area-types', $areaClass),
            self::TTL_SECONDS,
            static fn (): array => app(GeographyAdminApi::class)->areaTypes(),
        );
    }

    /** @return array<string, string> */
    public static function areaLevels(): array
    {
        $areaClass = config('filament-addressing.resources.areas.model') ?? app(GeographyAdminApi::class)->areaModelClass();

        return Cache::remember(
            self::key('area-levels', $areaClass),
            self::TTL_SECONDS,
            static fn (): array => app(GeographyAdminApi::class)->areaLevels(),
        );
    }

    /** @return array<string, string> */
    public static function areaSources(): array
    {
        $areaClass = config('filament-addressing.resources.areas.model') ?? app(GeographyAdminApi::class)->areaModelClass();

        return Cache::remember(
            self::key('area-sources', $areaClass),
            self::TTL_SECONDS,
            static fn (): array => app(GeographyAdminApi::class)->areaSources(),
        );
    }

    /** @return array<string, string> */
    public static function areaRoles(): array
    {
        return Cache::remember(
            self::key('area-roles', app(GeographyAdminApi::class)->areaRoleModelClass()),
            self::TTL_SECONDS,
            static fn (): array => app(GeographyAdminApi::class)->areaRoles(),
        );
    }

    /** @return array<string, string> */
    public static function gapRoles(): array
    {
        $gapClass = config('filament-addressing.resources.resolution_gaps.model') ?? app(ResolutionGapAdminApi::class)->resolutionGapModelClass();
        $owner = OwnerUiScope::resolveOwner($gapClass);

        return OwnerCache::remember(
            $owner,
            'filament-addressing.filter-options.gap-roles.' . hash('sha256', self::key('gap-roles', $gapClass)),
            self::TTL_SECONDS,
            fn (): array => app(ResolutionGapAdminApi::class)->roleOptions($owner?->getMorphClass(), $owner !== null ? (string) $owner->getKey() : null),
        );
    }

    /** @return array<string, string> */
    public static function countryOptions(): array
    {
        $countryClass = config('filament-addressing.resources.countries.model') ?? app(GeographyAdminApi::class)->countryModelClass();

        return Cache::remember(
            self::key('country-options', $countryClass),
            self::TTL_SECONDS,
            static fn (): array => app(GeographyAdminApi::class)->countryCodeOptions(),
        );
    }

    /** @return array<string, string> */
    public static function countryRegions(): array
    {
        $countryClass = config('filament-addressing.resources.countries.model') ?? app(GeographyAdminApi::class)->countryModelClass();

        return Cache::remember(
            self::key('country-regions', $countryClass),
            self::TTL_SECONDS,
            static fn (): array => app(GeographyAdminApi::class)->countryRegions(),
        );
    }

    public static function forgetAreaOptions(): void
    {
        $areaClass = config('filament-addressing.resources.areas.model') ?? app(GeographyAdminApi::class)->areaModelClass();

        Cache::forget(self::key('area-types', $areaClass));
        Cache::forget(self::key('area-levels', $areaClass));
        Cache::forget(self::key('area-sources', $areaClass));
        Cache::forget(self::key('area-roles', app(GeographyAdminApi::class)->areaRoleModelClass()));
    }

    public static function forgetCountryOptions(): void
    {
        $countryClass = config('filament-addressing.resources.countries.model') ?? app(GeographyAdminApi::class)->countryModelClass();

        Cache::forget(self::key('country-options', $countryClass));
        Cache::forget(self::key('country-regions', $countryClass));
    }

    private static function key(string $name, string $modelClass): string
    {
        if (! is_subclass_of($modelClass, Model::class)) {
            throw new InvalidArgumentException('Addressing filter model must be an Eloquent model.');
        }

        $model = new $modelClass;
        $connection = $model->getConnection();

        return 'filament-addressing:filter-options:' . $name . ':' . hash('sha256', implode('|', [$modelClass, $connection->getName(), $connection->getDatabaseName(), $model->getTable()]));
    }
}
