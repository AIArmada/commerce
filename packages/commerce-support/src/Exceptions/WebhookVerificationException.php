<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Exceptions;

class WebhookVerificationException extends CommerceException
{
    public function __construct(
        string $message,
        public readonly string $gatewayName = 'unknown',
    ) {
        parent::__construct(
            message: $message,
            errorCode: 'webhook_verification_failed',
            errorData: ['gateway' => $gatewayName]
        );
    }

    public static function missingSignature(string $gatewayName): self
    {
        return new self(
            message: 'Webhook signature is missing',
            gatewayName: $gatewayName
        );
    }

    public static function invalidSignature(string $gatewayName): self
    {
        return new self(
            message: 'Webhook signature verification failed',
            gatewayName: $gatewayName
        );
    }

    public static function missingPublicKey(string $gatewayName): self
    {
        return new self(
            message: 'Public key for webhook verification is not configured',
            gatewayName: $gatewayName
        );
    }

    public static function invalidPayload(string $gatewayName, string $reason): self
    {
        return new self(
            message: "Invalid webhook payload: {$reason}",
            gatewayName: $gatewayName
        );
    }
}
