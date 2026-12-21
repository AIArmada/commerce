<?php

declare(strict_types=1);

namespace AIArmada\FilamentTax\Resources\TaxZoneResource\Tables;

use AIArmada\CommerceSupport\Authorization\PermissionKey;
use AIArmada\FilamentTax\Support\FilamentTaxAuthz;
use AIArmada\Tax\Actions\DeleteTaxZonesAction;
use AIArmada\Tax\Models\TaxZone;
use Filament\Actions\BulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

final class TaxZonesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Zone')
                    ->searchable()
                    ->sortable()
                    ->description(fn (TaxZone $record): string => $record->code),

                TextColumn::make('jurisdiction_level')
                    ->label('Jurisdiction')
                    ->badge(),

                IconColumn::make('is_additive')
                    ->label('Additive')
                    ->boolean(),

                TextColumn::make('country.name')
                    ->label('Country'),

                TextColumn::make('state.name')
                    ->label('State'),

                TextColumn::make('rates_count')
                    ->label('Rates')
                    ->alignEnd(),

                TextColumn::make('priority')
                    ->label('Priority')
                    ->numeric()
                    ->sortable(),

                IconColumn::make('is_default')
                    ->label('Default')
                    ->boolean(),

                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),
            ])
            ->defaultSort('priority', 'desc')
            ->filters([
                SelectFilter::make('jurisdiction_level')
                    ->options([
                        'national' => 'National',
                        'state' => 'State',
                        'county' => 'County',
                        'city' => 'City',
                        'district' => 'Special district',
                    ]),

                TernaryFilter::make('is_active')
                    ->label('Active'),
            ])
            ->recordActions([
                ViewAction::make()
                    ->authorize(fn (?Model $record = null): bool => FilamentTaxAuthz::recordOrPermission('view', $record, PermissionKey::forModel(TaxZone::class, 'view'))),
                EditAction::make()
                    ->authorize(fn (?Model $record = null): bool => FilamentTaxAuthz::recordOrPermission('update', $record, PermissionKey::forModel(TaxZone::class, 'update'))),
            ])
            ->toolbarActions([
                BulkAction::make('delete')
                    ->authorize(fn (): bool => FilamentTaxAuthz::can('deleteAny', TaxZone::class))
                    ->authorizeIndividualRecords('delete')
                    ->label('Delete Selected')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(function ($records): void {
                        app(DeleteTaxZonesAction::class)->execute($records->modelKeys());
                    })
                    ->deselectRecordsAfterCompletion(),
            ]);
    }
}
