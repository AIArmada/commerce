<?php

declare(strict_types=1);

use AIArmada\Chip\Data\PurchaseData;
use AIArmada\Chip\Drivers\ChipCollectClient;
use AIArmada\Chip\Exceptions\ChipApiException;
use AIArmada\Chip\Exceptions\ChipValidationException;
use AIArmada\Chip\Features\Collect\Actions\PurchasesApi;
use AIArmada\Chip\Features\Collect\Models\Purchase;
use AIArmada\Chip\Features\Collect\Persistence\PurchaseIdempotencyLedger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

function canonicalTestSort(mixed $value): mixed
{
    if (! is_array($value)) {
        return $value;
    }

    if (array_is_list($value)) {
        return array_map(fn (mixed $item): mixed => canonicalTestSort($item), $value);
    }

    ksort($value);

    foreach ($value as $key => $item) {
        $value[$key] = canonicalTestSort($item);
    }

    return $value;
}

function canonicalTestFingerprint(array $data): string
{
    return hash('sha256', json_encode(canonicalTestSort($data), JSON_THROW_ON_ERROR));
}

function idempotencyTestPayload(): array
{
    return [
        'client' => ['email' => 'buyer@example.com'],
        'purchase' => [
            'currency' => 'MYR',
            'products' => [['name' => 'Item', 'price' => 1000]],
            'subtotal_override' => 1000,
            'total_discount_override' => 0,
            'total_tax_override' => 0,
            'total_override' => 1000,
        ],
        'brand_id' => '01920000-0000-7000-8000-000000000806',
    ];
}

function idempotencyTestResponse(): array
{
    return [
        'id' => '01920000-0000-7000-8000-000000000807',
        'created_on' => 1704067200,
        'updated_on' => 1704070800,
        'client' => ['email' => 'buyer@example.com'],
        'purchase' => [
            'currency' => 'MYR',
            'total' => 1000,
            'products' => [[
                'name' => 'Item',
                'price' => 1000,
                'quantity' => 1,
                'discount' => 0,
                'tax_percent' => 0.0,
            ]],
        ],
        'brand_id' => '01920000-0000-7000-8000-000000000806',
        'issuer_details' => [],
        'transaction_data' => [],
        'status' => 'created',
        'status_history' => [],
        'company_id' => '01920000-0000-7000-8000-000000000808',
        'is_test' => true,
        'refund_availability' => 'all',
        'refundable_amount' => 1000,
        'payment_method_whitelist' => [],
    ];
}

beforeEach(function (): void {
    $this->client = Mockery::mock(ChipCollectClient::class);
    $this->client->shouldReceive('assertConfigured')->zeroOrMoreTimes();
});

it('does not reserve an idempotency stub until authentication is configured', function (): void {
    Http::fake(['*' => Http::response(idempotencyTestResponse(), 200)]);

    $payload = idempotencyTestPayload();
    $key = 'missing-credentials';
    $api = new PurchasesApi(null, new ChipCollectClient('', ''));

    expect(fn () => $api->create($payload, $key))
        ->toThrow(ChipApiException::class, 'CHIP Collect API key is not configured');
    expect(Purchase::query()->count())->toBe(0);
    Http::assertNothingSent();

    $configured = new PurchasesApi(null, new ChipCollectClient('configured-key', ''));

    expect($configured->create($payload, $key)->id)->toBe('01920000-0000-7000-8000-000000000807')
        ->and(Purchase::query()->count())->toBe(1)
        ->and($api->create($payload, $key)->id)->toBe('01920000-0000-7000-8000-000000000807');

    Http::assertSentCount(1);
});

it('preserves reconciliation for unresolved reservations even without credentials', function (): void {
    Http::fake();

    $payload = idempotencyTestPayload();
    $key = 'unresolved-without-credentials';
    $ledger = new PurchaseIdempotencyLedger;
    $ledger->reserve('01920000-0000-7000-8000-000000000806', $key, canonicalTestFingerprint($payload), $payload);

    $api = new PurchasesApi(null, new ChipCollectClient('', ''));

    expect(fn () => $api->create($payload, $key))
        ->toThrow(ChipValidationException::class);
    expect(Purchase::query()->count())->toBe(1);
    Http::assertNothingSent();
});

