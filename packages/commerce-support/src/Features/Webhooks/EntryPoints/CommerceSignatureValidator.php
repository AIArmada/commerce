<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks\EntryPoints;

use Illuminate\Http\Request;
use Spatie\WebhookClient\SignatureValidator\SignatureValidator;
use Spatie\WebhookClient\WebhookConfig;

abstract class CommerceSignatureValidator implements SignatureValidator
{
    abstract protected function getSignatureHeader(): string;

    final public function isValid(Request $request, WebhookConfig $config): bool
    {
        $signature = $this->getSignatureFromRequest($request);

        if (empty($signature)) {
            return false;
        }

        $secret = $config->signingSecret;

        if (empty($secret)) {
            return false;
        }

        if (! $this->isTimestampFresh($request)) {
            return false;
        }

        return $this->validateSignature($request, $signature, $secret);
    }

    protected function getSignatureFromRequest(Request $request): ?string
    {
        return $request->header($this->getSignatureHeader());
    }

    protected function validateSignature(Request $request, string $signature, string $secret): bool
    {
        $payload = $this->getPayloadForSigning($request);
        $expectedSignature = $this->computeSignature($payload, $secret);

        return hash_equals($expectedSignature, $this->stripSchemePrefix($signature));
    }

    protected function stripSchemePrefix(string $signature): string
    {
        $prefix = mb_strtolower($this->getHashAlgorithm()) . '=';

        if (str_starts_with(mb_strtolower($signature), $prefix)) {
            $stripped = mb_substr($signature, mb_strlen($prefix));

            if ($stripped !== '') {
                return $stripped;
            }
        }

        return $signature;
    }

    protected function getTimestampHeader(): ?string
    {
        return null;
    }

    protected function getTimestampToleranceSeconds(): int
    {
        return 300;
    }

    private function isTimestampFresh(Request $request): bool
    {
        $header = $this->getTimestampHeader();

        if ($header === null) {
            return true;
        }

        $value = $request->header($header);

        if ($value === null || ! is_numeric($value)) {
            return false;
        }

        $timestamp = (int) $value;
        $now = time();
        $tolerance = $this->getTimestampToleranceSeconds();

        return $timestamp >= $now - $tolerance && $timestamp <= $now + $tolerance;
    }

    protected function getPayloadForSigning(Request $request): string
    {
        return $request->getContent();
    }

    protected function computeSignature(string $payload, string $secret): string
    {
        return hash_hmac($this->getHashAlgorithm(), $payload, $secret);
    }

    protected function getHashAlgorithm(): string
    {
        return 'sha256';
    }
}
