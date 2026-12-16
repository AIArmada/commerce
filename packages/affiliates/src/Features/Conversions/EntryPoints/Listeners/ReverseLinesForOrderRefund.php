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
        $refund = OrderRefund::query()->find($event->refundId);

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

        $order = $event->order;
        $references = array_values(array_unique(array_filter([
            $order->order_number,
            (string) $order->getKey(),
        ], static fn (?string $value): bool => $value !== null && $value !== '')));

        $owner = OwnerContext::fromTypeAndId($event->owner_type, $event->owner_id);

        OwnerContext::withOwner($owner, function () use ($references, $lines, $event): void {
            $conversions = AffiliateConversion::query()
                ->forOwner(includeGlobal: true)
                ->whereIn('external_reference', $references)
                ->where('conversion_type', 'purchase')
                ->whereNotIn('status', [RejectedConversion::value(), ReversedConversion::value()])
                ->get();

            foreach ($conversions as $conversion) {
                if ($conversion->lines()->count() === 0) {
                    continue;
                }

                $this->lineRefunds->reverseLines((string) $conversion->getKey(), $lines, 'order-refund:' . $event->refundId);
            }
        });
    }
}
