<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Data;

final readonly class CheckoutResult
{
    public function __construct(
        public bool $success,
        public CheckoutStatus $status,
        public ?string $sessionId = null,
        public ?string $orderId = null,
        public ?string $paymentId = null,
        public ?string $redirectUrl = null,
        public ?string $message = null,
        /** @var array<string, string> */
        public array $errors = [],
        /** @var array<string, mixed> */
        public array $metadata = [],
        public ?PaymentFailureOrigin $failureOrigin = null,
        public bool $observed = false,
    ) {}

    public function requiresRedirect(): bool
    {
        return $this->redirectUrl !== null && ! $this->success;
    }
}
