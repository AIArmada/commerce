<?php

declare(strict_types=1);

use AIArmada\Chip\EntryPoints\Http\Controllers\WebhookController;
use AIArmada\Chip\Exceptions\WebhookVerificationException;
use AIArmada\Chip\Features\WebhookDelivery\Api\PublicKeyCache;
use AIArmada\Chip\Services\WebhookService;
use AIArmada\Chip\Webhooks\ChipSpatieSignatureValidator;
use AIArmada\Chip\Webhooks\VerifiedChipWebhookSignature;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Spatie\WebhookClient\WebhookConfig;
use Spatie\WebhookClient\WebhookConfigRepository;

final class CountingChipWebhookService extends WebhookService
{
    public int $calls = 0;

    public function verifySignature(Request | string $payloadOrRequest, ?string $signature = null, ?string $publicKey = null): bool
    {
        $this->calls++;

        return parent::verifySignature($payloadOrRequest, $signature, $publicKey);
    }
}

/**
 * @return array{private: OpenSSLAsymmetricKey, public: string}
 */
function chipWebhookKeyPair(): array
{
    $key = openssl_pkey_new([
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);

    if ($key === false) {
        throw new RuntimeException('Unable to generate webhook test key.');
    }

    $details = openssl_pkey_get_details($key);
    $public = $details['key'] ?? null;

    if (! is_string($public) || $public === '') {
        throw new RuntimeException('Unable to export webhook test public key.');
    }

    return ['private' => $key, 'public' => $public];
}

function chipWebhookRequest(string $body, OpenSSLAsymmetricKey $privateKey): Request
{
    openssl_sign($body, $signature, $privateKey, OPENSSL_ALGO_SHA256);

    return Request::create(
        '/chip/webhooks',
        'POST',
        [],
        [],
        [],
        ['CONTENT_TYPE' => 'application/json', 'HTTP_X_Signature' => base64_encode($signature)],
        $body,
    );
}

it('binds collect webhook verification to the brand key in owner mode', function (): void {
    $brandA = chipWebhookKeyPair();
    $brandB = chipWebhookKeyPair();

    config()->set('chip.owner.enabled', true);
    config()->set('chip.webhooks.verify_signature', true);
    config()->set('chip.webhooks.collect.brand_keys', [
        'brand-a' => $brandA['public'],
        'brand-b' => $brandB['public'],
    ]);

    $body = json_encode(['brand_id' => 'brand-a', 'event_type' => 'purchase.paid'], JSON_THROW_ON_ERROR);

    expect(app(WebhookService::class)->verifySignature(chipWebhookRequest($body, $brandA['private'])))->toBeTrue();

    $wrongBrandBody = json_encode(['brand_id' => 'brand-b', 'event_type' => 'purchase.paid'], JSON_THROW_ON_ERROR);

    expect(app(WebhookService::class)->verifySignature(chipWebhookRequest($wrongBrandBody, $brandA['private'])))->toBeFalse();
});

it('fails closed for an unknown brand when brand-bound verification is configured', function (): void {
    $brandA = chipWebhookKeyPair();

    config()->set('chip.owner.enabled', true);
    config()->set('chip.webhooks.verify_signature', true);
    config()->set('chip.webhooks.collect.brand_keys', ['brand-a' => $brandA['public']]);

    $body = json_encode(['brand_id' => 'brand-unknown', 'event_type' => 'purchase.paid'], JSON_THROW_ON_ERROR);

    expect(fn () => app(WebhookService::class)->verifySignature(chipWebhookRequest($body, $brandA['private'])))
        ->toThrow(WebhookVerificationException::class, 'public key is configured for the received brand');

    $validator = new ChipSpatieSignatureValidator;
    $config = Mockery::mock(WebhookConfig::class);

    expect($validator->isValid(chipWebhookRequest($body, $brandA['private']), $config))->toBeFalse();
});

it('verifies an incoming collect webhook exactly once before owner resolution', function (): void {
    $brandA = chipWebhookKeyPair();

    config()->set('chip.owner.enabled', false);
    config()->set('chip.webhooks.verify_signature', true);
    config()->set('chip.webhooks.collect.webhook_keys', ['webhook-a' => $brandA['public']]);
    config()->set('queue.default', 'sync');

    $service = new CountingChipWebhookService;
    app()->instance(WebhookService::class, $service);

    $body = json_encode(['id' => 'signature-once', 'brand_id' => 'brand-a', 'event_type' => 'purchase.paid'], JSON_THROW_ON_ERROR);
    $request = chipWebhookRequest($body, $brandA['private']);

    Queue::fake();

    $response = (new WebhookController)->handle($request);

    expect($response->getStatusCode())->toBe(200)
        ->and($service->calls)->toBe(1)
        ->and(app(WebhookConfigRepository::class)->getConfig('chip.webhook')?->signatureValidator)->toBeInstanceOf(ChipSpatieSignatureValidator::class);
});

it('rejects an invalid signature before resolving an unknown owner', function (): void {
    $brandA = chipWebhookKeyPair();
    $wrongKey = chipWebhookKeyPair();

    config()->set('chip.owner.enabled', true);
    config()->set('chip.webhooks.verify_signature', true);
    config()->set('chip.webhooks.collect.brand_keys', ['brand-a' => $brandA['public']]);
    config()->set('chip.owner.webhook_brand_id_map', ['brand-a' => ['owner_type' => 'invalid-model', 'owner_id' => 'invalid-id']]);

    $service = new CountingChipWebhookService;
    app()->instance(WebhookService::class, $service);

    $body = json_encode(['brand_id' => 'brand-a', 'event_type' => 'purchase.paid'], JSON_THROW_ON_ERROR);
    $request = chipWebhookRequest($body, $wrongKey['private']);

    expect((new WebhookController)->handle($request)->getStatusCode())->toBe(401)
        ->and($service->calls)->toBe(1);
});

final class RecordingPublicKeyCache implements PublicKeyCache
{
    /** @var array<int, string> */
    public array $keys = [];

    public function remember(string $cacheKey, Closure $fetch): string
    {
        $this->keys[] = $cacheKey;

        return $fetch();
    }
}

it('scopes dynamic public key cache keys to the owner and credential context', function (): void {
    $cache = new RecordingPublicKeyCache;
    app()->instance(PublicKeyCache::class, $cache);

    config()->set('chip.owner.enabled', true);
    config()->set('chip.collect.public_key', 'company-public-key');

    $ownerA = new class extends Model
    {
        public function getMorphClass(): string
        {
            return 'team';
        }

        public function getKey(): string
        {
            return 'team-a';
        }
    };

    $ownerB = new class extends Model
    {
        public function getMorphClass(): string
        {
            return 'team';
        }

        public function getKey(): string
        {
            return 'team-b';
        }
    };

    $service = app(WebhookService::class);

    OwnerContext::withOwner($ownerA, fn () => $service->getPublicKey());
    OwnerContext::withOwner($ownerB, fn () => $service->getPublicKey());

    expect($cache->keys)->toHaveCount(2)
        ->and($cache->keys[0])->not->toBe($cache->keys[1]);
});

it('binds the verified signature proof to its configuration and configured header', function (): void {
    $key = chipWebhookKeyPair();
    config()->set('chip.owner.enabled', false);
    config()->set('chip.webhooks.verify_signature', true);
    config()->set('chip.webhooks.collect.webhook_keys', ['webhook-a' => $key['public']]);
    $config = clone app(WebhookConfigRepository::class)->getConfig('chip.webhook');
    $config->signatureHeaderName = 'X-Custom-Signature';
    $request = chipWebhookRequest('{"id":"proof","event_type":"purchase.paid"}', $key['private']);
    $request->headers->set('X-Custom-Signature', $request->headers->get('X-Signature'));
    $request->headers->remove('X-Signature');
    $proof = VerifiedChipWebhookSignature::verify($request, $config);

    expect($proof)->not->toBeNull()
        ->and($proof->isValid($request, $config))->toBeTrue();

    $other = clone $config;
    $other->name = 'another.webhook';
    expect($proof->isValid($request, $other))->toBeFalse();
    $other = clone $config;
    $other->signatureHeaderName = 'X-Other-Signature';
    expect($proof->isValid($request, $other))->toBeFalse();

    $request->headers->set('X-Custom-Signature', 'tampered');
    expect($proof->isValid($request, $config))->toBeFalse();
});
