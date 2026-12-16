<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\EntryPoints\Listeners;

use AIArmada\Affiliates\Features\Attribution\Api\AttributionDecision;
use AIArmada\Affiliates\Features\Conversions\Api\CartConversionRecording;
use AIArmada\Affiliates\Features\Conversions\Api\OrderCommissionPipeline;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Cart\Runtime\CartManagerInterface;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleParser;
use AIArmada\Orders\Contracts\OrderMetadataWriter;
use AIArmada\Orders\Events\CommissionAttributionRequired;
use AIArmada\Orders\Models\Order;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * Optional orders integration for affiliates.
 *
 * The affiliates core model is reference-neutral. This listener adapts an
 * orders event into the canonical payload expected by recordConversion().
 *
 * Cross-system winner rule (order metadata protocol, no cross-package
 * imports — keys are plain strings both sides document):
 *
 * - `network_touch_at`: ISO instant of the network touch, explicit null
 *   when the network abstained, key absent when no network ran.
 * - `engine_touch_at`: the engine attribution's `last_referred_at`; repeated
 *   referrals refresh the comparison time without changing the first-seen
 *   time. A null value means the engine has no touch. Written by this
 *   listener as an ISO instant.
 * - `attribution_winner`: `network`|`engine`, written by whoever decides.
 *
 * Newest touch wins; ties, malformed timestamps, and missing data resolve
 * to the engine (the merchant's direct relationship wins when indistinct).
 * The loser records nothing — the winner's row plus these markers are the
 * complete audit trail. Alone (no network key), the engine trivially wins.
 */
final readonly class RecordCommissionForOrder implements OrderCommissionPipeline
{
    public function __construct(
        private CartConversionRecording $recordAffiliateConversion,
        private CartManagerInterface $cartManager,
        private OrderMetadataWriter $orderMetadata,
    ) {}

    public function handle(CommissionAttributionRequired $event): void
    {
        $order = $event->order;
        if ((new AffiliateConversion)->getConnection() !== $order->getConnection()) {
            throw new LogicException('Order and affiliate commission attribution require a shared database connection.');
        }

        $metadata = $order->getAttribute('metadata');
        $metadata = is_array($metadata) ? $metadata : [];
        $reference = $order->order_number ?? $order->id;

        $commissionStrategy = data_get($metadata, 'payment_data.affiliate_commission.strategy');

        if ($commissionStrategy === 'registration_lines') {
            return;
        }

        $networkPresent = array_key_exists('network_touch_at', $metadata);
        $networkTouch = self::parseTouch($metadata['network_touch_at'] ?? null);

        $cartId = $metadata['cart_id'] ?? null;

        try {
            $owner = OwnerTupleParser::fromTypeAndId($order->owner_type, $order->owner_id)
                ->toOwnerModel();
        } catch (InvalidArgumentException $exception) {
            logger()->warning('affiliates.order_commission_skipped_malformed_owner_tuple', [
                'order_id' => $order->id,
                'external_reference' => $reference,
                'owner_type' => $order->owner_type,
                'owner_id' => $order->owner_id,
                'message' => $exception->getMessage(),
            ]);

            return;
        }

        OwnerContext::withOwner($owner, function () use ($cartId, $order, $reference, $networkPresent, $networkTouch): void {
            if (! is_string($cartId) || $cartId === '') {
                $this->writeAbstention($order, $networkPresent, $networkTouch);

                return;
            }

            $cart = $this->cartManager->getById($cartId);

            if ($cart === null || ! $cart->exists()) {
                $this->writeAbstention($order, $networkPresent, $networkTouch);

                return;
            }

            $engineTouch = $this->recordAffiliateConversion->attributionTouchFor($cart)?->startOfSecond();

            $decision = AttributionDecision::resolve($engineTouch, $networkTouch, $networkPresent);
            $this->writeDecision($order, $engineTouch, $decision->winner, $decision->reason);

            if ($decision->winner === 'engine') {
                $this->record($order, $cart, $reference);
            }
        });
    }

    private function record(Order $order, mixed $cart, mixed $reference): void
    {
        $payload = [
            'external_reference' => $reference,
            'conversion_type' => 'purchase',
            'subtotal' => $order->subtotal,
            'total' => $order->grand_total,
            'commission_currency' => $order->currency,
            'metadata' => [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
            ],
            'occurred_at' => $order->paid_at ?? CarbonImmutable::now(),
        ];

        if ((bool) config('affiliates.commissions.line_pricing.enabled', true)) {
            $lines = $this->orderLines($order);

            if ($lines !== []) {
                $payload['lines'] = $lines;
                $payload['order_discount_minor'] = (int) $order->discount_total;
                $payload['order_shipping_minor'] = (int) $order->shipping_total;
            }
        }

        $this->recordAffiliateConversion->record($cart, $payload);
    }

    /** @return list<array<string, mixed>> */
    private function orderLines(Order $order): array
    {
        $items = $order->items;

        if ($items === null || $items->isEmpty()) {
            return [];
        }

        $lines = [];

        foreach ($items as $item) {
            $metadata = is_array($item->metadata) ? $item->metadata : [];
            $options = is_array($item->options) ? $item->options : [];

            $lines[] = [
                'key' => (string) $item->getKey(),
                'sku' => $item->sku,
                'purchasable_type' => $item->purchasable_type,
                'purchasable_id' => $item->purchasable_id !== null ? (string) $item->purchasable_id : null,
                'category' => $metadata['category'] ?? $options['category'] ?? null,
                'quantity' => (int) $item->quantity,
                'unit_price_minor' => (int) $item->unit_price,
                'discount_minor' => (int) $item->discount_amount,
                'tax_minor' => (int) $item->tax_amount,
                'net_revenue_minor' => $metadata['affiliate_net_revenue_minor'] ?? null,
                'margin_minor' => $metadata['affiliate_margin_minor'] ?? null,
            ];
        }

        return $lines;
    }

    private static function parseTouch(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    private function writeAbstention(Order $order, bool $networkPresent, ?CarbonImmutable $networkTouch): void
    {
        if (! $networkPresent) {
            return;
        }

        $decision = AttributionDecision::resolve(null, $networkTouch, $networkPresent);
        $this->writeDecision($order, null, $decision->winner, $decision->reason);
    }

    private function writeDecision(Order $order, ?CarbonImmutable $engineTouch, ?string $winner, string $reason): void
    {
        $this->orderMetadata->merge((string) $order->getKey(), [
            'engine_touch_at' => $engineTouch?->toIso8601String(),
            'attribution_winner' => $winner,
            'attribution_decision_reason' => $reason,
        ]);
        $order->refresh();
    }
}
