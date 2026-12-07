<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Catalog\Actions;

use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\Events\Features\Catalog\Models\EventSeries;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final readonly class SaveEventSeriesAction
{
    /**
     * @template TSeries of EventSeries
     *
     * @param  TSeries  $series
     * @param  array<string, mixed>  $attributes
     * @return TSeries
     */
    public function handle(EventSeries $series, array $attributes): EventSeries
    {
        return $series->getConnection()->transaction(function () use ($series, $attributes): EventSeries {
            if ($series->exists) {
                $series = OwnerScopeOverride::withoutIncludeGlobal(
                    fn () => $series->newQuery()->whereKey($series->getKey())->lockForUpdate()->firstOrFail(),
                );
            }

            $series->fill(Arr::only($attributes, ['title', 'slug', 'description', 'series_type', 'visibility', 'status']));
            $query = OwnerScopeOverride::withoutIncludeGlobal(fn () => $series->newQuery()->where('slug', $series->slug));

            if ($series->exists) {
                $query->whereKeyNot($series->getKey());
            }

            if (OwnerScopeOverride::withoutIncludeGlobal(fn (): bool => $query->exists())) {
                throw ValidationException::withMessages(['slug' => 'The slug has already been taken.']);
            }

            if (! $series->save()) {
                throw new RuntimeException('Event series save was vetoed.');
            }

            return $series;
        });
    }
}
