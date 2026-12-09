<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Payouts\EntryPoints\Filament\Widgets;

use AIArmada\Affiliates\Enums\PayoutStatus as PayoutStatusEnum;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionAdministration;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutAdministration;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\FilamentAffiliates\Features\Payouts\EntryPoints\Filament\Resources\AffiliatePayoutResource;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use LogicException;
use Stringable;

final class PayoutQueueWidget extends BaseWidget
{
    public static function canView(): bool
    {
        return AffiliatePayoutResource::canViewAny();
    }

    protected static ?int $sort = 4;

    protected int | string | array $columnSpan = 'full';

    protected ?string $pollingInterval = '60s';

    protected static ?string $heading = 'Pending Payouts';

    public function table(Table $table): Table
    {
        /** @var class-string<Model> $payoutClass */
        $payoutClass = app(PayoutAdministration::class)->payoutModelClass();

        /** @var class-string<Model> $conversionClass */
        $conversionClass = app(ConversionAdministration::class)->conversionModelClass();
        $payout = new $payoutClass;
        $conversion = new $conversionClass;

        if ($payout->getConnection() !== $conversion->getConnection()) {
            throw new LogicException('Payout queue requires a shared database connection.');
        }

        $count = OwnerUiScope::apply($conversionClass::query(), includeGlobal: true)
            ->whereColumn($conversion->qualifyColumn('affiliate_payout_id'), $payout->qualifyColumn('id'))
            ->selectRaw('COUNT(*)');

        if (OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
            foreach (['owner_type', 'owner_id'] as $column) {
                $left = $conversion->qualifyColumn($column);
                $right = $payout->qualifyColumn($column);
                $count->where(static fn ($query) => $query->whereColumn($left, $right)
                    ->orWhere(static fn ($query) => $query->whereNull($left)->whereNull($right)));
            }
        }

        return $table
            ->query(
                $payoutClass::query()
                    ->with('payee')
                    ->addSelect(['conversions_count' => $count])
                    ->whereIn('status', [PayoutStatusEnum::Pending->value, PayoutStatusEnum::Processing->value])
                    ->whereHas('payee', static function ($query): void {
                        $query->whereCommercialPurpose();
                    })
                    ->orderBy('scheduled_at')
                    ->limit(10)
            )
            ->columns([
                Tables\Columns\TextColumn::make('scheduled_at')
                    ->label('Scheduled')
                    ->date()
                    ->sortable(),

                Tables\Columns\TextColumn::make('payee.name')
                    ->label('Affiliate')
                    ->searchable(),

                Tables\Columns\TextColumn::make('total_minor')
                    ->label('Amount')
                    ->formatStateUsing(fn (Model $record): string => MoneyFormatter::formatMinor((int) $record->getAttribute('total_minor'), (string) $record->getAttribute('currency')))
                    ->sortable(),

                Tables\Columns\BadgeColumn::make('status')
                    ->colors([
                        'warning' => PayoutStatusEnum::Pending->value,
                        'info' => PayoutStatusEnum::Processing->value,
                    ]),

                Tables\Columns\TextColumn::make('conversions_count')
                    ->label('Conversions')
                    ->numeric(),
            ])
            ->actions([
                Action::make('process')
                    ->icon('heroicon-o-play')
                    ->color('success')
                    ->requiresConfirmation()
                    ->authorize(fn (): bool => (Filament::auth()->user() ?? auth()->user())?->can('affiliates.payout.update') ?? false)
                    ->visible(fn (Model $record): bool => self::statusString($record->getAttribute('status')) === PayoutStatusEnum::Pending->value)
                    ->action(function (Model $record): void {
                        Gate::authorize('update', $record);

                        $result = app(PayoutAdministration::class)->process((string) $record->getKey());

                        if ($result->success) {
                            Notification::make()
                                ->success()
                                ->title('Payout processed')
                                ->body('External reference: ' . ($result->externalReference ?? '—'))
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->danger()
                            ->title('Payout failed')
                            ->body($result->failureReason ?? 'Unknown error')
                            ->send();
                    }),

                Action::make('view')
                    ->icon('heroicon-o-eye')
                    ->url(fn (Model $record): string => AffiliatePayoutResource::getUrl('view', ['record' => $record])),
            ])
            ->paginated(false)
            ->emptyStateHeading('No pending payouts')
            ->emptyStateDescription('All payouts have been processed.')
            ->emptyStateIcon('heroicon-o-banknotes');
    }

    protected function getTableHeading(): string
    {
        /** @var class-string<Model> $payoutClass */
        $payoutClass = app(PayoutAdministration::class)->payoutModelClass();

        $pendingCount = $payoutClass::query()
            ->whereIn('status', [PayoutStatusEnum::Pending->value, PayoutStatusEnum::Processing->value])
            ->whereHas('payee', static function ($query): void {
                $query->whereCommercialPurpose();
            })
            ->count();

        return "Pending Payouts ({$pendingCount})";
    }

    private static function statusString(mixed $state): string
    {
        if ($state instanceof BackedEnum) {
            return (string) $state->value;
        }

        return is_scalar($state) ? (string) $state : ($state instanceof Stringable ? (string) $state : '');
    }
}
