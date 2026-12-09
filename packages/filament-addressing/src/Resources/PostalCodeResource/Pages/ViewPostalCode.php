<?php

declare(strict_types=1);

namespace AIArmada\FilamentAddressing\Resources\PostalCodeResource\Pages;

use AIArmada\FilamentAddressing\Resources\PostalCodeResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Database\Eloquent\Model;

final class ViewPostalCode extends ViewRecord
{
    protected static string $resource = PostalCodeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()
                ->visible(fn (Model $record): bool => ! PostalCodeResource::isReadOnly()
                    && PostalCodeResource::canEdit($record))
                ->authorize(fn (Model $record): bool => ! PostalCodeResource::isReadOnly()
                    && PostalCodeResource::canEdit($record)),
        ];
    }
}
