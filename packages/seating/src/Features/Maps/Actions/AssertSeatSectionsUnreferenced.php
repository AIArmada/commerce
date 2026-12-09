<?php

declare(strict_types=1);

namespace AIArmada\Seating\Features\Maps\Actions;

use AIArmada\Seating\Features\Maps\Api\SeatSectionReferenceGuard;
use LogicException;

final readonly class AssertSeatSectionsUnreferenced
{
    /** @param list<string> $sectionIds */
    public function handle(array $sectionIds): void
    {
        foreach (app()->tagged(SeatSectionReferenceGuard::class) as $guard) {
            if (! $guard instanceof SeatSectionReferenceGuard) {
                throw new LogicException('Invalid seat-section reference guard.');
            }

            $guard->assertUnreferenced($sectionIds);
        }
    }
}
