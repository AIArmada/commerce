<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Catalog\Actions;

use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\Events\Features\Catalog\Models\EventSeries;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final readonly class SaveEventSeriesAction
{
    /** @param array<string, mixed> $attributes */
    public function handle(EventSeries $series, array $attributes): EventSeries
    {
        try {
            return $series->getConnection()->transaction(function () use ($series, $attributes): EventSeries {
                if ($series->exists) {
                    $locked = OwnerScopeOverride::withoutIncludeGlobal(
                        fn () => $series->newQuery()->whereKey($series->getKey())->lockForUpdate()->firstOrFail(),
                    );

                    if (! $locked instanceof EventSeries) {
                        throw new RuntimeException('Expected the locked event series model.');
                    }

                    $series = $locked;
                }

                $series->fill(Arr::only($attributes, ['title', 'slug', 'description', 'series_type', 'visibility', 'status']));
                $query = $series->newQuery()->where('slug', $series->slug);

                if ($series->exists) {
                    $query->whereKeyNot($series->getKey());
                }

                if ($series->slug !== null && OwnerScopeOverride::withoutIncludeGlobal(fn (): bool => $query->exists())) {
                    throw ValidationException::withMessages(['slug' => 'The slug has already been taken.']);
                }

                if (! $series->save()) {
                    throw new RuntimeException('Event series save was vetoed.');
                }

                return $series;
            });
        } catch (QueryException $exception) {
            if ((string) ($exception->errorInfo[0] ?? $exception->getCode()) !== '23505'
                || ! str_contains((string) ($exception->errorInfo[2] ?? ''), 'event_series_owner_slug_unique')) {
                throw $exception;
            }

            throw ValidationException::withMessages(['slug' => 'The slug has already been taken.']);
        }
    }
}
