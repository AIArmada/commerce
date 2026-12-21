<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Payouts\EntryPoints\Filament\Resources\AffiliatePayoutResource\Tables;

use AIArmada\Affiliates\Exceptions\PayoutCompletionBlockedException;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutAdministration;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutReconciliation;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\Affiliates\Features\Payouts\States\CompletedPayout;
use AIArmada\Affiliates\Features\Payouts\States\FailedPayout;
use AIArmada\Affiliates\Features\Payouts\States\PayoutStatus;
use AIArmada\Affiliates\Features\Payouts\States\ProcessingPayout;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\FilamentAffiliates\Features\Payouts\EntryPoints\Filament\Resources\AffiliatePayoutResource;
use AIArmada\FilamentAffiliates\Features\Payouts\Queries\PayoutExportService;
use AIArmada\FilamentAffiliates\Support\AffiliateGate;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;

final class AffiliatePayoutsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('reference')
                    ->label('Reference')
                    ->copyable()
                    ->icon(Heroicon::OutlinedIdentification)
                    ->searchable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (PayoutStatus | string $state): string => PayoutStatus::fromString($state)->color())
                    ->formatStateUsing(fn (PayoutStatus | string $state): string => PayoutStatus::fromString($state)->label())
                    ->sortable(),
                TextColumn::make('total_minor')
                    ->label('Total')
                    ->formatStateUsing(fn (AffiliatePayout $record): string => MoneyFormatter::formatMinor($record->total_minor, $record->currency))
                    ->badge()
                    ->color('primary')
                    ->sortable(),
                TextColumn::make('conversion_count')
                    ->label('Conversions')
                    ->badge()
                    ->color('info'),
                TextColumn::make('paid_at')
                    ->label('Paid At')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')->options(PayoutStatus::options()),
            ])
            ->actions([
                Action::make('view')
                    ->label('View')
                    ->icon(Heroicon::OutlinedEye)
                    ->url(fn (AffiliatePayout $record): string => AffiliatePayoutResource::getUrl('view', ['record' => $record])),
                Action::make('mark_paid')
                    ->label('Verify Settlement')
                    ->icon(Heroicon::OutlinedCheck)
                    ->color('success')
                    ->schema([
                        TextInput::make('reference')
                            ->label('Payment lookup reference')
                            ->maxLength(160)
                            ->helperText('Optional for an unsubmitted payout. A reference alone is not payment confirmation.'),
                    ])
                    ->requiresConfirmation()
                    ->authorize(fn (?AffiliatePayout $record = null): bool => AffiliateGate::recordOrPermission('update', AffiliatePayout::class, $record))
                    ->visible(fn (AffiliatePayout $record): bool => $record->status->canTransitionTo(CompletedPayout::class))
                    ->action(function (AffiliatePayout $record, array $data): void {
                        $reference = $data['reference'] ?? null;
                        self::markCompleted($record, is_string($reference) && mb_trim($reference) !== '' ? mb_trim($reference) : null);
                    }),
                Action::make('queue')
                    ->label('Mark Processing')
                    ->icon(Heroicon::OutlinedClock)
                    ->color('warning')
                    ->requiresConfirmation()
                    ->authorize(fn (?AffiliatePayout $record = null): bool => AffiliateGate::recordOrPermission('update', AffiliatePayout::class, $record))
                    ->visible(fn (AffiliatePayout $record): bool => $record->status->canTransitionTo(ProcessingPayout::class))
                    ->action(function (AffiliatePayout $record): void {
                        Gate::authorize('update', $record);

                        $payout = OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled
                            ? OwnerWriteGuard::findOrFailForOwner(AffiliatePayout::class, $record->getKey())
                            : AffiliatePayout::query()->whereKey($record->getKey())->firstOrFail();

                        app(PayoutAdministration::class)->updateStatus((string) $payout->getKey(), ProcessingPayout::value());
                    }),
                Action::make('fail')
                    ->label('Mark Failed')
                    ->icon(Heroicon::OutlinedXMark)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->authorize(fn (?AffiliatePayout $record = null): bool => AffiliateGate::recordOrPermission('update', AffiliatePayout::class, $record))
                    ->visible(fn (AffiliatePayout $record): bool => $record->status->canTransitionTo(FailedPayout::class))
                    ->action(function (AffiliatePayout $record): void {
                        Gate::authorize('update', $record);

                        $payout = OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled
                            ? OwnerWriteGuard::findOrFailForOwner(AffiliatePayout::class, $record->getKey())
                            : AffiliatePayout::query()->whereKey($record->getKey())->firstOrFail();

                        app(PayoutAdministration::class)->updateStatus((string) $payout->getKey(), FailedPayout::value());
                    }),
                Action::make('export')
                    ->label('Export CSV')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->color('primary')
                    ->authorize(fn (?AffiliatePayout $record = null): bool => AffiliateGate::recordOrPermission('export', AffiliatePayout::class, $record))
                    ->action(function (AffiliatePayout $record) {
                        Gate::authorize('export', $record);

                        $payout = OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled
            ? OwnerWriteGuard::findOrFailForOwner(AffiliatePayout::class, $record->getKey())
            : AffiliatePayout::query()->whereKey($record->getKey())->firstOrFail();

                        return app(PayoutExportService::class)->downloadCsv($payout);
                    }),
            ])
            ->bulkActions([]);
    }

    /**
     * Complete a payout from the Mark Completed row action.
     *
     * Completion-gate refusals surface as a danger notification
     * carrying the gate message instead of a raw exception.
     */
    public static function markCompleted(AffiliatePayout $record, ?string $reference = null): void
    {
        Gate::authorize('update', $record);

        $payout = OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled
            ? OwnerWriteGuard::findOrFailForOwner(AffiliatePayout::class, $record->getKey())
            : AffiliatePayout::query()->whereKey($record->getKey())->firstOrFail();

        try {
            $reference ??= $payout->external_reference;
            if ($reference === null) {
                app(PayoutAdministration::class)->updateStatus((string) $payout->getKey(), CompletedPayout::value());
            } elseif (! app(PayoutReconciliation::class)->reconcile((string) $payout->getKey(), CompletedPayout::value(), ['reference' => $reference])) {
                throw new PayoutCompletionBlockedException('Settlement was not verified or the payout is not eligible for reconciliation.');
            }
        } catch (PayoutCompletionBlockedException $exception) {
            Notification::make()
                ->danger()
                ->title('Payout cannot be completed')
                ->body($exception->getMessage())
                ->send();
        }
    }
}
