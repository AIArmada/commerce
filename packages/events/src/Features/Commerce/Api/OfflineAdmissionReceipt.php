<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Commerce\Api;

final readonly class OfflineAdmissionReceipt
{
    /** @param list<string> $passIds */
    public function __construct(
        public string $orderId,
        public string $registrationId,
        public array $passIds,
        public int $amount,
        public string $currency,
    ) {}

    /** @return array{order_id: string, registration_id: string, pass_ids: list<string>, amount: int, currency: string} */
    public function toArray(): array
    {
        return [
            'order_id' => $this->orderId,
            'registration_id' => $this->registrationId,
            'pass_ids' => $this->passIds,
            'amount' => $this->amount,
            'currency' => $this->currency,
        ];
    }
}
