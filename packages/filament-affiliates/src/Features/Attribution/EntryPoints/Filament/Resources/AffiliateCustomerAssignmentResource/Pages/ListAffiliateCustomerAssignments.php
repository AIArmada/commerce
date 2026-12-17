<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Attribution\EntryPoints\Filament\Resources\AffiliateCustomerAssignmentResource\Pages;

use AIArmada\FilamentAffiliates\Features\Attribution\EntryPoints\Filament\Resources\AffiliateCustomerAssignmentResource;
use Filament\Resources\Pages\ListRecords;

final class ListAffiliateCustomerAssignments extends ListRecords
{
    protected static string $resource = AffiliateCustomerAssignmentResource::class;
}
