<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\EntryPoints\Listeners;

use AIArmada\Affiliates\Features\Conversions\Api\OrderLineRefundReversal;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\RejectedConversion;
use AIArmada\Affiliates\Features\Conversions\States\ReversedConversion;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Orders\Events\OrderRefundRecorded;
use AIArmada\Orders\Models\OrderRefund;
use InvalidArgumentException;

final readonly class ReverseLinesForOrderRefund
{
    public function __construct(private OrderLineRefundReversal $lineRefunds) {}

    public function handle(OrderRefundRecorded $event): void
    {
        $order = $event->order;
        $owner = OwnerContext::fromTypeAndId($event->owner_type, $event->owner_id);

        OwnerContext::withOwner($owner, function () use ($order, $event): void {
            $refund = OrderRefund::query()
                ->where('order_id', $order->getKey())
                ->whereRaw('owner_type IS NOT DISTINCT FROM ?', [$event->owner_type])
                ->whereRaw('owner_id IS NOT DISTINCT FROM ?', [$event->owner_id])
                ->find($event->refundId);

            if ($refund === null) {
                return;
            }

            $metadata = is_array($refund->metadata) ? $refund->metadata : [];
            $rawLines = $metadata['affiliate_lines'] ?? null;

            if (! is_array($rawLines) || $rawLines === []) {
                return;
            }

            $lines = [];

            foreach ($rawLines as $line) {
                if (! is_array($line) || ! is_string($line['order_line_key'] ?? null) || ! is_int($line['quantity'] ?? null)) {
                    throw new InvalidArgumentException('Refund line evidence requires order_line_key and quantity.');
                }

                $lines[] = [
                    'order_line_key' => $line['order_line_key'],
                    'quantity' => $line['quantity'],
                ];
            }

            $conversions = AffiliateConversion::query()
                ->forOwner(includeGlobal: true)
                ->where('metadata->native_order_commission', true)
                ->where('metadata->order_id', (string) $order->getKey())
                ->whereRaw("metadata->>'native_order_owner_type' IS NOT DISTINCT FROM ?", [$event->owner_type])
                ->whereRaw("metadata->>'native_order_owner_id' IS NOT DISTINCT FROM ?", [$event->owner_id === null ? null : (string) $event->owner_id])
                ->whereNull('parent_conversion_id')
                ->whereIn('conversion_type', ['purchase', 'renewal', 'recurring', 'subscription_renewal'])
                ->whereNotIn('status', [RejectedConversion::value(), ReversedConversion::value()])
                ->get();

            foreach ($conversions as $conversion) {
                if ($conversion->lines()->count() === 0) {
                    continue;
                }

                $conversionOwner = OwnerContext::fromTypeAndId($conversion->owner_type, $conversion->owner_id);
                OwnerContext::withOwner($conversionOwner, fn () => $this->lineRefunds->reverseLines((string) $conversion->getKey(), $lines, 'order-refund:' . $event->refundId));
            }
        });
    }
}
