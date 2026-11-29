<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Steps;

use AIArmada\Checkout\Data\PaymentStatus;
use AIArmada\Checkout\Data\StepResult;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Persistence\CheckoutSessionStore;
use AIArmada\Checkout\Support\CheckoutCartResolver;
use AIArmada\Checkout\Support\CheckoutTaxSnapshot;
use AIArmada\Checkout\Support\CompositeCartRevalidator;
use AIArmada\Orders\Contracts\OrderFulfillment;
use AIArmada\Orders\Contracts\OrderMetadataWriter;
use AIArmada\Orders\Contracts\OrderPaymentConfirmation;
use AIArmada\Orders\Contracts\OrderServiceInterface;
use AIArmada\Orders\Data\OrderIntakeData;
use AIArmada\Orders\Exceptions\OrderNotAwaitingPayment;
use AIArmada\Orders\Support\CartLineSnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

final class CreateOrderStep extends AbstractCheckoutStep
{
    public function getIdentifier(): string
    {
        return 'create_order';
    }

    public function getName(): string
    {
        return 'Create Order';
    }

    /**
     * @return array<string>
     */
    public function getDependencies(): array
    {
        return ['persist_customer'];
    }

    /**
     * @return array<string, string>
     */
    public function validate(CheckoutSession $session): array
    {
        $errors = [];

        $paymentData = $session->payment_data ?? [];
        $isFreeOrder = ($paymentData['type'] ?? null) === 'free_order';
        $paymentStatus = $paymentData['status'] ?? null;

        if (! $isFreeOrder && $paymentStatus !== PaymentStatus::Completed->value) {
            $errors['payment'] = 'Payment must be completed before creating order';
        }

        return $errors;
    }

