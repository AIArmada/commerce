<?php

declare(strict_types=1);

namespace AIArmada\Events\Contracts;

interface TicketStockPort
{
    public function syncQuota(string $ticketTypeId, int $quantity): void;

    public function ship(string $ticketTypeId, int $quantity, string $reason, ?string $reference = null): void;

    public function restoreRefundedRegistrationItemInventory(
        string $orderId,
        ?string $orderNumber,
        string $registrationItemId,
        string $ticketTypeId,
        int $quantity,
    ): void;
}
