<?php

declare(strict_types=1);

namespace AIArmada\Orders\Features\Payments\Actions;

use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\Orders\Contracts\OrderOutboxWriter;
use AIArmada\Orders\Contracts\OrderPaymentLifecycle;
use AIArmada\Orders\Enums\PaymentStatus;
use AIArmada\Orders\Events\OrderFulfillmentRequired;
use AIArmada\Orders\Events\OrderPaid;
use AIArmada\Orders\Events\OrderProcessingStarted;
use AIArmada\Orders\Exceptions\OrderNotAwaitingPayment;
use AIArmada\Orders\Exceptions\PaymentIdentityConflict;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderPayment;
use AIArmada\Orders\Support\AssertsOrderOwnerBoundary;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;

/**
 * Transition from PendingPayment → Processing.
 *
 * This transition is triggered when payment is confirmed. Partial payments
 * are accepted: the order stays awaiting payment until the accepted
 * completed payments cover the order total, and only the settling payment
 * transitions the order, stamps paid_at, and stages fulfillment.
 */
final readonly class PaymentConfirmed
{
    use AssertsOrderOwnerBoundary;

    public function __construct(
        private Order $order,
        private string $transactionId,
        private string $gateway,
        private int $amount,
        /** @var array<string, mixed> */
        private array $metadata = [],
        private ?int $expectedGrandTotal = null,
        private ?string $expectedCurrency = null,
    ) {}

    public function handle(): Order
    {
        if ($this->amount <= 0) {
            throw new InvalidArgumentException('Payment amount must be greater than zero.');
        }

        if (mb_trim($this->transactionId) === '' || mb_trim($this->gateway) === '') {
            throw new InvalidArgumentException('Payment gateway and transaction ID are required.');
        }

        $originalOrder = $this->order;

        return $originalOrder->getConnection()->transaction(function () use ($originalOrder): Order {
            $order = $originalOrder->newQuery()
                ->lockForUpdate()
                ->whereKey($originalOrder->getKey())
                ->firstOrFail();
            $this->assertOwnerBoundaryForMutation($order, __METHOD__);

            if (($this->expectedGrandTotal !== null && (int) $order->grand_total !== $this->expectedGrandTotal)
                || ($this->expectedCurrency !== null && MoneyFormatter::normalizeCurrency($order->currency) !== MoneyFormatter::normalizeCurrency($this->expectedCurrency))) {
                throw new InvalidArgumentException('Checkout payment does not match the locked order total and currency.');
            }

            $existingPayment = $order->payments()
                ->where('gateway', $this->gateway)
                ->where('transaction_id', $this->transactionId)
                ->first();

            if ($existingPayment !== null) {
                return $this->handleExistingPayment($existingPayment, $originalOrder, $order);
            }

            if (! $order->status->canReceivePayment()) {
                throw OrderNotAwaitingPayment::forPaymentState(class_basename($order->status));
            }

            $balanceDue = $order->getBalanceDue();

            if ($this->amount > $balanceDue) {
                throw new InvalidArgumentException(
                    "Payment amount cannot exceed the outstanding balance due of {$balanceDue}."
                );
            }

            try {
                $order->getConnection()->transaction(fn (): OrderPayment => $order->payments()->create([
                    'transaction_id' => $this->transactionId,
                    'gateway' => $this->gateway,
                    'amount' => $this->amount,
                    'currency' => $order->currency,
                    'status' => PaymentStatus::Completed,
                    'paid_at' => CarbonImmutable::now(),
                    'metadata' => $this->metadata,
                ]));
            } catch (PaymentIdentityConflict | UniqueConstraintViolationException $e) {
                $existingPayment = $order->payments()
                    ->where('gateway', $this->gateway)
                    ->where('transaction_id', $this->transactionId)
                    ->first();

                if ($existingPayment === null) {
                    throw $e;
                }

                return $this->handleExistingPayment($existingPayment, $originalOrder, $order);
            }

            $order->refresh();

            $isSettlingPayment = $order->isFullyPaid();

            if ($isSettlingPayment) {
                app(OrderPaymentLifecycle::class)->markPaid((string) $order->getKey());
                $order->refresh();
            }

            $this->syncOriginalOrder($originalOrder, $order);

            $outboxIds = $isSettlingPayment
                ? [
                    app(OrderOutboxWriter::class)->stage((string) $order->getKey(), OrderProcessingStarted::class, $this->transactionId, $this->gateway),
                    app(OrderOutboxWriter::class)->stage((string) $order->getKey(), OrderFulfillmentRequired::class, $this->transactionId, $this->gateway),
                ]
                : [];

            $transactionId = $this->transactionId;
            $gateway = $this->gateway;
            $amount = $this->amount;

            $this->afterCommitInOwner($order, static function () use ($order, $transactionId, $gateway, $amount, $outboxIds, $isSettlingPayment): void {
                event(new OrderPaid($order, $transactionId, $gateway, $amount, $isSettlingPayment));

                if ($outboxIds === []) {
                    return;
                }

                app(OrderOutboxWriter::class)->dispatchReplayable((string) $order->getKey(), $outboxIds, $transactionId, $gateway);
            });

            return $originalOrder;
        });
    }

    private function handleExistingPayment(OrderPayment $existingPayment, Order $originalOrder, Order $order): Order
    {
        if (
            (int) $existingPayment->amount !== $this->amount
            || (string) $existingPayment->currency !== (string) $order->currency
        ) {
            throw new InvalidArgumentException(sprintf(
                'Payment identity %s/%s was already recorded with a different amount or currency.',
                $this->gateway,
                $this->transactionId,
            ));
        }

        if (! in_array($existingPayment->status, [PaymentStatus::Completed, PaymentStatus::Refunded], true)) {
            throw new InvalidArgumentException('Payment identity exists but has not been completed.');
        }

        $this->syncOriginalOrder($originalOrder, $order);

        return $originalOrder;
    }

    private function syncOriginalOrder(Order $originalOrder, Order $order): void
    {
        $originalOrder->setRawAttributes($order->getAttributes());
        $originalOrder->setRelations($order->getRelations());
        $originalOrder->syncOriginal();
    }
}
