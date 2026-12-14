<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Queries;

use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\Orders\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

final class ResolveLocalOrderLeg
{
    /** @param array<string, mixed> $attribution */
    public function execute(Order $order, array $attribution): ?NetworkConversionLeg
    {
        $id = $attribution['leg_id'] ?? null;

        if (! is_string($id) || ! Str::isUuid($id) || $order->paid_at === null) {
            return null;
        }

        $leg = NetworkConversionLeg::query()->withoutGlobalScopes()
            ->whereKey($id)
            ->where('local_order_id', (string) $order->getKey())
            ->first();

        if ($leg === null || $leg->verified_click_id === null
            || $leg->verified_clicked_at === null
            || $leg->event_type !== 'purchase'
            || $leg->external_reference !== (string) ($order->order_number ?? $order->getKey())
            || $leg->revenue_minor !== (int) ($order->grand_total ?? 0)
            || $leg->revenue_currency !== mb_strtoupper((string) $order->currency)
            || ! $leg->occurred_at->equalTo(CarbonImmutable::instance($order->paid_at)->startOfSecond())
            || $leg->affiliate_id !== ($attribution['affiliate_id'] ?? null)
            || $leg->offer_id !== ($attribution['offer_id'] ?? null)
            || $leg->site_id !== ($attribution['site_id'] ?? null)
            || $leg->link_id !== ($attribution['link_id'] ?? null)
            || $leg->verified_click_id !== ($attribution['click_id'] ?? null)) {
            return null;
        }

        return $leg;
    }
}
