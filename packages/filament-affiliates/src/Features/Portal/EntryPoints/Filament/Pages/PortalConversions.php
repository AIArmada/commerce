<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Portal\EntryPoints\Filament\Pages;

use AIArmada\Affiliates\Features\Conversions\Api\ConversionAdministration;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionStatisticsReader;
use AIArmada\Affiliates\Features\Upline\Api\UplineApi;
use AIArmada\FilamentAffiliates\Features\Portal\EntryPoints\Filament\Concerns\PortalPage;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;

class PortalConversions extends PortalPage implements HasTable
{
    use InteractsWithTable;

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedChartBar;

    /** @var view-string */
    protected string $view = 'filament-affiliates::pages.portal.conversions';

    public static function getNavigationLabel(): string
    {
        return __('Conversions');
    }

    public function getTitle(): string | Htmlable
    {
        return __('Conversion History');
    }

    public function table(Table $table): Table
    {
        /** @var class-string<Model> $conversionClass */
        $conversionClass = app(ConversionAdministration::class)->conversionModelClass();

        $affiliate = $this->getAffiliate();

        if (! $affiliate) {
            return $table
                ->query($conversionClass::query()->whereNull('id'))
                ->columns([])
                ->emptyStateHeading(__('No affiliate account'))
                ->emptyStateDescription(__('You need an affiliate account to view conversions.'));
        }

        $affiliateId = $affiliate->getKey();

        $affiliateIds = [$affiliateId];

        if (config('affiliates.upline.enabled', false)) {
            $descendantIds = app(UplineApi::class)->descendantIds((string) $affiliateId);

            $affiliateIds = array_values(array_unique(array_merge($affiliateIds, $descendantIds)));
        }

        return $table
            ->query(
                $conversionClass::query()
                    ->whereIn('affiliate_id', $affiliateIds)
            )
            ->columns([
                TextColumn::make('occurred_at')
                    ->label(__('Date'))
                    ->dateTime()
                    ->sortable(),

                TextColumn::make('affiliate_code')
                    ->label(__('Affiliate'))
                    ->searchable()
                    ->sortable()
                    ->visible(fn (): bool => config('affiliates.upline.enabled', false)),

                TextColumn::make('voucher_code')
                    ->label(__('Source'))
                    ->badge()
                    ->getStateUsing(function (Model $record) use ($affiliateId): string {
                        if ((string) $record->getAttribute('affiliate_id') !== (string) $affiliateId) {
                            return __('Upline');
                        }

                        return match (true) {
                            $record->getAttribute('channel') === 'upline' => __('Upline'),
                            $record->getAttribute('voucher_code') !== null => __('Voucher'),
                            default => __('Link'),
                        };
                    })
                    ->color(function (Model $record) use ($affiliateId): string {
                        if ((string) $record->getAttribute('affiliate_id') !== (string) $affiliateId) {
                            return 'success';
                        }

                        return match (true) {
                            $record->getAttribute('channel') === 'upline' => 'warning',
                            $record->getAttribute('voucher_code') !== null => 'info',
                            default => 'gray',
                        };
                    }),

                TextColumn::make('external_reference')
                    ->label(__('Reference'))
                    ->searchable(),

                TextColumn::make('value_minor')
                    ->label(__('Total'))
                    ->formatStateUsing(fn ($state, Model $record): string => $this->formatAmount((int) $state, (string) $record->getAttribute('commission_currency')))
                    ->sortable(),

                TextColumn::make('commission_minor')
                    ->label(__('Commission'))
                    ->formatStateUsing(fn ($state, Model $record): string => $this->formatAmount((int) $state, (string) $record->getAttribute('commission_currency')))
                    ->sortable(),

                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->color(fn (string | BackedEnum $state): string => app(ConversionAdministration::class)->conversionStatusColor(
                        $state instanceof BackedEnum ? (string) $state->value : $state
                    )),
            ])
            ->defaultSort('occurred_at', 'desc')
            ->paginated([10, 25, 50]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getViewData(): array
    {
        $affiliate = $this->getAffiliate();

        $affiliateIds = $affiliate ? [(string) $affiliate->getKey()] : [];

        if ($affiliate && config('affiliates.upline.enabled', false)) {
            $affiliateIds = array_values(array_unique(array_merge(
                $affiliateIds,
                app(UplineApi::class)->descendantIds((string) $affiliate->getKey()),
            )));
        }

        $totalConversions = $affiliate
            ? app(ConversionStatisticsReader::class)->count($affiliateIds, spl_object_id($affiliate->getConnection()))
            : 0;

        return [
            'hasAffiliate' => $this->hasAffiliate(),
            'totalConversions' => $totalConversions,
            'totalEarnings' => $this->getTotalEarnings(),
            'pendingEarnings' => $this->getPendingEarnings(),
        ];
    }
}
