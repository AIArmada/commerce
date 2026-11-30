<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Contracts;

interface AffiliateRelationContribution
{
    /** @return array<int, class-string<\Filament\Resources\RelationManagers\RelationManager>> */
    public function relations(): array;
}
