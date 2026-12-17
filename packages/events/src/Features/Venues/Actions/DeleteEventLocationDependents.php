<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Venues\Actions;

use AIArmada\Events\Features\Venues\Models\EventLocation;
use RuntimeException;

final class DeleteEventLocationDependents
{
    public function handle(EventLocation $location): void
    {
        $location->getConnection()->transaction(function () use ($location): void {
            $location->facilities()
                ->lockForUpdate()
                ->chunkById(200, function (iterable $facilities): void {
                    foreach ($facilities as $facility) {
                        if ($facility->delete() !== true) {
                            throw new RuntimeException('Event location facility deletion was vetoed.');
                        }
                    }
                });
        });
    }
}
