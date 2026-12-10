<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Widgets;

use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRecordOwnerContext;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\FilamentVouchers\Resources\VoucherUsageResource;
use AIArmada\FilamentVouchers\Support\AffiliateReportingContextResolver;
use AIArmada\FilamentVouchers\Support\MoneyHelper;
use AIArmada\Vouchers\Data\VoucherUsageData;
use AIArmada\Vouchers\Features\Lifecycle\Api\LifecycleApi;
use Carbon\CarbonImmutable;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Livewire\Attributes\Lazy;
use Livewire\Attributes\Locked;

#[Lazy]
final class VoucherUsageTimelineWidget extends Widget
{
    public static function canView(): bool
    {
        return VoucherUsageResource::canViewAny();
    }

    use VerifiesRecordOwnerContext;

    #[Locked]
    public ?Model $record = null;

    /** @var view-string */
    protected string $view = 'filament-vouchers::widgets.voucher-usage-timeline';

    protected int | string | array $columnSpan = 'full';

    /**
     * Get timeline events from voucher usage history
     *
     * @return Collection<int, array{
     *     id: string,
     *     type: string,
     *     title: string,
     *     description: string,
     *     timestamp: CarbonImmutable,
     *     timestamp_human: string,
     *     icon: string,
     *     color: string,
     *     details: array<string, mixed>
     * }>
     */
    public function getTimelineEvents(): Collection
    {
        $record = $this->record;

        if ($record === null || ! $this->hasVisibleVoucherRecord()) {
            return collect();
        }

        $affiliateReporting = app(AffiliateReportingContextResolver::class);
        $usages = app(LifecycleApi::class)->usageTimeline((string) $record->getKey(), 50);

        return collect($usages)->map(
            fn (VoucherUsageData $usage): array => $this->buildTimelineEvent($usage, $affiliateReporting)
        );
    }

    /**
     * Get summary statistics
     *
     * @return array{total_redemptions: int, total_savings: string, unique_customers: int}
     */
    public function getSummaryStats(): array
    {
        $record = $this->record;

        if ($record === null || ! $this->hasVisibleVoucherRecord()) {
            return [
                'total_redemptions' => 0,
                'total_savings' => MoneyHelper::formatMoney(0, (string) config('filament-vouchers.default_currency', 'MYR')),
                'unique_customers' => 0,
            ];
        }

        $summary = app(LifecycleApi::class)->usageSummary((string) $record->getKey());

        return [
            'total_redemptions' => $summary['total_redemptions'],
            'total_savings' => MoneyHelper::formatMoney($summary['total_savings_minor'], $summary['currency']),
            'unique_customers' => $summary['unique_customers'],
        ];
    }

    private function hasVisibleVoucherRecord(): bool
    {
        if ($this->record === null) {
            return false;
        }

        $voucherClass = ModelClassGuard::assertModelClass(app(LifecycleApi::class)->voucherModelClass());

        if (! $this->record instanceof $voucherClass) {
            return false;
        }

        return app(LifecycleApi::class)->voucherVisibleToCurrentOwner((string) $this->record->getKey());
    }