it('replays the canonical cached purchase without another provider request', function (): void {
    $cache = Cache::store('array');
    $cache->clear();
    $api = new PurchasesApi($cache, $this->client);
    $payload = idempotencyTestPayload();
    $key = 'canonical-cache-1';
    $cacheKey = (new ReflectionMethod($api, 'idempotencyCacheKey'))->invoke($api, '01920000-0000-7000-8000-000000000806', $key);
    $cache->put($cacheKey, [
        'fingerprint' => canonicalTestFingerprint($payload),
        'purchase' => idempotencyTestResponse(),
    ]);
    $this->client->shouldNotReceive('post');

    expect($api->create($payload, $key)->id)->toBe('01920000-0000-7000-8000-000000000807');
});

it('replays a canonical durable purchase without another provider request', function (): void {
    $cache = Cache::store('array');
    $cache->clear();
    $api = new PurchasesApi($cache, $this->client);
    $payload = idempotencyTestPayload();
    $ledger = new PurchaseIdempotencyLedger;
    $stub = $ledger->reserve('01920000-0000-7000-8000-000000000806', 'canonical-ledger-1', canonicalTestFingerprint($payload), $payload);
    $ledger->record($stub, PurchaseData::from(idempotencyTestResponse()));
    $this->client->shouldNotReceive('post');

    expect($api->create($payload, 'canonical-ledger-1')->id)->toBe('01920000-0000-7000-8000-000000000807');
});

it('fails closed on an incompatible stored fingerprint instead of creating another purchase', function (): void {
    $cache = Cache::store('array');
    $cache->clear();
    $api = new PurchasesApi($cache, $this->client);
    $payload = idempotencyTestPayload();
    $key = 'incompatible-fingerprint';
    $cacheKey = (new ReflectionMethod($api, 'idempotencyCacheKey'))->invoke($api, '01920000-0000-7000-8000-000000000806', $key);
    $cache->put($cacheKey, [
        'fingerprint' => hash('sha256', 'different payload'),
        'purchase' => idempotencyTestResponse(),
    ]);
    $this->client->shouldNotReceive('post');

    expect(fn () => $api->create($payload, $key))
        ->toThrow(ChipValidationException::class, 'different purchase payload');
});

it('keeps the checkout key projection deterministic and independent of request serialization', function (): void {
    $api = new PurchasesApi(null, $this->client);
    $projection = new ReflectionMethod($api, 'checkoutKeyFingerprint');

    expect($projection->invoke($api, [
        'client' => ['email' => 'buyer@example.com'],
        'purchase' => [
            'products' => [['name' => 'Item', 'price' => 1000]],
            'currency' => 'MYR',
        ],
        'brand_id' => '01920000-0000-7000-8000-000000000806',
    ]))->toBe('924f360980c98f9fd24906c4caaad19a0946d2e69944f0d25052accf59511396');
});

it('still rejects a reused key with a genuinely different payload', function (): void {
    $cache = Cache::store('array');
    $cache->clear();
    $api = new PurchasesApi($cache, $this->client);

    $posts = 0;
    $this->client->shouldReceive('post')
        ->zeroOrMoreTimes()
        ->andReturnUsing(function () use (&$posts): array {
            $posts++;

            return idempotencyTestResponse();
        });

    $api->create(idempotencyTestPayload(), 'canonical-conflict-1');

    expect($posts)->toBe(1);

    $different = idempotencyTestPayload();
    $different['purchase']['products'][0]['price'] = 2000;
    $different['purchase']['subtotal_override'] = 2000;
    $different['purchase']['total_override'] = 2000;

    expect(fn () => $api->create($different, 'canonical-conflict-1'))
        ->toThrow(ChipValidationException::class, 'different purchase payload');
    expect($posts)->toBe(1);
});

