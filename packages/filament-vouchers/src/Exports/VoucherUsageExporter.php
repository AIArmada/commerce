<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Exports;

use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\FilamentVouchers\Support\AffiliateReportingContextResolver;
use AIArmada\Vouchers\Features\Lifecycle\Api\LifecycleApi;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class VoucherUsageExporter extends Exporter
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(LifecycleApi::class)->voucherUsageModelClass()());
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public static function modifyQuery(Builder $query): Builder
    {
        $query->with(['voucher', 'redeemedBy']);

        if (! OwnerScopeConfigFactory::fromConfig('vouchers.owner')->enabled) {
            return $query;
        }

        return $query->whereIn('voucher_id', app(LifecycleApi::class)->visibleVoucherIds());
    }

    /**
     * @return array<int, ExportColumn>
     */
    public static function getColumns(): array
    {
        $affiliateReporting = app(AffiliateReportingContextResolver::class);

        $contexts = [];
        $orderIds = [];
        $orderNumbers = [];

        $resolve = function (Model $record) use (&$contexts, $affiliateReporting): array {
            $key = (string) $record->getKey();

            return $contexts[$key] ??= $affiliateReporting->resolve($record);
        };

        $orderId = function (Model $record) use (&$orderIds, $affiliateReporting): ?string {
            $key = (string) $record->getKey();

            if (! array_key_exists($key, $orderIds)) {
                $orderIds[$key] = $affiliateReporting->orderId($record);
            }

            return $orderIds[$key];
        };

        $orderNumber = function (Model $record) use (&$orderNumbers, $affiliateReporting): ?string {
            $key = (string) $record->getKey();

            if (! array_key_exists($key, $orderNumbers)) {
                $orderNumbers[$key] = $affiliateReporting->orderNumber($record);
            }

            return $orderNumbers[$key];
        };

        return [
            ExportColumn::make('id')
                ->label('Usage ID'),

            ExportColumn::make('used_at')
                ->label('Redeemed At'),

            ExportColumn::make('voucher_code')
                ->label('Voucher Code')
                ->state(fn (Model $record): string => ($voucher = $record->getRelationValue('voucher')) instanceof Model ? (string) ($voucher->getAttribute('code') ?? '') : ''),

            ExportColumn::make('channel')
                ->label('Channel'),

            ExportColumn::make('discount_amount')
                ->label('Discount (minor)'),

            ExportColumn::make('currency')
                ->label('Currency'),

            ExportColumn::make('user_identifier')
                ->label('User'),

            ExportColumn::make('order_id')
                ->label('Order ID')
                ->state(fn (Model $record): ?string => $orderId($record)),

            ExportColumn::make('order_number')
                ->label('Order Number')
                ->state(fn (Model $record): ?string => $orderNumber($record)),

            ExportColumn::make('affiliate_code')
                ->label('Affiliate Code')
                ->state(fn (Model $record): ?string => $resolve($record)['affiliate_code']),

            ExportColumn::make('affiliate_name')
                ->label('Affiliate Name')
                ->state(fn (Model $record): ?string => $resolve($record)['affiliate_name']),

            ExportColumn::make('affiliate_source')
                ->label('Source')
                ->state(fn (Model $record): ?string => $resolve($record)['source']),

            ExportColumn::make('affiliate_medium')
                ->label('Medium')
                ->state(fn (Model $record): ?string => $resolve($record)['medium']),

            ExportColumn::make('affiliate_campaign')
                ->label('Campaign')
                ->state(fn (Model $record): ?string => $resolve($record)['campaign']),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'Your voucher usage export has completed and ' . number_format($export->successful_rows) . ' ' . str('row')->plural($export->successful_rows) . ' exported.';

        if ($failedRowsCount = $export->getFailedRowsCount()) {
            $body .= ' ' . number_format($failedRowsCount) . ' ' . str('row')->plural($failedRowsCount) . ' failed to export.';
        }

        return $body;
    }
}
