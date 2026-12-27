<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources;

use AIArmada\Affiliates\Features\Conversions\Api\ConversionReconciliation;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateReconciliationDiscrepancy;
use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateReconciliationDiscrepancyResource\Pages\ListAffiliateReconciliationDiscrepancies;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateReconciliationDiscrepancyResource\Pages\ViewAffiliateReconciliationDiscrepancy;
use AIArmada\FilamentAffiliates\Support\AffiliateGate;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use LogicException;
use UnitEnum;

final class AffiliateReconciliationDiscrepancyResource extends Resource
{
    protected static ?string $model = AffiliateReconciliationDiscrepancy::class;

    protected static ?string $tenantOwnershipRelationshipName = 'owner';

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-exclamation-triangle';

    protected static ?string $modelLabel = 'reconciliation discrepancy';

    protected static ?string $pluralModelLabel = 'reconciliation discrepancies';

    public static function getEloquentQuery(): Builder
    {
        return OwnerUiScope::apply(parent::getEloquentQuery(), includeGlobal: false);
    }

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-affiliates.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return config('filament-affiliates.resources.navigation_sort.affiliate_reconciliation_discrepancies', 66);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canViewAny();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('kind')
                    ->label('Kind')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => $state === null ? '—' : str($state)->replace('_', ' ')->title()->toString()),
                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => $state === null ? '—' : str($state)->replace('_', ' ')->title()->toString()),
                Tables\Columns\TextColumn::make('external_reference')->label('Reference')->copyable()->placeholder('—'),
                Tables\Columns\TextColumn::make('affiliate_id')->label('Affiliate')->copyable()->placeholder('—'),
                Tables\Columns\TextColumn::make('conversion_id')->label('Conversion')->copyable()->placeholder('—'),
                Tables\Columns\TextColumn::make('created_at')->label('Detected')->dateTime(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('kind')->options([
                    'missing_conversion' => 'Missing conversion',
                    'duplicate_conversion' => 'Duplicate conversion',
                    'incorrect_amount' => 'Incorrect amount',
                    'missing_refund_reversal' => 'Missing refund reversal',
                    'overdue_processing' => 'Overdue processing',
                ]),
                Tables\Filters\SelectFilter::make('status')->options([
                    'open' => 'Open',
                    'resolved' => 'Resolved',
                ]),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('resolve')
                    ->authorize(fn (?AffiliateReconciliationDiscrepancy $record = null): bool => AffiliateGate::recordOrPermission('update', AffiliateReconciliationDiscrepancy::class, $record))
                    ->label('Resolve from evidence')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (AffiliateReconciliationDiscrepancy $record): bool => $record->status === 'open')
                    ->requiresConfirmation()
                    ->action(function (AffiliateReconciliationDiscrepancy $record): void {
                        abort_unless(FilamentGate::allows('update', $record), 403);

                        try {
                            $result = app(ConversionReconciliation::class)->resolve((string) $record->getKey());

                            if (($result['action'] ?? null) === 'unresolved') {
                                Notification::make()->title('Could not resolve')->body((string) ($result['reason'] ?? 'Insufficient evidence'))->warning()->send();

                                return;
                            }

                            Notification::make()->title('Discrepancy resolved')->success()->send();
                        } catch (LogicException $exception) {
                            Notification::make()->title('Could not resolve')->body($exception->getMessage())->danger()->send();
                        }
                    }),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Discrepancy')->schema([
                Grid::make(3)->schema([
                    TextEntry::make('kind')
                        ->label('Kind')
                        ->badge()
                        ->formatStateUsing(fn (?string $state): string => $state === null ? '—' : str($state)->replace('_', ' ')->title()->toString()),
                    TextEntry::make('status')
                        ->badge()
                        ->formatStateUsing(fn (?string $state): string => $state === null ? '—' : str($state)->replace('_', ' ')->title()->toString()),
                    TextEntry::make('external_reference')->label('Reference')->copyable()->placeholder('—'),
                    TextEntry::make('affiliate_id')->label('Affiliate')->copyable()->placeholder('—'),
                    TextEntry::make('conversion_id')->label('Conversion')->copyable()->placeholder('—'),
                    TextEntry::make('resolved_at')->label('Resolved')->dateTime()->placeholder('—'),
                ]),
                TextEntry::make('expected')
                    ->label('Expected Evidence')
                    ->formatStateUsing(fn ($state): string => $state ? json_encode($state, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) : '—')
                    ->prose()
                    ->markdown(),
                TextEntry::make('actual')
                    ->label('Actual Evidence')
                    ->formatStateUsing(fn ($state): string => $state ? json_encode($state, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) : '—')
                    ->prose()
                    ->markdown(),
                TextEntry::make('resolution')
                    ->label('Resolution')
                    ->formatStateUsing(fn ($state): string => $state ? json_encode($state, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) : '—')
                    ->prose()
                    ->markdown(),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAffiliateReconciliationDiscrepancies::route('/'),
            'view' => ViewAffiliateReconciliationDiscrepancy::route('/{record}'),
        ];
    }
}
