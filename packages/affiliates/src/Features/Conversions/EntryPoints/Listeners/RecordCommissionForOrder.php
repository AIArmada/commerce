<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\EntryPoints\Listeners;

use AIArmada\Affiliates\Features\Attribution\Api\AttributionDecision;
use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentReader;
use AIArmada\Affiliates\Features\Conversions\Api\CartConversionRecording;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionClassificationEvidence;
use AIArmada\Affiliates\Features\Conversions\Api\OrderCommissionPipeline;
use AIArmada\Affiliates\Features\Conversions\Api\PurchaseHistoryStatus;
use AIArmada\Affiliates\Features\Conversions\Api\RenewalEvidenceRecord;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Support\ConversionCustomerLock;
use AIArmada\Cart\Runtime\CartManagerInterface;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleParser;
use AIArmada\Orders\Contracts\OrderMetadataWriter;
use AIArmada\Orders\Events\CommissionAttributionRequired;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\States\Completed;
use AIArmada\Orders\States\Delivered;
use AIArmada\Orders\States\OnHold;
use AIArmada\Orders\States\Processing;
use AIArmada\Orders\States\Shipped;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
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
            $connection = $order->getConnection();

            $connection->transaction(function () use ($cartId, $order, $reference, $networkPresent, $networkTouch): void {
                $order->refresh();
                $metadata = is_array($order->metadata) ? $order->metadata : [];

                if (($metadata['attribution_winner'] ?? null) !== null) {
                    return;
                }

                $programHint = is_string($metadata['affiliate_program_id'] ?? null) ? $metadata['affiliate_program_id'] : null;
                $assignment = null;
                $occurredAt = $order->paid_at !== null ? CarbonImmutable::instance($order->paid_at) : CarbonImmutable::now();

                if (is_string($order->customer_type) && $order->customer_type !== ''
                    && $order->customer_id !== null && (string) $order->customer_id !== '') {
                    $assignment = app(CustomerAssignmentReader::class)->activeFor(
                        $order->customer_type,
                        (string) $order->customer_id,
                        $programHint,
                        $occurredAt,
                    );
                }

                $cart = is_string($cartId) && $cartId !== '' ? $this->cartManager->getById($cartId) : null;

                if ($cart !== null && ! $cart->exists()) {
                    $cart = null;
                }

                $cartTouch = $cart !== null ? $this->recordAffiliateConversion->attributionTouchFor($cart) : null;
                $engineTouch = $assignment !== null ? $assignment->assignedAt : $cartTouch;
                $decision = AttributionDecision::resolve($engineTouch?->startOfSecond(), $networkTouch, $networkPresent);

                if ($decision->winner === 'engine') {
                    $posted = $assignment !== null || $cart === null
                        ? $this->postFromOrderIdentity($order, $reference)
                        : $this->record($order, $cart, $reference);

                    if ($posted === false) {
                        $decision = AttributionDecision::resolve(null, $networkTouch, $networkPresent);
                        $engineTouch = null;
                    }
                }

                if ($decision->winner !== null || $networkPresent || $engineTouch !== null) {
                    $this->writeDecision($order, $engineTouch?->startOfSecond(), $decision->winner, $decision->reason);
                }
            });
        });
    }

    private function postFromOrderIdentity(Order $order, mixed $reference): bool
    {
        if (! is_string($order->customer_type) || $order->customer_type === ''
            || $order->customer_id === null || (string) $order->customer_id === '') {
            return false;
        }

        return $this->recordAffiliateConversion->recordForOrderPayload($this->orderPayload($order, $reference, cartLess: true)) !== null;
    }

    private function record(Order $order, mixed $cart, mixed $reference): bool
    {
        return $this->recordAffiliateConversion->record($cart, $this->orderPayload($order, $reference)) !== null;
    }

    /** @return array<string, mixed> */
    private function orderPayload(Order $order, mixed $reference, bool $cartLess = false): array
    {
        $metadata = is_array($order->metadata) ? $order->metadata : [];
        $renewalOf = $this->metadataString($metadata, 'renewal_of');
        $subscriptionReference = $this->metadataString($metadata, 'subscription_reference')
            ?? $this->metadataString($metadata, 'subscription_id');
        $conversionType = 'purchase';

        if ($cartLess) {
            $explicitConversionType = $this->metadataString($metadata, 'affiliate_conversion_type');
            $conversionType = $explicitConversionType ?? ($renewalOf !== null ? 'renewal' : 'purchase');
        }

        $payload = [
            'external_reference' => $reference,
            'conversion_type' => $conversionType,
            'subtotal' => $order->subtotal,
            'total' => $order->grand_total,
            'commission_currency' => $order->currency,
            'metadata' => [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
            ],
            'occurred_at' => $order->paid_at ?? CarbonImmutable::now(),
        ];

        if ($cartLess) {
            $payload['subject_key'] = 'order:' . $order->getKey();
            $payload['subject_instance'] = 'order';
        }

        if (is_string($order->customer_type) && $order->customer_type !== '' && $order->customer_id !== null && (string) $order->customer_id !== '') {
            $payload['customer_type'] = $order->customer_type;
            $payload['customer_id'] = (string) $order->customer_id;
        }

        if (is_string($metadata['affiliate_program_id'] ?? null)) {
            $payload['affiliate_program_id'] = $metadata['affiliate_program_id'];
        }

        if ($renewalOf !== null) {
            $payload['renewal_of'] = $renewalOf;
        }

        if ($subscriptionReference !== null) {
            $payload['subscription_reference'] = $subscriptionReference;
        }

        $payload['conversion_classification'] = $this->classificationEvidence(
            $order,
            $conversionType,
            $renewalOf,
            $subscriptionReference,
        );

        if ((bool) config('affiliates.commissions.line_pricing.enabled', true)) {
            $lines = $this->orderLines($order);

            if ($lines !== []) {
                $payload['lines'] = $lines;
                $payload['order_discount_minor'] = (int) $order->discount_total;
                $payload['order_shipping_minor'] = (int) $order->shipping_total;
            }
        }

        return $payload;
    }

    private function classificationEvidence(
        Order $order,
        string $conversionType,
        ?string $renewalOf,
        ?string $subscriptionReference,
    ): ConversionClassificationEvidence {
        $ownerType = $order->owner_type;
        $ownerId = $order->owner_id === null ? null : (string) $order->owner_id;
        $customerType = $this->metadataString(['customer_type' => $order->customer_type], 'customer_type');
        $customerId = $this->metadataString(['customer_id' => $order->customer_id === null ? null : (string) $order->customer_id], 'customer_id');
        $occurredAt = $order->paid_at !== null ? CarbonImmutable::instance($order->paid_at)->utc() : CarbonImmutable::now()->utc();
        $conversionTypeLower = mb_strtolower($conversionType);
        $renewalClaimed = $renewalOf !== null
            || $subscriptionReference !== null
            || in_array($conversionTypeLower, ['renewal', 'recurring', 'subscription_renewal'], true);
        $purchaseHistory = PurchaseHistoryStatus::Unknown;
        $renewal = null;

        if ($customerType !== null && $customerId !== null) {
            ConversionCustomerLock::acquire($order->getConnection(), $ownerType, $ownerId, $customerType, $customerId);
            $purchaseHistory = $this->priorQualifyingOrderQuery(
                $order,
                $ownerType,
                $ownerId,
                $customerType,
                $customerId,
                $occurredAt,
            )->exists()
                ? PurchaseHistoryStatus::Repeat
                : PurchaseHistoryStatus::First;

            if ($renewalClaimed && $subscriptionReference === null && $renewalOf !== null) {
                $prior = $this->priorRenewalOrderQuery(
                    $order,
                    $ownerType,
                    $ownerId,
                    $customerType,
                    $customerId,
                    $occurredAt,
                    $renewalOf,
                );

                if ($prior !== null) {
                    $renewal = new RenewalEvidenceRecord($renewalOf, null, 'order:' . $prior->getKey());
                }
            }
        }

        return new ConversionClassificationEvidence(
            source: 'orders',
            purchaseHistory: $purchaseHistory,
            renewal: $renewal,
            evidenceReference: 'order:' . $order->getKey(),
        );
    }

    /** @return Builder<Order> */
    private function priorQualifyingOrderQuery(
        Order $order,
        ?string $ownerType,
        ?string $ownerId,
        string $customerType,
        string $customerId,
        CarbonImmutable $occurredAt,
    ): Builder {
        $query = Order::query()
            ->withoutOwnerScope()
            ->where('customer_type', $customerType)
            ->where('customer_id', $customerId)
            ->whereKeyNot((string) $order->getKey())
            ->whereNotNull('paid_at')
            ->whereIn('status', [Processing::$name, OnHold::$name, Shipped::$name, Delivered::$name, Completed::$name])
            ->where(function (Builder $query) use ($order, $occurredAt): void {
                $query->where('paid_at', '<', $occurredAt)
                    ->orWhere(function (Builder $tie) use ($order, $occurredAt): void {
                        $tie->where('paid_at', '=', $occurredAt)
                            ->where('id', '<', (string) $order->getKey());
                    });
            });

        if ($ownerType === null || $ownerId === null) {
            $query->whereNull('owner_type')->whereNull('owner_id');
        } else {
            $query->where('owner_type', $ownerType)->where('owner_id', $ownerId);
        }

        return $query;
    }

    private function priorRenewalOrderQuery(
        Order $order,
        ?string $ownerType,
        ?string $ownerId,
        string $customerType,
        string $customerId,
        CarbonImmutable $occurredAt,
        string $renewalOf,
    ): ?Order {
        return $this->priorQualifyingOrderQuery($order, $ownerType, $ownerId, $customerType, $customerId, $occurredAt)
            ->where(function (Builder $query) use ($renewalOf): void {
                $query->where('order_number', $renewalOf);

                if (Str::isUuid($renewalOf)) {
                    $query->orWhere('id', $renewalOf);
                }
            })
            ->orderBy('paid_at')
            ->orderBy('id')
            ->first();
    }

    /** @param array<string, mixed> $metadata */
    private function metadataString(array $metadata, string $key): ?string
    {
        $value = $metadata[$key] ?? null;

        if (! is_string($value)) {
            return null;
        }

        $value = mb_trim($value);

        return $value === '' ? null : $value;
    }

    /** @return list<array<string, mixed>> */
    private function orderLines(Order $order): array
    {
        $items = $order->items;

        if ($items->isEmpty()) {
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
