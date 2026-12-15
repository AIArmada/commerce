<?php

declare(strict_types=1);

use AIArmada\Affiliates\Drivers\Payouts\PayPalProcessor;
use AIArmada\Affiliates\Drivers\Payouts\StripeConnectProcessor;
use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Enums\PayoutMethodType;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutReversal;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayoutMethod;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayoutOperation;
use AIArmada\Affiliates\Features\Payouts\Queries\PayoutRequestQuery;
use AIArmada\Affiliates\Features\Payouts\States\ProcessingPayout;
use AIArmada\Affiliates\States\Active;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function createProviderPayout(PayoutMethodType $type, array $details, int $amountMinor = 10_000): AffiliatePayout
{
    $affiliate = Affiliate::query()->create([
        'code' => 'PROVIDER-' . uniqid(),
        'name' => 'Provider Test Affiliate',
        'contact_email' => uniqid() . '@example.test',
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage,
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);

    $method = AffiliatePayoutMethod::query()->create([
        'affiliate_id' => $affiliate->id,
        'type' => $type,
        'details' => $details,
        'is_default' => true,
    ]);

    $operation = AffiliatePayoutOperation::query()->create([
        'affiliate_id' => $affiliate->id,
        'operation_key' => 'provider:' . uniqid(),
        'status' => 'submitting',
        'provider_method_type' => $type->value,
        'provider_route_reference' => 'single-payer',
        'provider_method_fingerprint' => hash('sha256', json_encode([$method->getKey(), $method->details], JSON_THROW_ON_ERROR)),
        'provider_method_snapshot' => ['id' => $method->getKey(), 'details' => $method->details],
        'amount_minor' => $amountMinor,
        'currency' => 'USD',
        'claimed_at' => now(),
    ]);

    $payout = AffiliatePayout::query()->create([
        'affiliate_payout_operation_id' => $operation->id,
        'reference' => 'PAY-' . uniqid(),
        'payee_type' => $affiliate->getMorphClass(),
        'payee_id' => $affiliate->id,
        'total_minor' => $amountMinor,
        'currency' => 'USD',
        'status' => ProcessingPayout::class,
    ]);

    $operation->forceFill(['affiliate_payout_id' => $payout->id])->save();

    return $payout->fresh(['payee']);
}

test('stripe uses the operation id as the provider idempotency key', function (): void {
    config()->set('affiliates.payouts.stripe.secret_key', 'sk_test_secret');
    $payout = createProviderPayout(PayoutMethodType::StripeConnect, ['stripe_account_id' => 'acct_123456']);

    $request = PayoutRequestQuery::fromPayout($payout);
    Http::fake(['api.stripe.com/*' => Http::response([
        'id' => 'tr_123',
        'object' => 'transfer',
        'transfer_group' => $request->operationId,
        'metadata' => ['payout_id' => $request->id, 'operation_id' => $request->operationId],
        'destination' => 'acct_123456',
        'amount' => $request->totalMinor - (new StripeConnectProcessor)->getFees($request->totalMinor, $request->currency),
        'currency' => 'usd',
        'reversed' => false,
        'amount_reversed' => 0,
    ], 200)]);

    $result = (new StripeConnectProcessor)->process(PayoutRequestQuery::fromPayout($payout));

    expect($result->getStatus())->toBe('completed')
        ->and($result->externalReference)->toBe('tr_123');

    Http::assertSent(function (Request $request) use ($payout): bool {
        return $request->url() === 'https://api.stripe.com/v1/transfers'
            && $request->hasHeader('Idempotency-Key', (string) $payout->affiliate_payout_operation_id);
    });
});

test('retryable stripe failures become unknown without exposing provider text', function (): void {
    config()->set('affiliates.payouts.stripe.secret_key', 'sk_test_secret');
    $payout = createProviderPayout(PayoutMethodType::StripeConnect, ['stripe_account_id' => 'acct_123456']);

    Http::fake(['api.stripe.com/*' => Http::response(['error' => ['message' => 'secret upstream detail']], 500)]);

    $result = (new StripeConnectProcessor)->process(PayoutRequestQuery::fromPayout($payout));

    expect($result->isUnknown())->toBeTrue()
        ->and($result->failureReason)->not->toContain('secret upstream detail');
});

test('paypal derives one stable sender batch identity from the operation', function (): void {
    config()->set('affiliates.payouts.paypal.client_id', 'client');
    config()->set('affiliates.payouts.paypal.client_secret', 'secret');
    $payout = createProviderPayout(PayoutMethodType::PayPal, ['email' => 'affiliate@example.test']);
    $expected = mb_substr(hash('sha256', (string) $payout->affiliate_payout_operation_id), 0, 30);

    Http::fake([
        'api-m.sandbox.paypal.com/v1/oauth2/token' => Http::response(['access_token' => 'token'], 200),
        'api-m.sandbox.paypal.com/v1/payments/payouts' => Http::response(['batch_header' => ['payout_batch_id' => 'BATCH-1']], 201),
    ]);

    $result = (new PayPalProcessor)->process(PayoutRequestQuery::fromPayout($payout));

    expect($result->isPending())->toBeTrue();
    Http::assertSent(function (Request $request) use ($expected): bool {
        return $request->url() === 'https://api-m.sandbox.paypal.com/v1/payments/payouts'
            && data_get($request->data(), 'sender_batch_header.sender_batch_id') === $expected
            && data_get($request->data(), 'items.0.sender_item_id') === $expected;
    });
});

test('stripe reversals are locally and remotely idempotent', function (): void {
    config()->set('affiliates.payouts.stripe.secret_key', 'sk_test_secret');
    $payout = createProviderPayout(PayoutMethodType::StripeConnect, ['stripe_account_id' => 'acct_123456']);
    $payout->external_reference = 'tr_123';
    $payout->save();

    $request = PayoutRequestQuery::fromPayout($payout);
    $net = $request->totalMinor - (new StripeConnectProcessor)->getFees($request->totalMinor, $request->currency);
    $transfer = [
        'id' => 'tr_123',
        'object' => 'transfer',
        'transfer_group' => $request->operationId,
        'metadata' => ['payout_id' => $request->id, 'operation_id' => $request->operationId],
        'destination' => 'acct_123456',
        'amount' => $net,
        'currency' => 'usd',
        'reversed' => false,
        'amount_reversed' => 0,
    ];
    Http::fake([
        'api.stripe.com/v1/transfers/tr_123' => Http::sequence()->push($transfer)->push(array_replace($transfer, ['reversed' => true, 'amount_reversed' => $net])),
        'api.stripe.com/v1/transfers/tr_123/reversals' => Http::response(['id' => 'trr_123', 'object' => 'transfer_reversal', 'transfer' => 'tr_123', 'amount' => $net, 'currency' => 'usd']),
    ]);
    $reverse = app(PayoutReversal::class);

    expect($reverse->reverse($payout->id))->toBeTrue()
        ->and($reverse->reverse($payout->id))->toBeTrue();

    Http::assertSentCount(3);
});

test('stripe reconciliation requires the exact unreversed transfer terms', function (string $field, mixed $value, string $status): void {
    config()->set('affiliates.payouts.stripe.secret_key', 'sk_test_secret');
    $payout = createProviderPayout(PayoutMethodType::StripeConnect, ['stripe_account_id' => 'acct_123456']);
    $payout->external_reference = 'tr_123';
    $payout->save();
    $processor = new StripeConnectProcessor;
    $request = PayoutRequestQuery::fromPayout($payout);
    $transfer = [
        'id' => 'tr_123',
        'object' => 'transfer',
        'transfer_group' => $request->operationId,
        'metadata' => ['payout_id' => $request->id, 'operation_id' => $request->operationId],
        'destination' => 'acct_123456',
        'amount' => $request->totalMinor - $processor->getFees($request->totalMinor, $request->currency),
        'currency' => 'usd',
        'reversed' => false,
        'amount_reversed' => 0,
    ];

    data_set($transfer, $field, $value);
    Http::fake(['api.stripe.com/*' => Http::response($transfer)]);

    expect($processor->getStatus($request)->status)->toBe($status);
})->with([
    ['id', 'tr_123', 'completed'],
    ['id', 'tr_other', 'unknown'],
    ['transfer_group', 'other-operation', 'unknown'],
    ['metadata.payout_id', 'other-payout', 'unknown'],
    ['destination', 'acct_other', 'unknown'],
    ['amount', 1, 'unknown'],
    ['currency', 'eur', 'unknown'],
    ['reversed', true, 'unknown'],
    ['amount_reversed', 1, 'unknown'],
]);

test('paypal reconciliation verifies the individual payment instead of only the batch status', function (string $field, mixed $value, string $status): void {
    config()->set('affiliates.payouts.paypal.client_id', 'client');
    config()->set('affiliates.payouts.paypal.client_secret', 'secret');
    $payout = createProviderPayout(PayoutMethodType::PayPal, ['email' => 'affiliate@example.test']);
    $payout->external_reference = 'BATCH-1';
    $payout->save();
    $processor = new PayPalProcessor;
    $request = PayoutRequestQuery::fromPayout($payout);
    $senderId = mb_substr(hash('sha256', (string) $request->operationId), 0, 30);
    $batch = [
        'total_items' => 1,
        'total_pages' => 1,
        'batch_header' => [
            'payout_batch_id' => 'BATCH-1',
            'batch_status' => 'SUCCESS',
            'sender_batch_header' => ['sender_batch_id' => $senderId],
        ],
        'items' => [[
            'payout_batch_id' => 'BATCH-1',
            'transaction_status' => 'SUCCESS',
            'payout_item' => [
                'sender_item_id' => $senderId,
                'recipient_type' => 'EMAIL',
                'receiver' => 'affiliate@example.test',
                'amount' => ['value' => '99.00', 'currency' => 'USD'],
            ],
        ]],
    ];

    data_set($batch, $field, $value);
    Http::fake([
        'api-m.sandbox.paypal.com/v1/oauth2/token' => Http::response(['access_token' => 'token']),
        'api-m.sandbox.paypal.com/v1/payments/payouts/BATCH-1' => Http::response($batch),
    ]);

    expect($processor->getStatus($request)->status)->toBe($status);
})->with([
    ['items.0.transaction_status', 'SUCCESS', 'completed'],
    ['items.0.transaction_status', 'FAILED', 'failed'],
    ['items.0.transaction_status', 'UNCLAIMED', 'unknown'],
    ['items.0.payout_item.receiver', 'other@example.test', 'unknown'],
    ['items.0.payout_item.amount.value', '1.00', 'unknown'],
    ['items.0.payout_item.amount.currency', 'EUR', 'unknown'],
    ['items.0.payout_item.sender_item_id', 'other-operation', 'unknown'],
    ['batch_header.sender_batch_header.sender_batch_id', 'other-batch', 'unknown'],
    ['total_items', 2, 'unknown'],
]);

test('stripe refuses an incomplete successful transfer response', function (): void {
    config()->set('affiliates.payouts.stripe.secret_key', 'sk_test_secret');
    $payout = createProviderPayout(PayoutMethodType::StripeConnect, ['stripe_account_id' => 'acct_123456']);
    Http::fake(['api.stripe.com/*' => Http::response(['id' => 'tr_123'])]);

    expect((new StripeConnectProcessor)->process(PayoutRequestQuery::fromPayout($payout))->isUnknown())->toBeTrue();
});
