<?php

declare(strict_types=1);

namespace AIArmada\FilamentGrowth\Resources\ExperimentResource\Tables;

use AIArmada\FilamentGrowth\Actions\DeleteSelectedExperiments;
use AIArmada\FilamentGrowth\Actions\SetExperimentRunning;
use AIArmada\FilamentGrowth\Authorization\ExperimentAccess;
use AIArmada\FilamentGrowth\Pages\ExperimentResultsPage;
use AIArmada\Growth\Api\TrackedPropertyAccess;
use AIArmada\Growth\Enums\ExperimentModuleType;
use AIArmada\Growth\Enums\ExperimentStatus;
use AIArmada\Growth\Models\Experiment;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class ExperimentsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->searchable()
                    ->sortable()
                    ->description(fn (Experiment $record): string => $record->slug),
                Tables\Columns\TextColumn::make('tracked_property_id')
                    ->label('Tracked Property')
                    ->state(fn (Experiment $record): string => ExperimentsTable::trackedPropertyName($record))
                    ->searchable(query: fn (Builder $query, string $search): Builder => ExperimentsTable::filterByTrackedPropertyName($query, $search)),
                Tables\Columns\TextColumn::make('module_type')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ExperimentModuleType::labelFor($state))
                    ->sortable(),
                Tables\Columns\ColumnGroup::make('Lifecycle', [
                    Tables\Columns\TextColumn::make('status')
                        ->badge()
                        ->formatStateUsing(fn (ExperimentStatus $state): string => $state->label())
                        ->description(fn (Experiment $record): string => ExperimentsTable::statusOperationalDescription($record->status))
                        ->color(fn (ExperimentStatus $state): string => $state->color()),
                    Tables\Columns\ToggleColumn::make('is_running')
                        ->label('Running')
                        ->state(fn (Experiment $record): bool => $record->status === ExperimentStatus::Active)
                        ->disabled(fn (Experiment $record): bool => ! ExperimentsTable::canEditRecord($record) || in_array($record->status, [ExperimentStatus::Concluded, ExperimentStatus::Archived], true))
                        ->onColor('success')
                        ->offColor('warning')
                        ->updateStateUsing(fn (Experiment $record, bool $state): bool => app(SetExperimentRunning::class)->handle($record, $state)),
                ])
                    ->alignCenter()
                    ->wrapHeader(),
                Tables\Columns\TextColumn::make('goal_event_name')
                    ->label('Goal')
                    ->badge(),
                Tables\Columns\TextColumn::make('variants_count')
                    ->label('Variants')
                    ->numeric(),
                Tables\Columns\TextColumn::make('assignments_count')
                    ->label('Assignments')
                    ->numeric(),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options(collect(ExperimentStatus::cases())->mapWithKeys(fn (ExperimentStatus $status): array => [$status->value => $status->label()])),
            ])
            ->actions(array_values(array_filter([
                config('filament-growth.features.results', true)
                    ? Action::make('results')
                        ->label('Results')
                        ->icon('heroicon-o-chart-bar')
                        ->visible(fn (): bool => ExperimentResultsPage::canAccess())
                        ->url(fn (Experiment $record): string => ExperimentResultsPage::getUrl(['experiment' => $record->getKey()]))
                    : null,
                EditAction::make()
                    ->visible(fn (Experiment $record): bool => ExperimentsTable::canEditRecord($record)),
            ])))
            ->bulkActions([
                BulkActionGroup::make([
                    BulkAction::make('deleteSelected')
                        ->label('Delete Selected')
                        ->visible(fn (): bool => ExperimentAccess::canDeleteAnyExperiment())
                        ->requiresConfirmation()
                        ->action(function (Collection $records): void {
                            app(DeleteSelectedExperiments::class)->handle($records);
                        }),
                ]),
            ]);
    }

    private static function trackedPropertyName(Experiment $record): string
    {
        if ($record->relationLoaded('trackedProperty')) {
            $trackedProperty = $record->getRelation('trackedProperty');

            if ($trackedProperty instanceof Model) {
                $name = $trackedProperty->getAttribute('name');

                return is_scalar($name) ? (string) $name : '—';
            }
        }

        return app(TrackedPropertyAccess::class)->trackedPropertyNameForExperiment($record) ?? '—';
    }

    /**
     * @param  Builder<Experiment>  $query
     * @return Builder<Experiment>
     */
    private static function filterByTrackedPropertyName(Builder $query, string $search): Builder
    {
        return app(TrackedPropertyAccess::class)->filterExperimentsByTrackedPropertyName($query, $search);
    }

    private static function canEditRecord(Experiment $record): bool
    {
        return ExperimentAccess::can('update', $record);
    }

    private static function statusOperationalDescription(ExperimentStatus $status): string
    {
        return match ($status) {
            ExperimentStatus::Active => 'Assigning traffic',
            ExperimentStatus::Paused => 'Bypassing middleware',
            ExperimentStatus::Draft => 'Not live',
            ExperimentStatus::Concluded => 'Locked',
            ExperimentStatus::Archived => 'Archived',
        };
    }
}
