<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Catalog\Actions;

use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\Events\Features\Catalog\Models\EventSeries;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class DeleteEventSeriesAction
{
    public function handle(EventSeries $prototype, string $seriesId): bool
    {
        if (! Str::isUuid($seriesId)) {
            return false;
        }

        return $prototype->getConnection()->transaction(function () use ($prototype, $seriesId): bool {
            $series = OwnerScopeOverride::withoutIncludeGlobal(
                fn () => $prototype->newQuery()->whereKey($seriesId)->lockForUpdate()->first(),
            );

            if (! $series instanceof EventSeries) {
                return false;
            }

            if (! $series->delete()) {
                throw new RuntimeException('Event series deletion was vetoed.');
            }

            return true;
        });
    }
}
