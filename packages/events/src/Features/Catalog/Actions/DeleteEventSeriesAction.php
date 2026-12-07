<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Catalog\Actions;

use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\Events\Features\Catalog\Models\EventSeries;
use Illuminate\Support\Str;

final readonly class DeleteEventSeriesAction
{
    public function handle(EventSeries $prototype, string $seriesId): bool
    {
        if (! Str::isUuid($seriesId)) {
            return false;
        }

        $series = OwnerScopeOverride::withoutIncludeGlobal(fn () => $prototype->newQuery()->find($seriesId));

        return $series !== null && $series->delete();
    }
}
