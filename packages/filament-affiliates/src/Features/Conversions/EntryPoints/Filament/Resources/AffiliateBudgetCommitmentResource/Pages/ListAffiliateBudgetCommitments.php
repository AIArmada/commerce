<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateBudgetCommitmentResource\Pages;

use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateBudgetCommitmentResource;
use Filament\Resources\Pages\ListRecords;

final class ListAffiliateBudgetCommitments extends ListRecords
{
    protected static string $resource = AffiliateBudgetCommitmentResource::class;
}