    public function handle(CheckoutSession $session): StepResult
    {
        if (! app()->bound(OrderServiceInterface::class)) {
            return $this->failed('Orders package not available');
        }

        $orderService = app(OrderServiceInterface::class);
        $paymentData = $session->payment_data ?? [];
        $isFreeOrder = ($paymentData['type'] ?? null) === 'free_order';

        // Reuse existing order if already created for this session (retry-safe)
        if ($session->order_id !== null) {
            $order = $orderService->find((string) $session->order_id);

            if ($order === null) {
                return $this->failed('Previously created order not found');
            }
        } else {
            $lines = CheckoutTaxSnapshot::lines($session, data_get($session->tax_data, 'lines', []) !== []);
            $reconciled = CheckoutTaxSnapshot::reconcile($session, $lines);

            $customer = $session->customer ?? $session->billable;
            $shippingData = $session->shipping_data ?? [];
            $billingData = $session->billing_data ?? [];

            // A composite checkout is sold from its frozen snapshot. Re-reading
            // the live cart here could swap the reviewed composition or price
            // after payment has already been taken.
            $liveCart = CompositeCartRevalidator::supports($session) || data_get($session->tax_data, 'lines', []) !== [] || (int) data_get($session->tax_data, 'shipping_additional_tax', 0) > 0
                ? null
                : app(CheckoutCartResolver::class)->resolveLiveCart($session);

            if ($liveCart !== null) {
                if (! $customer instanceof Model) {
                    return $this->failed('Checkout customer is required to create an order');
                }

                $order = $orderService->createFromCart(
                    cartId: (string) $session->cart_id,
                    customerType: $customer->getMorphClass(),
                    customerId: (string) $customer->getKey(),
                    billingAddress: $billingData ?: null,
                    shippingAddress: $shippingData ?: null,
                    intakeSource: 'checkout',
                    intakeId: $session->getKey(),
                    sessionId: $session->id,
                );
            } else {
                $items = $this->buildOrderItems($session, $lines, $reconciled);
                $lineDiscounts = array_sum(array_column($items, 'discount_amount'));
                $pricingDiscount = max(0, $lineDiscounts - array_sum($reconciled['discounts']));

                $orderData = [
                    'customer_id' => $customer?->getKey(),
                    'customer_type' => $customer?->getMorphClass(),
                    'subtotal' => $session->subtotal + $pricingDiscount,
                    'discount_total' => $session->discount_total + $pricingDiscount,
                    'shipping_total' => $session->shipping_total,
                    'tax_total' => $session->tax_total,
                    'grand_total' => $session->grand_total,
                    'currency' => $session->currency,
                    'metadata' => $this->buildOrderMetadata($session, $paymentData),
                ];

                $order = $orderService->createOrder(
                    orderData: $orderData,
                    items: $items,
                    billingAddress: $billingData ?: null,
                    shippingAddress: $shippingData ?: null,
                    intakeSource: 'checkout',
                    intakeId: $session->getKey(),
                );
            }

            // Persist order_id immediately — before payment confirmation — so retries reuse this order
            CheckoutSessionStore::persist($session, ['order_id' => $order->id]);
        }

        // Keep checkout provenance available to OrderPaid subscribers for
        // carts created through the live-cart bridge as well as the snapshot
        // builder path. This must be persisted before payment confirmation
        // dispatches the paid event.
        app(OrderMetadataWriter::class)->merge($order->id, $this->buildOrderMetadata($session, $paymentData));

        // Confirm payment if not a free order (triggers PaymentConfirmed transition → OrderPaid event)
        $paymentConfirmationEnabled = ! $isFreeOrder && config('checkout.create_order.confirm_payment', true);
        $paymentWasConfirmed = false;

        if ($isFreeOrder) {
            try {
                app(OrderFulfillment::class)->confirmFree($order->id);
            } catch (OrderNotAwaitingPayment $e) {
                // Classified from the exception, not the step's copy of
                // the row: the seam judged the locked row, which may have
                // moved since this copy was loaded.
                $this->recordFreeOrderReconciliationMismatch($session, $order, $e->getMessage(), true);

                return $this->failed('Free order confirmation failed', [
                    'order' => 'The order cannot be confirmed for processing in its current state.',
                ]);
            } catch (InvalidArgumentException $e) {
                // The session marked this checkout free but the order no
                // longer money-qualifies — typically a live-cart reprice
                // between pricing and order creation. Record the mismatch
                // so the failure is diagnosable instead of a silent wedge.
                $this->recordFreeOrderReconciliationMismatch($session, $order, $e->getMessage());

                return $this->failed('Free order confirmation failed', [
                    'order' => 'The order total changed during checkout and payment is now required. Please restart checkout.',
                ]);
            } catch (Throwable $e) {
                Log::warning('Free order confirmation failed.', [
                    'order_id' => $order->id,
                    'error' => $e->getMessage(),
                ]);

                return $this->failed('Free order confirmation failed', [
                    'order' => 'The order was created but could not be confirmed for processing.',
                ]);
            }
        } elseif ($paymentConfirmationEnabled) {
            $paymentWasConfirmed = $this->confirmPayment(app(OrderPaymentConfirmation::class), $order, $session, $paymentData);

            if (! $paymentWasConfirmed) {
                return $this->failed('Payment confirmation failed', [
                    'payment' => 'The order was created but payment could not be confirmed. Retry payment confirmation before completing checkout.',
                ]);
            }
        }

        return $this->success('Order created successfully', [
            'order_id' => $order->id,
            'order_number' => $order->orderNumber ?? $order->id,
        ]);
    }

