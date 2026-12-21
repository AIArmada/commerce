<?php

declare(strict_types=1);

namespace AIArmada\FilamentTax\Resources\TaxExemptionResource\Tables;

use AIArmada\CommerceSupport\Authorization\PermissionKey;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\FilamentTax\Actions\DownloadTaxExemptionCertificateAction;
use AIArmada\FilamentTax\Support\FilamentTaxAuthz;
use AIArmada\Tax\Actions\Exemption\ApproveExemptionAction;
use AIArmada\Tax\Actions\Exemption\DeleteTaxExemptionsAction;
use AIArmada\Tax\Actions\Exemption\RejectExemptionAction;
use AIArmada\Tax\Actions\Exemption\RenewTaxExemptionAction;
use AIArmada\Tax\Models\TaxExemption;
use AIArmada\Tax\Queries\ExemptableEntityQuery;
use AIArmada\Tax\States\TaxExemptionState\TaxExemptionState;
use AIArmada\Tax\States\TaxExemptionState\UnderReviewState;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class TaxExemptionsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('exemptable_id')
                    ->label('Entity')
                    ->state(fn (TaxExemption $record): ?string => $record->exemptable === null ? null : ExemptableEntityQuery::label($record->exemptable))
                    ->placeholder('N/A')
                    ->description(fn (TaxExemption $record): ?string => $record->exemptable_type === null ? null : (ExemptableEntityQuery::types()[$record->exemptable_type] ?? null)),

                TextColumn::make('certificate_number')
                    ->label('Certificate #')
                    ->searchable()
                    ->copyable()
                    ->sortable()
                    ->placeholder('—'),

                TextColumn::make('taxZone.name')
                    ->label('Zone')
                    ->badge()
                    ->placeholder('All Zones')
                    ->color('info'),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (TaxExemptionState $state): string => $state->label())
                    ->color(fn (TaxExemptionState $state): string => $state->color()),

                TextColumn::make('starts_at')
                    ->label('Valid From')
                    ->date('d M Y')
                    ->sortable()
                    ->placeholder('—'),

                TextColumn::make('expires_at')
                    ->label('Expires')
                    ->date('d M Y')
                    ->sortable()
                    ->placeholder('Never')
                    ->color(function (TaxExemption $record): string {
                        if (! $record->expires_at) {
                            return 'success';
                        }

                        if ($record->expires_at->isPast()) {
                            return 'danger';
                        }

                        if ($record->expires_at->isBefore(CarbonImmutable::now()->addDays(30))) {
                            return 'warning';
                        }

                        return 'success';
                    })
                    ->icon(function (TaxExemption $record): string {
                        if (! $record->expires_at) {
                            return 'heroicon-o-infinity';
                        }

                        if ($record->expires_at->isPast()) {
                            return 'heroicon-o-x-circle';
                        }

                        if ($record->expires_at->isBefore(CarbonImmutable::now()->addDays(30))) {
                            return 'heroicon-o-exclamation-triangle';
                        }

                        return 'heroicon-o-check-circle';
                    }),
            ])
            ->defaultSort('expires_at', 'asc')
            ->filters([
                SelectFilter::make('tax_zone_id')
                    ->label('Zone')
                    ->relationship(
                        'taxZone',
                        'name',
                        fn (Builder $query): Builder => $query,
                    ),

                SelectFilter::make('status')
                    ->label('Status')
                    ->options(fn (): array => TaxExemptionState::options()),

                Filter::make('expiring_soon')
                    ->label('Expiring in 30 days')
                    ->query(
                        function (Builder $query): Builder {
                            /** @var Builder<TaxExemption> $query */
                            return $query->expiringWithin(30);
                        }
                    )
                    ->toggle(),

                Filter::make('expired')
                    ->label('Expired')
                    ->query(
                        fn ($query) => $query
                            ->whereNotNull('expires_at')
                            ->where('expires_at', '<', CarbonImmutable::now())
                    )
                    ->toggle(),
            ])
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make()
                        ->authorize(fn (?TaxExemption $record = null): bool => FilamentTaxAuthz::recordOrPermission('view', $record, PermissionKey::forModel(TaxExemption::class, 'view'))),
                    EditAction::make()
                        ->authorize(fn (?TaxExemption $record = null): bool => FilamentTaxAuthz::recordOrPermission('update', $record, PermissionKey::forModel(TaxExemption::class, 'update'))),
                    Action::make('download_certificate')
                        ->authorize(fn (?TaxExemption $record = null): bool => FilamentTaxAuthz::recordOrPermission('download', $record, PermissionKey::forModel(TaxExemption::class, 'download')))
                        ->label('Download Certificate')
                        ->icon(Heroicon::OutlinedArrowDownTray)
                        ->visible(fn (TaxExemption $record): bool => filled($record->document_path))
                        ->action(function (TaxExemption $record): mixed {
                            try {
                                return app(DownloadTaxExemptionCertificateAction::class)->execute($record);
                            } catch (NotFoundHttpException) {
                                Notification::make()
                                    ->title('Certificate document not found')
                                    ->danger()
                                    ->send();

                                return null;
                            }
                        }),
                    Action::make('approve')
                        ->authorize(fn (?TaxExemption $record = null): bool => FilamentTaxAuthz::recordOrPermission('approve', $record, PermissionKey::forModel(TaxExemption::class, 'approve')))
                        ->label('Approve')
                        ->icon(Heroicon::OutlinedCheckBadge)
                        ->color('success')
                        ->visible(fn (TaxExemption $record): bool => $record->isPending() || $record->status instanceof UnderReviewState)
                        ->requiresConfirmation()
                        ->action(function (TaxExemption $record): void {
                            app(ApproveExemptionAction::class)->executeMany([$record->getKey()]);
                        })
                        ->successNotificationTitle('Exemption approved'),
                    Action::make('renew')
                        ->authorize(fn (?TaxExemption $record = null): bool => FilamentTaxAuthz::recordOrPermission('renew', $record, PermissionKey::forModel(TaxExemption::class, 'renew')))
                        ->label('Renew')
                        ->icon(Heroicon::OutlinedArrowPath)
                        ->color('warning')
                        ->visible(fn (TaxExemption $record): bool => $record->isApproved())
                        ->form([
                            DatePicker::make('new_expires_at')
                                ->label('New Expiry Date')
                                ->required()
                                ->native(false)
                                ->after('today'),
                        ])
                        ->action(function (TaxExemption $record, array $data): void {
                            app(RenewTaxExemptionAction::class)->execute($record->getKey(), $data['new_expires_at']);
                        })
                        ->successNotificationTitle('Exemption renewed'),
                    DeleteAction::make()
                        ->authorize(fn (?TaxExemption $record = null): bool => FilamentTaxAuthz::recordOrPermission('delete', $record, PermissionKey::forModel(TaxExemption::class, 'delete')))
                        ->using(function (TaxExemption $record): bool {
                            app(DeleteTaxExemptionsAction::class)->execute([$record->getKey()]);

                            return true;
                        }),
                ]),
            ])
            ->toolbarActions([
                BulkAction::make('approve')
                    ->authorize(fn (): bool => FilamentTaxAuthz::check(PermissionKey::forModel(TaxExemption::class, 'approve')) && OwnerUiScope::canCreate(TaxExemption::class))
                    ->authorizeIndividualRecords('approve')
                    ->label('Approve Selected')
                    ->icon(Heroicon::OutlinedCheckBadge)
                    ->color('success')
                    ->requiresConfirmation()
                    ->action(function ($records): void {
                        app(ApproveExemptionAction::class)->executeMany($records->modelKeys());
                    })
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('reject')
                    ->authorize(fn (): bool => FilamentTaxAuthz::check(PermissionKey::forModel(TaxExemption::class, 'reject')) && OwnerUiScope::canCreate(TaxExemption::class))
                    ->authorizeIndividualRecords('reject')
                    ->label('Reject Selected')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(function ($records): void {
                        app(RejectExemptionAction::class)->executeMany($records->modelKeys(), 'Bulk rejected');
                    })
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('delete')
                    ->authorize(fn (): bool => FilamentTaxAuthz::can('deleteAny', TaxExemption::class))
                    ->authorizeIndividualRecords('delete')
                    ->label('Delete Selected')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(function ($records): void {
                        app(DeleteTaxExemptionsAction::class)->execute($records->modelKeys());
                    })
                    ->deselectRecordsAfterCompletion(),
            ]);
    }
}
