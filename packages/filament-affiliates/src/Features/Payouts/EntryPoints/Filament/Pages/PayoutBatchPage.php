<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Payouts\EntryPoints\Filament\Pages;

use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutAdministration;
use AIArmada\Affiliates\Features\Payouts\Api\ScheduledPayoutSweep;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayoutMethod;
use AIArmada\Affiliates\Features\Payouts\States\FailedPayout;
use AIArmada\Affiliates\Features\Payouts\States\PendingPayout;
use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\CommerceSupport\Authorization\PermissionKey;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\FilamentAffiliates\Features\Payouts\Queries\AuthorizedPayoutSelection;
use AIArmada\FilamentAffiliates\Features\Payouts\Queries\PayoutExportService;
use AIArmada\FilamentAffiliates\Support\AffiliateGate;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\ViewAction;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

final class PayoutBatchPage extends Page implements HasForms, HasTable
{
    use InteractsWithForms;
    use InteractsWithTable;

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $navigationLabel = 'Payout Batch';

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-affiliates.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return config('filament-affiliates.pages.navigation_sort.payout_batch', 12);
    }

    public static function canAccess(): bool
    {
        return FilamentGate::allows('payout', Affiliate::class);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    /** @var view-string */
    protected string $view = 'filament-affiliates::pages.payout-batch';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('export_settlement')
                ->label('Export settlement CSV')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->form([
                    Forms\Components\DatePicker::make('from')
                        ->label('From')
                        ->nullable(),
                    Forms\Components\DatePicker::make('to')
                        ->label('To')
                        ->nullable(),
                ])
                ->action(fn (array $data) => app(PayoutExportService::class)->downloadSettlementCsv(
                    $data['from'] ?? null,
                    $data['to'] ?? null,
                )),

            Action::make('scheduled_sweep')
                ->label('Scheduled sweep')
                ->icon('heroicon-o-play')
                ->color('warning')
                ->authorize(fn (): bool => FilamentGate::allows('payout', Affiliate::class))
                ->form([
                    Forms\Components\Toggle::make('dry_run')
                        ->label('Dry run (preview only)')
                        ->default(true),

                    Forms\Components\TextInput::make('affiliate_id')
                        ->label('Affiliate ID (optional)')
                        ->nullable(),

                    Forms\Components\TextInput::make('min_amount')
                        ->label('Minimum floor (minor units, optional)')
                        ->numeric()
                        ->minValue(0)
                        ->nullable()
                        ->helperText('Applied in each balance currency. Blank means any positive balance.'),
                ])
                ->requiresConfirmation()
                ->modalHeading('Run scheduled payout sweep')
                ->modalDescription('Atomically claims scheduled payouts for eligible balances in the current owner scope. Dry runs change nothing.')
                ->action(function (array $data): void {
                    $dryRun = (bool) ($data['dry_run'] ?? true);
                    $minimum = isset($data['min_amount']) && $data['min_amount'] !== ''
                        ? max(0, (int) $data['min_amount'])
                        : 0;

                    $summary = app(ScheduledPayoutSweep::class)->sweep(
                        $dryRun,
                        is_string($data['affiliate_id'] ?? null) ? $data['affiliate_id'] : null,
                        $minimum,
                    );

                    Notification::make()
                        ->title($dryRun ? 'Sweep dry run complete' : 'Scheduled sweep complete')
                        ->body("Processed: {$summary['processed']}, Skipped: {$summary['skipped']}, Errors: {$summary['errors']}")
                        ->send();
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(
                AffiliatePayout::query()
                    ->where('status', PendingPayout::value())
                    ->whereHas('payee', static function ($query): void {
                        $query->whereCommercialPurpose();
                    })
                    ->with('payee')
                    ->addSelect([
                        'payout_method_type' => AffiliatePayoutMethod::query()
                            ->withoutGlobalScope('affiliate_owner')
                            ->select('type')
                            ->whereColumn('affiliate_id', (new AffiliatePayout)->qualifyColumn('payee_id'))
                            ->where('is_default', true)
                            ->orderBy('id')
                            ->limit(1),
                    ])
                    ->latest()
            )
            ->columns([
                Tables\Columns\TextColumn::make('payee.code')
                    ->label('Affiliate')
                    ->searchable()
                    ->sortable(),

                Tables\Columns\TextColumn::make('payee.name')
                    ->label('Name')
                    ->searchable(),

                Tables\Columns\TextColumn::make('total_minor')
                    ->label('Amount')
                    ->formatStateUsing(fn ($state, $record): string => MoneyFormatter::formatMinor((int) $state, $record->currency ?? 'MYR'))
                    ->sortable(),

                Tables\Columns\TextColumn::make('payout_method')
                    ->label('Method')
                    ->badge()
                    ->getStateUsing(function (AffiliatePayout $record): string {
                        $method = $record->getAttribute('payout_method_type');

                        return is_string($method) && $method !== '' ? $method : '—';
                    }),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Requested')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('currency')
                    ->options(fn () => AffiliatePayout::query()
                        ->distinct()
                        ->pluck('currency', 'currency')
                        ->toArray()),
            ])
            ->actions([
                Action::make('process')
                    ->label('Process')
                    ->icon('heroicon-o-arrow-right-circle')
                    ->color('success')
                    ->requiresConfirmation()
                    ->authorize(fn (?AffiliatePayout $record = null): bool => AffiliateGate::recordOrPermission('update', AffiliatePayout::class, $record))
                    ->action(function (AffiliatePayout $record): void {
                        Gate::authorize('update', $record);

                        $payout = OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled
                            ? OwnerWriteGuard::findOrFailForOwner(AffiliatePayout::class, $record->getKey())
                            : AffiliatePayout::query()->whereKey($record->getKey())->firstOrFail();

                        $result = app(PayoutAdministration::class)->process((string) $payout->getKey());

                        if ($result->success) {
                            Notification::make()
                                ->success()
                                ->title('Payout processed')
                                ->body('External reference: ' . ($result->externalReference ?? '—'))
                                ->send();
                        } else {
                            Notification::make()
                                ->danger()
                                ->title('Payout failed')
                                ->body($result->failureReason ?? 'Unknown error')
                                ->send();
                        }
                    }),

                Action::make('reject')
                    ->label('Reject')
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->authorize(fn (?AffiliatePayout $record = null): bool => AffiliateGate::recordOrPermission('update', AffiliatePayout::class, $record))
                    ->form([
                        Forms\Components\Textarea::make('reason')
                            ->label('Rejection Reason')
                            ->required(),
                    ])
                    ->action(function (AffiliatePayout $record, array $data): void {
                        Gate::authorize('update', $record);

                        $payout = OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled
                            ? OwnerWriteGuard::findOrFailForOwner(AffiliatePayout::class, $record->getKey())
                            : AffiliatePayout::query()->whereKey($record->getKey())->firstOrFail();

                        app(PayoutAdministration::class)->updateStatus(
                            (string) $payout->getKey(),
                            FailedPayout::value(),
                            $data['reason'],
                            retainNote: true,
                        );

                        Notification::make()
                            ->warning()
                            ->title('Payout rejected')
                            ->send();
                    }),

                ViewAction::make(),
            ])
            ->bulkActions([
                BulkAction::make('batch_process')
                    ->label('Process All Selected')
                    ->icon('heroicon-o-arrow-right-circle')
                    ->color('success')
                    ->requiresConfirmation()
                    ->authorize(fn (): bool => FilamentGate::allows(PermissionKey::forModel(AffiliatePayout::class, 'update')))
                    ->authorizeIndividualRecords('update')
                    ->action(function (Collection $records): void {
                        $success = 0;
                        $failed = 0;

                        foreach (app(AuthorizedPayoutSelection::class)->resolve($records) as $payout) {

                            $result = app(PayoutAdministration::class)->process((string) $payout->getKey());

                            if ($result->success) {
                                $success++;
                            } else {
                                $failed++;
                            }
                        }

                        Notification::make()
                            ->title('Batch processing complete')
                            ->body("Processed: {$success}, Failed: {$failed}")
                            ->send();
                    }),
            ]);
    }

    public function getViewData(): array
    {
        $pendingByCurrency = AffiliatePayout::query()
            ->where('status', PendingPayout::value())
            ->selectRaw('currency, SUM(total_minor) as total, COUNT(*) as count')
            ->groupBy('currency')
            ->get();

        return [
            'pendingCount' => (int) $pendingByCurrency->sum(fn (AffiliatePayout $row): int => (int) $row->getAttribute('count')),
            'pendingByCurrency' => $pendingByCurrency,
        ];
    }
}
