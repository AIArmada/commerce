<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Venues\Api;

use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class EventLocationSelection
{
    public function __construct(
        public ?string $venueId,
        public ?string $spaceId,
    ) {
        foreach ([$venueId, $spaceId] as $id) {
            if ($id !== null && ! Str::isUuid($id)) {
                throw new InvalidArgumentException('Invalid event location identifier.');
            }
        }
    }
}
