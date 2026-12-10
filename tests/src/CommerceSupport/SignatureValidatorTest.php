<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Features\Webhooks\Api\ProcessWebhookCall;
use AIArmada\CommerceSupport\Features\Webhooks\Api\ValidateWebhookSignature;
use Illuminate\Http\Request;
use Spatie\WebhookClient\Jobs\ProcessWebhookJob;
use Spatie\WebhookClient\Models\WebhookCall;
use Spatie\WebhookClient\SignatureValidator\SignatureValidator;
use Spatie\WebhookClient\WebhookConfig;
use Spatie\WebhookClient\WebhookProfile\ProcessEverythingWebhookProfile;

final class SupportBaseSignatureValidator implements SignatureValidator
{
    public function isValid(Request $request, WebhookConfig $config): bool
    {
        return app(ValidateWebhookSignature::class)->isValid(
            signature: $request->header('X-Support-Signature'),
            signingSecret: $config->signingSecret,
            payload: $request->getContent(),
            timestamp: null,
            enforceTimestamp: false,
            timestampToleranceSeconds: 300,
            hashAlgorithm: 'sha256',
        );
    }
}

final class SupportTimestampedSignatureValidator implements SignatureValidator
{
    public function isValid(Request $request, WebhookConfig $config): bool
    {
        return app(ValidateWebhookSignature::class)->isValid(
            signature: $request->header('X-Support-Signature'),
            signingSecret: $config->signingSecret,
            payload: $request->getContent(),
            timestamp: $request->header('X-Support-Timestamp'),
            enforceTimestamp: true,
            timestampToleranceSeconds: 300,
            hashAlgorithm: 'sha256',
        );
    }
}

final class SupportSignatureProcessorJob extends ProcessWebhookJob
{
    public function handle(): void
    {
        app(ProcessWebhookCall::class)->process(
            webhookCallId: (int) $this->webhookCall->getKey(),
            processEvent: function (string $eventType, array $payload): void {},
        );
    }
}

function supportSignatureConfig(): WebhookConfig
{
    return new WebhookConfig([
        'name' => 'support-test',
        'signing_secret' => 'test-secret',
        'signature_header_name' => 'X-Support-Signature',
        'signature_validator' => SupportBaseSignatureValidator::class,
        'webhook_profile' => ProcessEverythingWebhookProfile::class,
        'webhook_model' => WebhookCall::class,
        'process_webhook_job' => SupportSignatureProcessorJob::class,
    ]);
}

function supportSignedRequest(string $payload, string $signature, ?string $timestamp = null): Request
{
    $request = Request::create('/webhooks/support-test', 'POST', [], [], [], [], $payload);
    $request->headers->set('X-Support-Signature', $signature);

    if ($timestamp !== null) {
        $request->headers->set('X-Support-Timestamp', $timestamp);
    }

    return $request;
}

it('accepts plain and scheme-prefixed signatures', function (): void {
    $payload = '{"event":"ping"}';
    $hex = hash_hmac('sha256', $payload, 'test-secret');

    $validator = new SupportBaseSignatureValidator;

    expect($validator->isValid(supportSignedRequest($payload, $hex), supportSignatureConfig()))->toBeTrue()
        ->and($validator->isValid(supportSignedRequest($payload, 'sha256=' . $hex), supportSignatureConfig()))->toBeTrue()
        ->and($validator->isValid(supportSignedRequest($payload, 'SHA256=' . $hex), supportSignatureConfig()))->toBeTrue()
        ->and($validator->isValid(supportSignedRequest($payload, 'sha256='), supportSignatureConfig()))->toBeFalse()
        ->and($validator->isValid(supportSignedRequest($payload, 'deadbeef'), supportSignatureConfig()))->toBeFalse();
});

it('enforces the timestamp freshness window when opted in', function (): void {
    $payload = '{"event":"ping"}';
    $hex = hash_hmac('sha256', $payload, 'test-secret');

    $validator = new SupportTimestampedSignatureValidator;
    $now = (string) time();

    expect($validator->isValid(supportSignedRequest($payload, $hex, $now), supportSignatureConfig()))->toBeTrue()
        ->and($validator->isValid(supportSignedRequest($payload, $hex), supportSignatureConfig()))->toBeFalse()
        ->and($validator->isValid(supportSignedRequest($payload, $hex, 'not-a-time'), supportSignatureConfig()))->toBeFalse()
        ->and($validator->isValid(supportSignedRequest($payload, $hex, (string) (time() - 3600)), supportSignatureConfig()))->toBeFalse()
        ->and($validator->isValid(supportSignedRequest($payload, $hex, (string) (time() + 3600)), supportSignatureConfig()))->toBeFalse();
});
