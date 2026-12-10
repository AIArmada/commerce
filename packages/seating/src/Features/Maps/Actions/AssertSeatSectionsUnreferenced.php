<?php

declare(strict_types=1);

namespace AIArmada\Seating\Features\Maps\Actions;

use AIArmada\Seating\Features\Maps\Api\SeatSectionReferenceGuard;
use LogicException;

final readonly class AssertSeatSectionsUnreferenced
{
    /** @param iterable<SeatSectionReferenceGuard> $guards */
    public function __construct(
        private iterable $guards,
    ) {}

    /** @param list<string> $sectionIds */
    public function handle(array $sectionIds): void
    {
        foreach ($this->guards as $guard) {
            if (! $guard instanceof SeatSectionReferenceGuard) {
                throw new LogicException('Invalid seat-section reference guard.');
            }

            $guard->assertUnreferenced($sectionIds);
        }
    }
}
