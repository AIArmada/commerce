<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\EntryPoints\Listeners;

use AIArmada\Affiliates\Features\Conversions\Api\CartConversionRecording;
use AIArmada\Cart\Runtime\CartManagerInterface;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleParser;
use AIArmada\Orders\Contracts\OrderMetadataWriter;
use AIArmada\Orders\Events\CommissionAttributionRequired;
use AIArmada\Orders\Models\Order;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Throwable;

final readonly class RecordCommissionForOrder
{
    public function __construct(
        private CartConversionRecording $recordAffiliateConversion,
        private CartManagerInterface $cartManager,
        private OrderMetadataWriter $orderMetadata,
    ) {}

    public function handle(CommissionAttributionRequired $event): void
    {
        $order = $event->order;
        $metadata = $order->metadata ?? [];
        $reference = $order->order_number ?? $order->id;

        if (! is_array($metadata)) {
            $metadata = [];
        }

        $commissionStrategy = data_get($metadata, 'payment_data.affiliate_commission.strategy');

        if ($commissionStrategy === 'registration_lines') {
            return;
        }

        $networkPresent = array_key_exists('network_touch_at', $metadata);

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

        OwnerContext::withOwner($owner, function () use ($cartId, $order, $reference, $metadata, $networkPresent): void {
            if (! is_string($cartId) || $cartId === '') {
                $this->writeAbstention($order, $networkPresent);

                return;
            }

            $cart = $this->cartManager->getById($cartId);

            if ($cart === null || ! $cart->exists()) {
                $this->writeAbstention($order, $networkPresent);

                return;
            }

            $engineTouch = $this->recordAffiliateConversion->attributionTouchFor($cart);

            if ($engineTouch === null) {
                $this->writeDecision($order, null, $networkPresent ? 'network' : null, 'engine_unattributed');

                return;
            }

            $networkTouch = self::parseTouch($metadata['network_touch_at'] ?? null);

            if ($networkTouch === null) {
                $this->writeDecision($order, $engineTouch, 'engine', $networkPresent ? 'network_abstained' : 'engine_alone');
                $this->record($order, $cart, $reference);

                return;
            }

            if ($engineTouch->greaterThanOrEqualTo($networkTouch)) {
                $this->writeDecision($order, $engineTouch, 'engine', 'last_touch');
                $this->record($order, $cart, $reference);

                return;
            }

            $this->writeDecision($order, $engineTouch, 'network', 'last_touch');
        });
    }

    private function record(Order $order, mixed $cart, mixed $reference): void
    {
        $this->recordAffiliateConversion->record($cart, [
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
        ]);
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

    private function writeAbstention(Order $order, bool $networkPresent): void
    {
        if (! $networkPresent) {
            return;
        }

        $this->writeDecision($order, null, 'network', 'engine_unattributed');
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