    /**
     * @param  list<array{line_id: string, index: int, cart: array<string, mixed>, pricing: array<string, mixed>, base: int, discount: int}>  $lines
     * @param  array{lines: array<string, array{discount: int, additional_tax: int, included_tax: int}>, discounts: array<string, int>, shipping_additional_tax: int}  $reconciled
     * @return array<array<string, mixed>>
     */
    private function buildOrderItems(CheckoutSession $session, array $lines, array $reconciled): array
    {
        $checkoutDiscountAllocations = $reconciled['discounts'];
        $taxAllocations = $reconciled['lines'];

        return array_map(function (array $line) use ($session, $checkoutDiscountAllocations, $taxAllocations): array {
            $cartItem = $line['cart'];
            $pricingItem = $line['pricing'];
            $lineId = $line['line_id'];
            $quantity = max(1, (int) ($pricingItem['quantity'] ?? $cartItem['quantity'] ?? 1));
            $finalUnitPrice = (int) ($pricingItem['unit_price'] ?? $cartItem['price'] ?? 0);
            $baseUnitPrice = max($finalUnitPrice, (int) ($pricingItem['original_unit_price'] ?? $finalUnitPrice));
            $pricingDiscount = max(0, ($baseUnitPrice - $finalUnitPrice) * $quantity);
            $metadata = is_array($cartItem['metadata'] ?? null) ? $cartItem['metadata'] : [];
            $snapshot = CartLineSnapshot::fromArray($cartItem);
            $taxLine = $taxAllocations[$lineId] ?? null;

            return [
                'purchasable_id' => $snapshot->purchasableId,
                'purchasable_type' => $snapshot->purchasableType,
                'name' => $cartItem['name'] ?? $snapshot->name,
                'sku' => $snapshot->sku,
                'quantity' => $quantity,
                'unit_price' => $baseUnitPrice,
                'discount_amount' => $pricingDiscount + ($checkoutDiscountAllocations[$lineId] ?? 0),
                'tax_amount' => $taxLine['additional_tax'] ?? 0,
                'currency' => $snapshot->currency ?? $session->currency,
                'options' => $snapshot->attributes !== [] ? $snapshot->attributes : ($cartItem['options'] ?? null),
                'metadata' => $snapshot->orderItemMetadata(array_merge(
                    $metadata,
                    [
                        'pricing_breakdown' => $pricingItem['pricing_breakdown'] ?? [],
                        'included_tax_minor' => $taxLine['included_tax'] ?? 0,
                    ],
                )),
            ];
        }, $lines);
    }

    /**
     * @param  array<string, mixed>  $paymentData
     * @return array<string, mixed>
     */
    private function buildOrderMetadata(CheckoutSession $session, array $paymentData): array
    {
        $cartSnapshotId = $this->stringFromCartSnapshot($session, 'id') ?? $session->cart_id;
        $cartIdentifier = $this->stringFromCartSnapshot($session, 'identifier');
        $cartInstance = $this->stringFromCartSnapshot($session, 'instance');

        $metadata = [
            'checkout_session_id' => $session->id,
            'cart_id' => $session->cart_id,
            'cart_snapshot_id' => $cartSnapshotId,
            'cart_identifier' => $cartIdentifier,
            'cart_instance' => $cartInstance,
            'payment_gateway' => $paymentData['gateway'] ?? $session->selected_payment_gateway,
            'payment_id' => $session->payment_id,
            'payment_data' => array_intersect_key($paymentData, array_flip([
                'gateway',
                'provider',
                'payment_id',
                'transaction_id',
                'status',
                'amount',
                'currency',
                'reference',
                'type',
                'processed_at',
                'verification_status',
                'verified_at',
                'affiliate_commission',
                'experiment_contexts',
            ])),
            'discount_data' => $session->discount_data,
            'tax_data' => $session->tax_data,
        ];

        $cartMetadata = data_get($session->cart_snapshot, 'metadata');

        $reservationReference = data_get($session->pricing_data, 'inventory_reservation.reference');
        if (is_string($reservationReference)) {
            $metadata['inventory_reservation_reference'] = $reservationReference;
        }

        if (! is_array($cartMetadata)) {
            return $metadata;
        }

        $networkAttribution = $cartMetadata['network_attribution'] ?? null;

        if (is_array($networkAttribution)) {
            $linkCode = $networkAttribution['link_code'] ?? null;
            $affiliateId = $networkAttribution['affiliate_id'] ?? null;
            $offerId = $networkAttribution['offer_id'] ?? null;
            $signature = $networkAttribution['signature'] ?? null;

            if (
                is_string($linkCode) && mb_trim($linkCode) !== ''
                && is_string($affiliateId) && mb_trim($affiliateId) !== ''
                && is_string($offerId) && mb_trim($offerId) !== ''
                && is_string($signature) && mb_trim($signature) !== ''
            ) {
                $metadata['network_attribution'] = [
                    'link_code' => mb_trim($linkCode),
                    'affiliate_id' => mb_trim($affiliateId),
                    'offer_id' => mb_trim($offerId),
                    'clicked_at' => is_string($networkAttribution['clicked_at'] ?? null)
                        ? mb_trim($networkAttribution['clicked_at'])
                        : null,
                    'signature' => mb_trim($signature),
                ];
            }
        }

        $voucherCodes = array_values(array_filter(array_map(
            static fn (mixed $code): ?string => is_string($code) && mb_trim($code) !== '' ? mb_trim($code) : null,
            is_array($cartMetadata['voucher_codes'] ?? null) ? $cartMetadata['voucher_codes'] : [],
        )));

        if ($voucherCodes !== []) {
            $metadata['voucher_codes'] = $voucherCodes;
        }

        $promoCode = $cartMetadata['promo_code'] ?? null;

        if (is_string($promoCode) && mb_trim($promoCode) !== '') {
            $metadata['promo_code'] = mb_trim($promoCode);
        }

        return $metadata;
    }