    /**
     * Build a timeline event from a usage record
     *
     * @return array{
     *     id: string,
     *     type: string,
     *     title: string,
     *     description: string,
     *     timestamp: CarbonImmutable,
     *     timestamp_human: string,
     *     icon: string,
     *     color: string,
     *     details: array<string, mixed>
     * }
     */
    protected function buildTimelineEvent(VoucherUsageData $usage, AffiliateReportingContextResolver $affiliateReporting): array
    {
        $savings = MoneyHelper::formatMoney($usage->discountAmount, $usage->currency);

        $isManual = $usage->channel === VoucherUsageData::CHANNEL_MANUAL;
        $hasOrder = $usage->isOrderRedemption;

        $title = $hasOrder
            ? 'Redeemed in Order'
            : ($isManual ? 'Manual Redemption' : 'Redeemed');

        $description = "Discount applied: {$savings}";
        $orderNumber = $affiliateReporting->orderNumberData($usage);
        $orderId = $affiliateReporting->orderIdData($usage);

        if ($hasOrder && $orderNumber !== null) {
            $description .= " • Order: {$orderNumber}";
        } elseif ($usage->hasRedeemedBy) {
            $description .= " • Customer: {$this->getCustomerName($usage)}";
        }

        $affiliateContext = $affiliateReporting->resolveData($usage);
        $affiliateLabel = $affiliateReporting->affiliateLabel($affiliateContext);
        $sourceMediumLabel = $affiliateReporting->sourceMediumLabel($affiliateContext);
        $campaign = $affiliateContext['campaign'];

        if ($affiliateLabel !== null) {
            $description .= " • Affiliate: {$affiliateLabel}";
        }

        if ($sourceMediumLabel !== null) {
            $description .= " • Source: {$sourceMediumLabel}";
        }

        if ($campaign !== null) {
            $description .= " • Campaign: {$campaign}";
        }

        $details = [
            'savings' => $savings,
            'currency' => $usage->currency,
            'cart_identifier' => $usage->metadata['cart_identifier'] ?? $usage->cartIdentifier ?? null,
            'user_identifier' => $usage->metadata['user_identifier'] ?? $usage->userIdentifier,
            'channel' => $usage->channel,
            'notes' => $usage->notes,
            'order_id' => $orderId,
            'order_number' => $orderNumber,
            'cart_snapshot' => $usage->metadata['cart_snapshot'] ?? null,
            'metadata' => $usage->metadata,
            'affiliate_code' => $affiliateContext['affiliate_code'],
            'affiliate_name' => $affiliateContext['affiliate_name'],
            'affiliate_source' => $affiliateContext['source'],
            'affiliate_medium' => $affiliateContext['medium'],
            'affiliate_campaign' => $campaign,
            'affiliate_label' => $affiliateLabel,
            'affiliate_source_medium' => $sourceMediumLabel,
        ];

        $cartSnapshot = $usage->metadata['cart_snapshot'] ?? null;

        if ($cartSnapshot !== null) {
            $details['cart_items_count'] = $cartSnapshot['items_count'] ?? null;
            $details['cart_total'] = $cartSnapshot['total'] ?? null;
        }

        if ($usage->metadata) {
            $details['subtotal'] = $usage->metadata['subtotal'] ?? null;
            $details['discount_total'] = $usage->metadata['discount_total'] ?? null;
            $details['grand_total'] = $usage->metadata['grand_total'] ?? null;
        }

        $timestamp = CarbonImmutable::createFromInterface($usage->usedAt);

        return [
            'id' => $usage->id,
            'type' => $hasOrder ? 'order_redemption' : ($isManual ? 'manual_redemption' : 'redemption'),
            'title' => $title,
            'description' => $description,
            'timestamp' => $timestamp,
            'timestamp_human' => $timestamp->diffForHumans(),
            'icon' => $this->getEventIcon($usage),
            'color' => $this->getEventColor($usage),
            'details' => $details,
        ];
    }

    protected function getCustomerName(VoucherUsageData $usage): string
    {
        if (! $usage->hasRedeemedBy) {
            return 'Guest';
        }

        if ($usage->redeemedByName !== null) {
            return $usage->redeemedByName;
        }

        if ($usage->redeemedByEmail !== null) {
            return $usage->redeemedByEmail;
        }

        return $usage->userIdentifier !== '' ? $usage->userIdentifier : 'Guest';
    }

    protected function getEventIcon(VoucherUsageData $usage): string
    {
        if ($usage->isOrderRedemption) {
            return 'heroicon-o-shopping-bag';
        }

        if ($usage->channel === VoucherUsageData::CHANNEL_MANUAL) {
            return 'heroicon-o-hand-raised';
        }

        return 'heroicon-o-check-circle';
    }

    protected function getEventColor(VoucherUsageData $usage): string
    {
        if ($usage->isOrderRedemption) {
            return 'success';
        }

        if ($usage->channel === VoucherUsageData::CHANNEL_MANUAL) {
            return 'info';
        }

        return 'primary';
    }
}
