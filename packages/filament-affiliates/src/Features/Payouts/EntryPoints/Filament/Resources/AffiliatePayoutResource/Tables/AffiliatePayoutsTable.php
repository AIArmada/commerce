<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Payouts\EntryPoints\Filament\Resources\AffiliatePayoutResource\Tables;

use AIArmada\Affiliates\Enums\PayoutStatus as PayoutStatusEnum;
use AIArmada\Affiliates\Exceptions\PayoutCompletionBlockedException;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutAdministration;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\FilamentAffiliates\Features\Payouts\EntryPoints\Filament\Resources\AffiliatePayoutResource;
use AIArmada\FilamentAffiliates\Features\Payouts\Queries\PayoutExportService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Stringable;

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
                    ->color(fn (mixed $state): string => app(PayoutAdministration::class)->payoutStatusColor(self::statusString($state)))
                    ->formatStateUsing(fn (mixed $state): string => app(PayoutAdministration::class)->payoutStatusLabel(self::statusString($state)))
                    ->sortable(),
                TextColumn::make('total_minor')
                    ->label('Total')
                    ->formatStateUsing(fn (Model $record): string => MoneyFormatter::formatMinor((int) $record->getAttribute('total_minor'), (string) $record->getAttribute('currency')))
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
                SelectFilter::make('status')->options(app(PayoutAdministration::class)->payoutStatusOptions()),
            ])
            ->actions([
                Action::make('view')
                    ->label('View')
                    ->icon(Heroicon::OutlinedEye)
                    ->url(fn (Model $record): string => AffiliatePayoutResource::getUrl('view', ['record' => $record])),
                Action::make('mark_paid')
                    ->label('Mark Completed')
                    ->icon(Heroicon::OutlinedCheck)
                    ->color('success')
                    ->requiresConfirmation()
                    ->authorize(fn (): bool => (Filament::auth()->user() ?? auth()->user())?->can('affiliates.payout.update') ?? false)
                    ->visible(fn (Model $record): bool => app(PayoutAdministration::class)->payoutCanTransitionTo(self::statusString($record->getAttribute('status')), PayoutStatusEnum::Completed->value))
                    ->action(function (Model $record): void {
                        self::markCompleted($record);
                    }),
                Action::make('queue')
                    ->label('Mark Processing')
                    ->icon(Heroicon::OutlinedClock)
                    ->color('warning')
                    ->requiresConfirmation()
                    ->authorize(fn (): bool => (Filament::auth()->user() ?? auth()->user())?->can('affiliates.payout.update') ?? false)
                    ->visible(fn (Model $record): bool => app(PayoutAdministration::class)->payoutCanTransitionTo(self::statusString($record->getAttribute('status')), PayoutStatusEnum::Processing->value))
                    ->action(function (Model $record): void {
                        Gate::authorize('update', $record);

                        app(PayoutAdministration::class)->updateStatus((string) $record->getKey(), PayoutStatusEnum::Processing->value);
                    }),
                Action::make('fail')
                    ->label('Mark Failed')
                    ->icon(Heroicon::OutlinedXMark)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->authorize(fn (): bool => (Filament::auth()->user() ?? auth()->user())?->can('affiliates.payout.update') ?? false)
                    ->visible(fn (Model $record): bool => app(PayoutAdministration::class)->payoutCanTransitionTo(self::statusString($record->getAttribute('status')), PayoutStatusEnum::Failed->value))
                    ->action(function (Model $record): void {
                        Gate::authorize('update', $record);

                        app(PayoutAdministration::class)->updateStatus((string) $record->getKey(), PayoutStatusEnum::Failed->value);
                    }),
                Action::make('export')
                    ->label('Export CSV')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->color('primary')
                    ->authorize(fn (): bool => (Filament::auth()->user() ?? auth()->user())?->can('affiliates.payout.export') ?? false)
                    ->action(function (Model $record) {
                        Gate::authorize('export', $record);

                        $payoutClass = AffiliatePayoutResource::getModel();
                        $payout = OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled
                            ? OwnerWriteGuard::findOrFailForOwner($payoutClass, $record->getKey())
                            : $payoutClass::query()->whereKey($record->getKey())->firstOrFail();

                        return app(PayoutExportService::class)->downloadCsv($payout);
                    }),
            ])
            ->bulkActions([]);
    }

    public static function markCompleted(Model $record): void
    {
        Gate::authorize('update', $record);

        try {
            app(PayoutAdministration::class)->updateStatus((string) $record->getKey(), PayoutStatusEnum::Completed->value);
        } catch (PayoutCompletionBlockedException $exception) {
            Notification::make()
                ->danger()
                ->title('Payout cannot be completed')
                ->body($exception->getMessage())
                ->send();
        }
    }

    public static function statusString(mixed $state): string
    {
        if ($state instanceof BackedEnum) {
            return (string) $state->value;
        }

        return is_scalar($state) ? (string) $state : ($state instanceof Stringable ? (string) $state : '');
    }
}