    private function stringFromCartSnapshot(CheckoutSession $session, string $key): ?string
    {
        $value = data_get($session->cart_snapshot, $key);

        if (! is_scalar($value)) {
            return null;
        }

        $resolved = mb_trim((string) $value);

        return $resolved !== '' ? $resolved : null;
    }

    /**
     * Confirm payment via order service to trigger PaymentConfirmed transition.
     *
     * This creates the Payment record on the order and dispatches OrderPaid event.
     *
     * @param  array<string, mixed>  $paymentData
     */
    private function confirmPayment(
        OrderPaymentConfirmation $payments,
        OrderIntakeData $order,
        CheckoutSession $session,
        array $paymentData,
    ): bool {
        $transactionId = $this->paymentReferenceString(
            $paymentData['transaction_id'] ?? $paymentData['payment_id'] ?? $session->payment_id
        );

        // Persist the stable checkout processor in OrderPayment::gateway.
        // Wrapped processors (such as Cashier) keep the concrete provider in
        // metadata so refunds/status checks can route to the same provider.
        $gateway = $this->paymentReferenceString(
            $paymentData['gateway'] ?? $session->selected_payment_gateway
        );

        // The (order, gateway, transaction) triple is the payment
        // idempotency key. Placeholder values would collapse distinct
        // payments onto one key, so a missing reference fails closed.
        if ($transactionId === null || $gateway === null) {
            $this->recordIncompletePaymentReference($session, $transactionId, $gateway);

            return false;
        }

        $expectedAmount = (int) $session->grand_total;
        $amount = $this->minorAmount($paymentData['amount'] ?? null);
        $expectedCurrency = $this->normalizeCurrency($session->currency);
        $receivedCurrency = $this->normalizeCurrency($paymentData['currency'] ?? null);
        $currencyMatches = $expectedCurrency !== null
            && $receivedCurrency !== null
            && $receivedCurrency === $expectedCurrency;

        if ($amount === null || $amount !== $expectedAmount || ! $currencyMatches) {
            $this->recordPaymentReconciliationMismatch(
                $session,
                $paymentData,
                $expectedAmount,
                $amount,
                $expectedCurrency,
                $receivedCurrency,
            );

            return false;
        }

        // The order must still match the session that priced it: a live-cart
        // reprice between order creation and payment confirmation must not
        // turn a session-total payment into an underpaid fulfilled order.
        $orderTotal = $this->minorAmount($order->grandTotal);
        $orderCurrency = $this->normalizeCurrency($order->currency);

        if (
            $orderTotal === null
            || $orderTotal !== $expectedAmount
            || $orderCurrency === null
            || $orderCurrency !== $expectedCurrency
        ) {
            $this->recordOrderReconciliationMismatch(
                $session,
                $order,
                $expectedAmount,
                $orderTotal,
                $expectedCurrency,
                $orderCurrency,
            );

            return false;
        }

        $metadata = [
            'checkout_session_id' => $session->id,
            'payment_id' => $session->payment_id,
            'provider' => $paymentData['provider'] ?? $gateway,
        ];

        try {
            $payments->confirmCheckout(
                orderId: $order->id,
                transactionId: $transactionId,
                gateway: $gateway,
                amount: (int) $amount,
                currency: $expectedCurrency,
                metadata: $metadata,
            );

            Log::debug('Payment confirmed for order via checkout', [
                'order_id' => $order->id,
                'order_number' => $order->orderNumber,
                'transaction_id' => $transactionId,
                'gateway' => $gateway,
            ]);

            return true;
        } catch (Throwable $e) {
            Log::error('Failed to confirm payment for order', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);
            // Don't re-throw - order was created successfully, payment confirmation is supplementary

            return false;
        }
    }

