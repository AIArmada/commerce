<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Programs\EntryPoints\Filament\Resources\AffiliateProgramResource\Pages;

use AIArmada\Affiliates\Features\Programs\Api\MerchantCatalog;
use AIArmada\FilamentAffiliates\Features\Programs\EntryPoints\Filament\Resources\AffiliateProgramResource;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Database\Eloquent\Model;

final class ViewAffiliateProgram extends ViewRecord
{
    protected static string $resource = AffiliateProgramResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\EditAction::make(),
            Actions\Action::make('preview_catalog')
                ->label('Preview network catalog')
                ->icon('heroicon-o-eye')
                ->modalHeading(fn (Model $record): string => 'Network catalog: ' . (string) $record->getAttribute('name'))
                ->modalContent(fn (Model $record) => view('filament-affiliates::catalog-preview', [
                    'snapshot' => app(MerchantCatalog::class)->previewById((string) $record->getKey())->payload,
                ]))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Close'),
        ];
    }
}
