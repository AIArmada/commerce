<?php

declare(strict_types=1);

namespace AIArmada\Chip\Webhooks;

use Illuminate\Http\Request;
use Spatie\WebhookClient\SignatureValidator\SignatureValidator;
use Spatie\WebhookClient\WebhookConfig;

final readonly class VerifiedChipWebhookSignature implements SignatureValidator
{
    private string $body;

    private ?string $signature;

    private function __construct(private Request $verifiedRequest)
    {
        $this->body = (string) $verifiedRequest->getContent();
        $this->signature = $verifiedRequest->headers->get('X-Signature');
    }

    public static function verify(Request $request, WebhookConfig $config): ?self
    {
        return $config->signatureValidator->isValid($request, $config) ? new self($request) : null;
    }

    public function isValid(Request $request, WebhookConfig $config): bool
    {
        return $request === $this->verifiedRequest
            && $request->getContent() === $this->body
            && $request->headers->get('X-Signature') === $this->signature;
    }
}
