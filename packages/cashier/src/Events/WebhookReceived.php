<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Http\Request;

class WebhookReceived
{
    use Dispatchable;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly string $gateway,
        public readonly array $payload,
        public readonly ?Request $request = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        return [
            'gateway' => $this->gateway,
            'payload' => $this->payload,
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function __unserialize(array $values): void
    {
        $this->gateway = (string) ($values['gateway'] ?? '');
        $this->payload = (array) ($values['payload'] ?? []);
        $this->request = null;
    }

    public function gateway(): string
    {
        return $this->gateway;
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return $this->payload;
    }

    public function eventType(): ?string
    {
        return $this->payload['type'] ?? $this->payload['event'] ?? null;
    }
}
