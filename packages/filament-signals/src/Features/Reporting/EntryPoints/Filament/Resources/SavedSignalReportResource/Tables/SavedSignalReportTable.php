<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Resources\SavedSignalReportResource\Tables;

use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\ReportPage;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Resources\SavedSignalReportResource;
use AIArmada\Signals\Features\Reporting\Api\SavedReportAdministration;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use AIArmada\Signals\Support\SavedSignalReportDefinition;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use Throwable;

final class SavedSignalReportTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('report_type')
                    ->formatStateUsing(fn (string $state): string => SavedSignalReportDefinition::reportTypeOptions()[$state] ?? $state)
                    ->badge()
                    ->sortable(),
                Tables\Columns\TextColumn::make('tracked_property_name')
                    ->label('Property')
                    ->toggleable(),
                Tables\Columns\TextColumn::make('segment.name')
                    ->label('Segment')
                    ->toggleable(),
                Tables\Columns\IconColumn::make('is_shared')
                    ->boolean(),
                Tables\Columns\IconColumn::make('is_active')
                    ->boolean(),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                TernaryFilter::make('is_shared')
                    ->placeholder('All'),
                TernaryFilter::make('is_active')
                    ->placeholder('All'),
                SelectFilter::make('report_type')
                    ->options(SavedSignalReportDefinition::reportTypeOptions()),
            ])
            ->actions([
                Action::make('openReport')
                    ->label('Open report')
                    ->icon('heroicon-m-arrow-top-right-on-square')
                    ->visible(fn (SavedSignalReport $record): bool => ReportPage::urlForReport($record) !== null)
                    ->url(fn (SavedSignalReport $record): ?string => ReportPage::urlForReport($record)),
                EditAction::make(),
                DeleteAction::make()->using(static fn (Model $record): bool => app(SavedReportAdministration::class)->delete((string) $record->getKey())),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()->using(static function (DeleteBulkAction $action, Collection | LazyCollection $records): void {
                        foreach ($records as $record) {
                            try {
                                if (! SavedSignalReportResource::canDelete($record) || ! app(SavedReportAdministration::class)->delete((string) $record->getKey())) {
                                    $action->reportBulkProcessingFailure();
                                }
                            } catch (Throwable $exception) {
                                $action->reportBulkProcessingFailure();
                                report($exception);
                            }
                        }
                    }),
                ]),
            ]);
    }
}
