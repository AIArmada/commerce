<?php

declare(strict_types=1);

namespace AIArmada\FilamentAddressing\Exports;

use AIArmada\Addressing\Features\Geography\Api\GeographyAdminApi;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;

class AddressCountryExporter extends Exporter
{
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(config('filament-addressing.resources.countries.model') ?? app(GeographyAdminApi::class)->countryModelClass());
    }

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('iso2')
                ->label('ISO2'),
            ExportColumn::make('iso3')
                ->label('ISO3'),
            ExportColumn::make('numeric_code')
                ->label('Numeric Code'),
            ExportColumn::make('name')
                ->label('Name'),
            ExportColumn::make('native')
                ->label('Native Name'),
            ExportColumn::make('phone_code')
                ->label('Phone Code'),
            ExportColumn::make('capital')
                ->label('Capital'),
            ExportColumn::make('currencies.code')
                ->label('Currencies'),
            ExportColumn::make('region')
                ->label('Region'),
            ExportColumn::make('subregion')
                ->label('Subregion'),
            ExportColumn::make('tld')
                ->label('Top-Level Domain'),
            ExportColumn::make('latitude'),
            ExportColumn::make('longitude'),
            ExportColumn::make('emoji'),
            ExportColumn::make('emojiU')
                ->label('Emoji Unicode'),
            ExportColumn::make('translations')
                ->formatStateUsing(fn (mixed $state): string => is_array($state)
                    ? (json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '')
                    : (string) ($state ?? '')),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'Your country export has completed and '
            . number_format($export->successful_rows) . ' '
            . str('row')->plural($export->successful_rows) . ' exported.';

        if ($failedRowsCount = $export->getFailedRowsCount()) {
            $body .= ' ' . number_format($failedRowsCount) . ' '
                . str('row')->plural($failedRowsCount) . ' failed to export.';
        }

        return $body;
    }
}
