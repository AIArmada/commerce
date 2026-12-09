<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Portal\EntryPoints\Filament\Pages;

use AIArmada\Affiliates\Enums\PayoutStatus as PayoutStatusEnum;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutAdministration;
use AIArmada\FilamentAffiliates\Features\Portal\EntryPoints\Filament\Concerns\PortalPage;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class PortalPayouts extends PortalPage implements HasTable
{
    use InteractsWithTable;

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedBanknotes;

    /** @var view-string */
    protected string $view = 'filament-affiliates::pages.portal.payouts';

    public static function getNavigationLabel(): string
    {
        return __('Payouts');
    }

    public function getTitle(): string | Htmlable
    {
        return __('Payout History');
    }

    public function table(Table $table): Table
    {
        /** @var class-string<Model> $payoutClass */
        $payoutClass = app(PayoutAdministration::class)->payoutModelClass();

        $affiliate = $this->getAffiliate();

        return $table
            ->query(
                $payoutClass::query()
                    ->when($affiliate, fn (Builder $query) => $query
                        ->where('payee_type', $affiliate?->getMorphClass())
                        ->where('payee_id', $affiliate?->getKey()))
                    ->when(! $affiliate, fn (Builder $query) => $query->whereRaw('1 = 0'))
            )
            ->columns([
                TextColumn::make('created_at')
                    ->label(__('Date'))
                    ->dateTime()
                    ->sortable(),

                TextColumn::make('reference')
                    ->label(__('Reference'))
                    ->searchable(),

                TextColumn::make('total_minor')
                    ->label(__('Amount'))
                    ->formatStateUsing(fn ($state, Model $record): string => $this->formatAmount((int) $state, (string) $record->getAttribute('currency')))
                    ->sortable(),

                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->color(fn (string | BackedEnum $state): string => app(PayoutAdministration::class)->payoutStatusColor(
                        $state instanceof BackedEnum ? (string) $state->value : $state
                    )),

                TextColumn::make('paid_at')
                    ->label(__('Paid At'))
                    ->dateTime()
                    ->placeholder('-'),
            ])
            ->defaultSort('created_at', 'desc')
            ->paginated([10, 25, 50]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getViewData(): array
    {
        $affiliate = $this->getAffiliate();
        /** @var array<string, int> $totalPaid */
        $totalPaid = [];

        if ($affiliate) {
            /** @var class-string<Model> $payoutClass */
            $payoutClass = app(PayoutAdministration::class)->payoutModelClass();

            $rows = $payoutClass::query()
                ->where('payee_type', $affiliate->getMorphClass())
                ->where('payee_id', $affiliate->getKey())
                ->where('status', PayoutStatusEnum::Completed->value)
                ->selectRaw('currency as ccy, SUM(total_minor) as total')
                ->groupBy('currency')
                ->pluck('total', 'ccy');

            foreach ($rows as $code => $total) {
                $key = mb_strtoupper((string) $code);
                $totalPaid[$key] = ($totalPaid[$key] ?? 0) + (int) $total;
            }

            ksort($totalPaid);
        }

        return [
            'hasAffiliate' => $this->hasAffiliate(),
            'totalPaid' => $totalPaid,
            'availableEarnings' => $this->getAvailableEarnings(),
            'pendingEarnings' => $this->getPendingEarnings(),
        ];
    }
}
