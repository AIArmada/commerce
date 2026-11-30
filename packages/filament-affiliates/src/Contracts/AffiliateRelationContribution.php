<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Contracts;

use Filament\Resources\RelationManagers\RelationManager;

interface AffiliateRelationContribution
{
    /** @return array<int, class-string<RelationManager>> */
    public function relations(): array;
}
