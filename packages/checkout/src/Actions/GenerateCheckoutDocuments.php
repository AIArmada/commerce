<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Actions;

use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Orders\Contracts\OrderDocuments;
use AIArmada\Orders\Models\Order;

final readonly class GenerateCheckoutDocuments
{
    public function __construct(
        private OrderDocuments $documents,
    ) {}

    /**
     * @param  array<string>  $documentTypes
     */
    public function handle(string $sessionId, string $orderId, array $documentTypes): void
    {
        $session = CheckoutSession::query()->forOwner(includeGlobal: false)->find($sessionId);

        if ($session === null) {
            return;
        }

        $order = $this->resolveOrder($session, $orderId);

        if (! $order instanceof Order || ! $order->isFullyPaid()) {
            return;
        }

        $transactionId = $this->resolveTransactionId($session);
        $gateway = $this->resolveGateway($session);

        foreach ($documentTypes as $type) {
            if (in_array($type, ['invoice', 'receipt'], true)) {
                $this->documents->issue((string) $order->getKey(), $type, $transactionId, $gateway);
            }
        }
    }

    private function resolveOrder(CheckoutSession $session, string $orderId): ?Order
    {
        $order = $session->order()
            ->whereKey($orderId)
            ->first();

        if (! $order instanceof Order) {
            return null;
        }

        return $order;
    }

    private function resolveTransactionId(CheckoutSession $session): string
    {
        $paymentData = $session->payment_data ?? [];

        $transactionId = $paymentData['transaction_id']
            ?? $paymentData['payment_id']
            ?? $session->payment_id
            ?? 'unknown';

        return (string) $transactionId;
    }

    private function resolveGateway(CheckoutSession $session): string
    {
        $paymentData = $session->payment_data ?? [];

        $gateway = $paymentData['gateway']
            ?? $session->selected_payment_gateway
            ?? 'unknown';

        return (string) $gateway;
    }
}
