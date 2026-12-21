<?php

declare(strict_types=1);

namespace AIArmada\FilamentTax\Resources\TaxZoneResource\RelationManagers\RatesRelationManager\Tables;

use AIArmada\CommerceSupport\Authorization\PermissionKey;
use AIArmada\FilamentTax\Resources\TaxZoneResource\RelationManagers\RatesRelationManager;
use AIArmada\FilamentTax\Support\FilamentTaxAuthz;
use AIArmada\Tax\Actions\DeleteTaxRatesAction;
use AIArmada\Tax\Actions\SaveTaxRateAction;
use AIArmada\Tax\Models\TaxRate;
use Filament\Actions\BulkAction;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;

final class RatesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Rate Name')
                    ->searchable(),

                TextColumn::make('tax_class')
                    ->label('Class')
                    ->badge(),

                TextColumn::make('rate')
                    ->label('Rate')
                    ->formatStateUsing(fn ($state) => number_format((float) $state / 100, floor((float) $state) === (float) $state ? 2 : 3) . '%')
                    ->alignEnd(),

                IconColumn::make('is_compound')
                    ->label('Compound')
                    ->boolean(),

                TextColumn::make('priority')
                    ->label('Priority')
                    ->numeric(),

                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),
            ])
            ->headerActions([
                CreateAction::make()
                    ->authorize(fn (): bool => FilamentTaxAuthz::can('create', TaxRate::class))
                    ->using(function (array $data, RatesRelationManager $livewire): TaxRate {
                        $data['zone_id'] = $livewire->getOwnerRecord()->getKey();

                        return app(SaveTaxRateAction::class)->execute($data);
                    }),
            ])
            ->recordActions([
                EditAction::make()
                    ->authorize(fn (?TaxRate $record = null): bool => FilamentTaxAuthz::recordOrPermission('update', $record, PermissionKey::forModel(TaxRate::class, 'update')))
                    ->using(fn (TaxRate $record, array $data): TaxRate => app(SaveTaxRateAction::class)->execute($data, $record->getKey())),
                DeleteAction::make()
                    ->authorize(fn (?TaxRate $record = null): bool => FilamentTaxAuthz::recordOrPermission('delete', $record, PermissionKey::forModel(TaxRate::class, 'delete')))
                    ->using(function (TaxRate $record): bool {
                        app(DeleteTaxRatesAction::class)->execute([$record->getKey()]);

                        return true;
                    }),
            ])
            ->toolbarActions([
                BulkAction::make('delete')
                    ->authorize(fn (): bool => FilamentTaxAuthz::can('deleteAny', TaxRate::class))
                    ->authorizeIndividualRecords('delete')
                    ->label('Delete Selected')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(function (Collection $records): void {
                        app(DeleteTaxRatesAction::class)->execute(array_values($records->modelKeys()));
                    })
                    ->deselectRecordsAfterCompletion(),
            ]);
    }
}
