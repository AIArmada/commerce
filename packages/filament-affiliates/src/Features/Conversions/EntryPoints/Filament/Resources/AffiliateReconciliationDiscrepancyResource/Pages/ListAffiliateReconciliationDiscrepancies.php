<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateReconciliationDiscrepancyResource\Pages;

use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateReconciliationDiscrepancyResource;
use Filament\Resources\Pages\ListRecords;

final class ListAffiliateReconciliationDiscrepancies extends ListRecords
{
    protected static string $resource = AffiliateReconciliationDiscrepancyResource::class;
}
