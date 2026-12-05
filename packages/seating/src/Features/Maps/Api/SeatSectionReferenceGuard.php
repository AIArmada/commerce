<?php

declare(strict_types=1);

namespace AIArmada\Seating\Features\Maps\Api;

interface SeatSectionReferenceGuard
{
    /** @param list<string> $sectionIds */
    public function assertUnreferenced(array $sectionIds): void;
}