it('promotes the reservation to the provider purchase identity when the response is recorded', function (): void {
    $payload = idempotencyTestPayload();
    $ledger = new PurchaseIdempotencyLedger;
    $stub = $ledger->reserve('01920000-0000-7000-8000-000000000806', 'canonical-promote-1', canonicalTestFingerprint($payload), $payload);
    $stubId = (string) $stub->getKey();

    $ledger->record($stub, PurchaseData::from(idempotencyTestResponse()));

    expect(Purchase::query()->whereKey('01920000-0000-7000-8000-000000000807')->exists())->toBeTrue()
        ->and(Purchase::query()->whereKey($stubId)->exists())->toBeFalse()
        ->and(Purchase::query()->count())->toBe(1);
});

it('populates the full visible purchase row when promoting a reservation stub', function (): void {
    $payload = idempotencyTestPayload();
    $response = idempotencyTestResponse();
    $response['purchase']['metadata'] = ['provider_note' => 'kept'];
    $response['purchase']['notes'] = 'Promoted note';
    $response['invoice_url'] = 'https://gate.example/invoice';
    $response['checkout_url'] = 'https://gate.example/checkout';
    $response['reference'] = 'REF-PROMOTED';
    $response['transaction_data'] = ['payment_method' => 'fpx'];
    $response['status_history'] = [['status' => 'created', 'timestamp' => 1704067200]];

    $ledger = new PurchaseIdempotencyLedger;
    $stub = $ledger->reserve('01920000-0000-7000-8000-000000000806', 'canonical-promote-full', canonicalTestFingerprint($payload), $payload);
    $ledger->record($stub, PurchaseData::from($response));

    $promoted = Purchase::query()->whereKey('01920000-0000-7000-8000-000000000807')->firstOrFail();

    expect($promoted->total_minor)->toBe(1000)
        ->and($promoted->purchase['total'])->toBe(1000)
        ->and($promoted->client['email'])->toBe('buyer@example.com')
        ->and($promoted->reference)->toBe('REF-PROMOTED')
        ->and($promoted->invoice_url)->toBe('https://gate.example/invoice')
        ->and($promoted->checkout_url)->toBe('https://gate.example/checkout')
        ->and($promoted->payment_method)->toBe('fpx')
        ->and($promoted->status_history)->toBe([['status' => 'created', 'timestamp' => 1704067200]])
        ->and($promoted->getRawOriginal('created_on'))->toBe(1704067200)
        ->and($promoted->metadata['provider_note'])->toBe('kept')
        ->and($promoted->metadata['chip_idempotency']['response']['id'])->toBe('01920000-0000-7000-8000-000000000807');
});

it('adopts a webhook-first provider row instead of keeping a second purchase', function (): void {
    $payload = idempotencyTestPayload();
    $response = idempotencyTestResponse();

    $visible = new Purchase;
    $visible->forceFill([
        'id' => $response['id'],
        'type' => 'purchase',
        'created_on' => $response['created_on'],
        'updated_on' => $response['updated_on'],
        'client' => $response['client'],
        'purchase' => $response['purchase'],
        'brand_id' => $response['brand_id'],
        'issuer_details' => [],
        'transaction_data' => [],
        'status' => 'paid',
        'status_history' => [],
        'refund_availability' => 'all',
        'refundable_amount' => 1000,
        'metadata' => ['provider_note' => 'kept'],
    ])->save();

    $ledger = new PurchaseIdempotencyLedger;
    $stub = $ledger->reserve('01920000-0000-7000-8000-000000000806', 'canonical-adopt-1', canonicalTestFingerprint($payload), $payload);
    $stubId = (string) $stub->getKey();

    $ledger->record($stub, PurchaseData::from($response));

    $adopted = Purchase::query()->whereKey($response['id'])->firstOrFail();

    expect(Purchase::query()->whereKey($stubId)->exists())->toBeFalse()
        ->and(Purchase::query()->count())->toBe(1)
        ->and($adopted->status)->toBe('paid')
        ->and($adopted->metadata['provider_note'])->toBe('kept')
        ->and($adopted->metadata['chip_idempotency']['response']['id'])->toBe($response['id'])
        ->and($ledger->find('01920000-0000-7000-8000-000000000806', 'canonical-adopt-1', canonicalTestFingerprint($payload))->id)->toBe($response['id']);
});
