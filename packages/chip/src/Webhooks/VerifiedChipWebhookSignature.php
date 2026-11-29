<?php

declare(strict_types=1);

namespace AIArmada\Chip\Webhooks;

use Illuminate\Http\Request;
use Spatie\WebhookClient\SignatureValidator\SignatureValidator;
use Spatie\WebhookClient\WebhookConfig;

final readonly class VerifiedChipWebhookSignature implements SignatureValidator
{
    private string $body;

    private string $configName;

    private string $headerName;

    private ?string $signature;

    private function __construct(private Request $verifiedRequest, WebhookConfig $config)
    {
        $this->body = (string) $verifiedRequest->getContent();
        $this->configName = $config->name;
        $this->headerName = $config->signatureHeaderName;
        $this->signature = $verifiedRequest->headers->get($this->headerName);
    }

    public static function verify(Request $request, WebhookConfig $config): ?self
    {
        return $config->signatureValidator->isValid($request, $config) ? new self($request, $config) : null;
    }

    public function isValid(Request $request, WebhookConfig $config): bool
    {
        return $request === $this->verifiedRequest
            && $config->name === $this->configName
            && $config->signatureHeaderName === $this->headerName
            && $request->getContent() === $this->body
            && $request->headers->get($this->headerName) === $this->signature;
    }
}
