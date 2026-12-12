<?php

declare(strict_types=1);

namespace AIArmada\Orders\Features\Documents\Actions;

use AIArmada\Docs\Contracts\DocServiceInterface;
use AIArmada\Orders\Contracts\OrderDocuments;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Support\AssertsOrderOwnerBoundary;
use InvalidArgumentException;
use LogicException;

final readonly class IssueOrderDocument implements OrderDocuments
{
    use AssertsOrderOwnerBoundary;

    public function issue(string $orderId, string $type, string $transactionId, string $gateway): ?string
    {
        $order = Order::query()->forOwner(includeGlobal: false)->findOrFail($orderId);
        $this->assertOwnerBoundaryForMutation($order, __METHOD__);

        if (! interface_exists(DocServiceInterface::class) || ! app()->bound(DocServiceInterface::class)) {
            throw new LogicException('Install and enable aiarmada/docs to issue order documents.');
        }

        return match ($type) {
            'invoice' => app(CreateOrderInvoiceDoc::class)->execute($order, $transactionId, $gateway),
            'receipt' => app(CreateOrderReceiptDoc::class)->execute($order, $transactionId, $gateway),
            default => throw new InvalidArgumentException("Unsupported order document type [{$type}]."),
        };
    }
}
