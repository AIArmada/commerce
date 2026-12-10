<?php

declare(strict_types=1);

use AIArmada\Chip\Data\ClientDetailsData;
use AIArmada\Chip\Data\ProductData;
use AIArmada\Chip\Drivers\ChipCollectClient;
use AIArmada\Chip\Features\Collect\Actions\PurchasesApi;
use Illuminate\Support\Facades\Cache;

/**
 * ADVERSARY PROOF — Attack 1 sibling: keyless `createCheckoutPurchase()`
 * fails OPEN.
 *
 * Setup purchases fail CLOSED without a key (`createSetupPurchase` and
 * `ChipGateway::createSetupIntent` both throw). `createCheckoutPurchase()`,
 * by contrast, silently proceeds with no idempotency key when no `reference`
 * option is supplied (`PurchasesApi::create()` falls through to the
 * unprotected `postCreate()`), so a plain retry double-posts even with a
 * healthy cache. Same entrypoint class as the prime window, opposite
 * default.
 *
 * Mock seam: HTTP client only (`ChipCollectClient`).
 */
function adversaryKeylessPurchaseResponse(array $overrides = []): array
{
    return array_replace_recursive([
        'id' => '018f0000-0000-7000-8000-000000000140',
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
        'brand_id' => '018f0000-0000-7000-8000-000000000141',
        'issuer_details' => [],
        'transaction_data' => [],
        'status' => 'created',
        'status_history' => [],
        'company_id' => '018f0000-0000-7000-8000-000000000142',
        'is_test' => true,
        'refund_availability' => 'all',
        'refundable_amount' => 1000,
        'payment_method_whitelist' => [],
    ], $overrides);
}

it('refuses to create a keyless checkout purchase instead of posting it unprotected', function (): void {
    $client = Mockery::mock(ChipCollectClient::class);
    $client->shouldReceive('assertConfigured')->zeroOrMoreTimes();
    $posts = 0;

    $client->shouldReceive('getBrandId')->zeroOrMoreTimes()->andReturn('018f0000-0000-7000-8000-000000000141');
    $client->shouldReceive('post')
        ->zeroOrMoreTimes()
        ->with('purchases/', Mockery::any(), Mockery::on(function ($headers): bool {
            return str_starts_with($headers['Idempotency-Key'] ?? '', 'checkout-');
        }))
        ->andReturnUsing(function () use (&$posts): array {
            $posts++;

            return adversaryKeylessPurchaseResponse();
        });

    $cache = Cache::store('chip-purchase-cache');
    $cache->clear();
    $api = new PurchasesApi($client, true);

    $products = [ProductData::from(['name' => 'Item', 'price' => 1000, 'currency' => 'MYR'])];
    $customer = ClientDetailsData::from(['email' => 'buyer@example.com']);

    $api->createCheckoutPurchase($products, $customer);
    $api->createCheckoutPurchase($products, $customer);

    expect($posts)->toBe(1, 'Keyless checkout purchase posted twice with a healthy cache: retries are unprotected.');
});
