<?php

declare(strict_types=1);

namespace AIArmada\FilamentChip\Resources\CompanyStatementResource\Tables;

use AIArmada\Chip\Features\Statements\Api\AccountOperations;
use AIArmada\Chip\Features\Statements\Api\CompanyStatementOperations;
use AIArmada\CommerceSupport\Support\FilamentPermission;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Throwable;

final class CompanyStatementTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')
                    ->label('ID')
                    ->sortable()
                    ->searchable()
                    ->copyable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn ($state): string => ucfirst($state ?? 'unknown'))
                    ->color(fn (Model $record): string => app(CompanyStatementOperations::class)->companyStatementStatusColor($record->getAttribute('status') !== null ? (string) $record->getAttribute('status') : null))
                    ->sortable(),

                IconColumn::make('is_test')
                    ->label('Test')
                    ->boolean()
                    ->trueIcon('heroicon-o-beaker')
                    ->falseIcon('heroicon-o-check-badge')
                    ->trueColor('warning')
                    ->falseColor('success'),

                TextColumn::make('began_on')
                    ->label('Period Start')
                    ->formatStateUsing(fn (Model $record): string => self::companyStatementPeriodDate($record->getAttribute('began_on') !== null ? (int) $record->getAttribute('began_on') : null))
                    ->sortable(),

                TextColumn::make('finished_on')
                    ->label('Period End')
                    ->formatStateUsing(fn (Model $record): string => self::companyStatementPeriodDate($record->getAttribute('finished_on') !== null ? (int) $record->getAttribute('finished_on') : null))
                    ->sortable(),

                TextColumn::make('created_on')
                    ->label('Requested')
                    ->formatStateUsing(fn (Model $record): string => self::companyStatementPeriodDateTime($record->getAttribute('created_on') !== null ? (int) $record->getAttribute('created_on') : null))
                    ->sortable(),

                TextColumn::make('updated_on')
                    ->label('Last Updated')
                    ->formatStateUsing(fn (Model $record): string => self::companyStatementPeriodDateTime($record->getAttribute('updated_on') !== null ? (int) $record->getAttribute('updated_on') : null))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_on', 'desc')
            ->filters([
                SelectFilter::make('status')
                    ->options([
                        'completed' => 'Completed',
                        'ready' => 'Ready',
                        'queued' => 'Queued',
                        'processing' => 'Processing',
                        'failed' => 'Failed',
                        'expired' => 'Expired',
                    ])
                    ->label('Status'),

                TernaryFilter::make('is_test')
                    ->label('Test Mode')
                    ->trueLabel('Test only')
                    ->falseLabel('Live only')
                    ->placeholder('All'),
            ])
            ->actions([
                ViewAction::make()
                    ->iconButton(),

                Action::make('download')

                    ->authorize(fn (): bool => FilamentPermission::hasAbility('company-statement.view'))
                    ->label('Download')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('info')
                    ->action(function (Model $record, $livewire): void {
                        $statementId = (string) $record->getKey();

                        if (! app(CompanyStatementOperations::class)->companyStatementExistsForCurrentOwner($statementId)) {
                            Notification::make()
                                ->title('Statement is outside your owner scope')
                                ->danger()
                                ->send();

                            return;
                        }

                        try {
                            $downloadUrl = app(AccountOperations::class)->companyStatementDownloadUrl($statementId);

                            if (is_string($downloadUrl) && $downloadUrl !== '') {
                                $livewire->redirect($downloadUrl);
                            } else {
                                Notification::make()
                                    ->title('Download not available')
                                    ->body('Statement is not ready for download yet.')
                                    ->warning()
                                    ->send();
                            }
                        } catch (Throwable $e) {
                            Notification::make()
                                ->title('Failed to fetch statement')
                                ->body($e->getMessage())
                                ->danger()
                                ->send();
                        }
                    })
                    ->visible(fn ($record): bool => in_array($record->status, ['completed', 'ready'], true)),

                Action::make('cancel')

                    ->authorize(fn (): bool => FilamentPermission::hasAbility('company-statement.update'))
                    ->label('Cancel')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Cancel Statement Request')
                    ->modalDescription('Are you sure you want to cancel this statement request?')
                    ->action(function (Model $record): void {
                        $statementId = (string) $record->getKey();

                        if (! app(CompanyStatementOperations::class)->companyStatementExistsForCurrentOwner($statementId)) {
                            Notification::make()
                                ->title('Statement is outside your owner scope')
                                ->danger()
                                ->send();

                            return;
                        }

                        try {
                            app(CompanyStatementOperations::class)->cancelCompanyStatementRecord($statementId);
                            Notification::make()
                                ->title('Statement request cancelled')
                                ->success()
                                ->send();
                        } catch (Throwable $e) {
                            Notification::make()
                                ->title('Failed to cancel statement')
                                ->body($e->getMessage())
                                ->danger()
                                ->send();
                        }
                    })
                    ->visible(fn ($record): bool => in_array($record->status, ['queued', 'processing'], true)),
            ])
            ->bulkActions([])
            ->emptyStateHeading('No company statements')
            ->emptyStateDescription('Company statements from CHIP will appear here.')
            ->emptyStateIcon('heroicon-o-document-text')
            ->poll('30s');
    }

    private static function companyStatementPeriodDate(?int $timestamp): string
    {
        return $timestamp !== null ? CarbonImmutable::createFromTimestampUTC($timestamp)->format('Y-m-d') : 'N/A';
    }

    private static function companyStatementPeriodDateTime(?int $timestamp): string
    {
        return $timestamp !== null ? CarbonImmutable::createFromTimestampUTC($timestamp)->format('Y-m-d H:i') : 'N/A';
    }
}