    private function paymentReferenceString(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = mb_trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function recordIncompletePaymentReference(
        CheckoutSession $session,
        ?string $transactionId,
        ?string $gateway,
    ): void {
        $paymentData = $session->payment_data ?? [];
        $paymentData['reference_reconciliation'] = [
            'status' => 'incomplete',
            'transaction_present' => $transactionId !== null,
            'gateway_present' => $gateway !== null,
            'recorded_at' => CarbonImmutable::now()->toIso8601String(),
        ];

        CheckoutSessionStore::persist($session, [
            'payment_data' => $paymentData,
            'error_message' => 'Payment reference is incomplete and cannot be confirmed.',
        ]);

        Log::warning('Payment confirmation aborted because the payment reference is incomplete', [
            'session_id' => $session->id,
            'transaction_present' => $transactionId !== null,
            'gateway_present' => $gateway !== null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $paymentData
     */
    private function recordPaymentReconciliationMismatch(
        CheckoutSession $session,
        array $paymentData,
        int $expectedAmount,
        ?int $receivedAmount,
        ?string $expectedCurrency,
        ?string $receivedCurrency,
    ): void {
        $amountMismatch = $receivedAmount === null || $receivedAmount !== $expectedAmount;
        $currencyMismatch = $expectedCurrency === null
            || $receivedCurrency === null
            || $receivedCurrency !== $expectedCurrency;

        $paymentData['amount_reconciliation'] = [
            'status' => 'mismatch',
            'reason' => match (true) {
                $receivedAmount === null && $receivedCurrency === null => 'amount_and_currency_missing',
                $receivedAmount === null => 'amount_missing',
                $amountMismatch && $currencyMismatch => 'amount_and_currency_mismatch',
                $currencyMismatch => 'currency_mismatch',
                default => 'amount_mismatch',
            },
            'expected_amount' => $expectedAmount,
            'received_amount' => $receivedAmount,
            'expected_currency' => $expectedCurrency,
            'received_currency' => $receivedCurrency,
            'recorded_at' => CarbonImmutable::now()->toIso8601String(),
        ];

        CheckoutSessionStore::persist($session, [
            'payment_data' => $paymentData,
            'error_message' => $amountMismatch
                ? 'Payment amount does not match the checkout total.'
                : 'Payment currency does not match the checkout currency.',
        ]);

        Log::warning(
            $amountMismatch
                ? 'Payment confirmation aborted because the amount mismatched the checkout total'
                : 'Payment confirmation aborted because the currency mismatched the checkout currency',
            [
                'session_id' => $session->id,
                'expected_amount' => $expectedAmount,
                'received_amount' => $receivedAmount,
                'expected_currency' => $expectedCurrency,
                'received_currency' => $receivedCurrency,
            ]
        );
    }

    private function recordOrderReconciliationMismatch(
        CheckoutSession $session,
        OrderIntakeData $order,
        int $sessionAmount,
        ?int $orderAmount,
        ?string $sessionCurrency,
        ?string $orderCurrency,
    ): void {
        $amountMismatch = $orderAmount === null || $orderAmount !== $sessionAmount;
        $currencyMismatch = $orderCurrency === null || $orderCurrency !== $sessionCurrency;

        $paymentData = $session->payment_data ?? [];
        $paymentData['order_reconciliation'] = [
            'status' => 'mismatch',
            'reason' => match (true) {
                $orderAmount === null => 'order_amount_missing',
                $orderCurrency === null => 'order_currency_missing',
                $amountMismatch && $currencyMismatch => 'amount_and_currency_mismatch',
                $currencyMismatch => 'currency_mismatch',
                default => 'amount_mismatch',
            },
            'session_grand_total' => $sessionAmount,
            'order_grand_total' => $orderAmount,
            'session_currency' => $sessionCurrency,
            'order_currency' => $orderCurrency,
            'recorded_at' => CarbonImmutable::now()->toIso8601String(),
        ];

        CheckoutSessionStore::persist($session, [
            'payment_data' => $paymentData,
            'error_message' => $amountMismatch
                ? 'The order total does not match the checkout total.'
                : 'The order currency does not match the checkout currency.',
        ]);

        Log::warning(
            $amountMismatch
                ? 'Payment confirmation aborted because the order total mismatched the checkout total'
                : 'Payment confirmation aborted because the order currency mismatched the checkout currency',
            [
                'session_id' => $session->id,
                'order_id' => $order->id,
                'session_grand_total' => $sessionAmount,
                'order_grand_total' => $orderAmount,
                'session_currency' => $sessionCurrency,
                'order_currency' => $orderCurrency,
            ]
        );
    }

    private function recordFreeOrderReconciliationMismatch(
        CheckoutSession $session,
        OrderIntakeData $order,
        string $detail,
        bool $stateRejection = false,
    ): void {
        $paymentData = $session->payment_data ?? [];
        $paymentData['free_order_reconciliation'] = [
            'status' => 'mismatch',
            'reason' => $stateRejection ? 'order_state_not_confirmable' : 'session_free_order_mismatch',
            'session_grand_total' => (int) $session->grand_total,
            'order_grand_total' => (int) $order->grandTotal,
            'order_paid_total' => $order->paidTotal,
            'detail' => $detail,
            'recorded_at' => CarbonImmutable::now()->toIso8601String(),
        ];

        CheckoutSessionStore::persist($session, [
            'payment_data' => $paymentData,
            'error_message' => $stateRejection
                ? 'The order cannot be confirmed for processing in its current state.'
                : 'The order total changed during checkout and payment is now required.',
        ]);

        Log::warning($stateRejection
            ? 'Free order confirmation aborted because the order cannot be confirmed in its current state'
            : 'Free order confirmation aborted because the order no longer qualifies as free', [
                'session_id' => $session->id,
                'order_id' => $order->id,
                'session_grand_total' => (int) $session->grand_total,
                'order_grand_total' => (int) $order->grandTotal,
                'order_paid_total' => $order->paidTotal,
            ]);
    }

    private function minorAmount(mixed $amount): ?int
    {
        if (is_int($amount)) {
            return $amount >= 0 ? $amount : null;
        }

        if (! is_string($amount) || ! preg_match('/^\d+$/', mb_trim($amount))) {
            return null;
        }

        $validated = filter_var($amount, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 0],
        ]);

        return is_int($validated) ? $validated : null;
    }

    private function normalizeCurrency(mixed $currency): ?string
    {
        if (! is_string($currency)) {
            return null;
        }

        $normalizedCurrency = mb_strtoupper(mb_trim($currency));

        return $normalizedCurrency === '' ? null : $normalizedCurrency;
    }
}
