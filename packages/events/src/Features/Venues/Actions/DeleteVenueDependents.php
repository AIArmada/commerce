<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Venues\Actions;

use AIArmada\Events\Features\Venues\Models\Venue;
use AIArmada\Events\Features\Venues\Models\VenueFacility;
use RuntimeException;

final class DeleteVenueDependents
{
    public function handle(Venue $venue): void
    {
        VenueFacility::query()
            ->where('venue_id', $venue->getKey())
            ->chunkById(200, function (iterable $facilities): void {
                foreach ($facilities as $facility) {
                    if ($facility->delete() !== true) {
                        throw new RuntimeException('Venue facility deletion was vetoed.');
                    }
                }
            });
    }
}
