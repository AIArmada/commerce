<?php

declare(strict_types=1);

use AIArmada\Chip\Data\ClientData;
use AIArmada\Chip\Data\ClientDetailsData;
use AIArmada\Chip\Data\CompanyStatementData;
use AIArmada\Chip\Data\PaymentData;
use AIArmada\Chip\Data\ProductData;
use AIArmada\Chip\Data\PurchaseData;
use AIArmada\Chip\Drivers\ChipCollectClient;
use AIArmada\Chip\Exceptions\ChipValidationException;
use AIArmada\Chip\Services\ChipCollectService;
use AIArmada\Chip\Services\SubscriptionService;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Cache;

beforeEach(function (): void {
    $this->client = Mockery::mock(ChipCollectClient::class);
    $this->client->shouldReceive('assertConfigured')->zeroOrMoreTimes();
    $this->service = new ChipCollectService($this->client);
});

function chipCollectPurchaseResponse(array $overrides = []): array
{
    $base = [
        'id' => '018f0000-0000-7000-8000-000000000385',
        'type' => 'purchase',
        'created_on' => strtotime('2024-01-01T00:00:00Z'),
        'updated_on' => strtotime('2024-01-01T00:05:00Z'),
        'client' => [
            'email' => 'buyer@example.com',
        ],
        'purchase' => [
            'currency' => 'MYR',
            'products' => [[
                'name' => 'Test Product',
                'price' => 1000,
                'quantity' => 1,
            ]],
        ],
        'brand_id' => '018f0000-0000-7000-8000-000000000382',
        'issuer_details' => [],
        'transaction_data' => [],
        'status' => 'created',
        'status_history' => [],
        'company_id' => '018f0000-0000-7000-8000-000000000383',
        'is_test' => true,
        'client_id' => 'client_123',
        'send_receipt' => false,
        'is_recurring_token' => false,
        'recurring_token' => null,
        'skip_capture' => false,
        'force_recurring' => false,
        'reference_generated' => 'REF_123',
        'reference' => null,
        'notes' => null,
        'issued' => null,
        'due' => null,
        'refund_availability' => 'all',
        'refundable_amount' => 1000,
        'payment_method_whitelist' => [],
        'currency_conversion' => null,
        'success_redirect' => null,
        'failure_redirect' => null,
        'cancel_redirect' => null,
        'success_callback' => null,
        'creator_agent' => 'Laravel Package',
        'platform' => 'api',
        'product' => 'purchases',
        'created_from_ip' => null,
        'invoice_url' => null,
        'checkout_url' => 'https://gate.chip-in.asia/checkout/018f0000-0000-7000-8000-000000000385',
        'direct_post_url' => null,
        'marked_as_paid' => false,
        'order_id' => null,
    ];

    return array_replace_recursive($base, $overrides);
}

function chipCollectPaymentResponse(array $overrides = []): array
{
    $base = [
        'id' => 'payment_123',
        'type' => 'payment',
        'created_on' => strtotime('2024-01-01T00:00:00Z'),
        'updated_on' => strtotime('2024-01-01T00:05:00Z'),
        'client' => [
            'email' => 'buyer@example.com',
        ],
        'payment' => [
            'amount' => 500,
            'currency' => 'MYR',
            'net_amount' => 500,
            'fee_amount' => 0,
            'pending_amount' => 0,
            'payment_type' => 'refund',
            'is_outgoing' => true,
            'paid_on' => strtotime('2024-01-01T00:05:00Z'),
            'remote_paid_on' => strtotime('2024-01-01T00:05:00Z'),
        ],
        'transaction_data' => [],
        'related_to' => [
            'type' => 'purchase',
            'id' => '018f0000-0000-7000-8000-000000000385',
        ],
        'reference_generated' => 'REFUND_123',
        'reference' => 'REF_123',
        'account_id' => 'account_123',
        'company_id' => '018f0000-0000-7000-8000-000000000383',
        'is_test' => true,
        'user_id' => null,
        'brand_id' => '018f0000-0000-7000-8000-000000000382',
        'status' => 'refunded',
    ];

    return array_replace_recursive($base, $overrides);
}

describe('ChipCollectService Public Key', function (): void {
    it('returns the public key as a PEM string', function (): void {
        $pemString = "-----BEGIN PUBLIC KEY-----\nMIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEA7...\n-----END PUBLIC KEY-----\n";
        $this->client->shouldReceive('get')
            ->with('public_key/')
            ->andReturn($pemString);

        $publicKey = $this->service->getPublicKey();

        expect($publicKey)->toBeString();
        expect($publicKey)->toContain('BEGIN PUBLIC KEY');
        expect($publicKey)->toContain('END PUBLIC KEY');
    });
});

describe('ChipCollectService Purchase Management', function (): void {
    it('can create a purchase', function (): void {
        $purchaseData = [
            'id' => '018f0000-0000-7000-8000-000000000385',
            'type' => 'payment',
            'created_on' => '2024-01-01T12:00:00Z',
            'updated_on' => '2024-01-01T12:00:00Z',
            'client' => [
                'id' => 'client_123',
                'email' => 'test@example.com',
            ],
            'purchase' => [
                'currency' => 'MYR',
                'products' => [
                    [
                        'name' => 'Test Product',
                        'price' => 10000,
                        'quantity' => 1,
                    ],
                ],
            ],
            'brand_id' => '018f0000-0000-7000-8000-000000000380',
            'payment' => null,
            'issuer_details' => [],
            'transaction_data' => [],
            'status' => 'created',
            'status_history' => [],
            'viewed_on' => null,
            'company_id' => '018f0000-0000-7000-8000-000000000383',
            'is_test' => true,
            'user_id' => null,
            'billing_template_id' => null,
            'client_id' => 'client_123',
            'send_receipt' => true,
            'is_recurring_token' => false,
            'recurring_token' => null,
            'skip_capture' => false,
            'force_recurring' => false,
            'reference_generated' => 'REF_123',
            'reference' => 'ORDER_001',
            'notes' => null,
            'issued' => null,
            'due' => null,
            'refund_availability' => 'full',
            'refundable_amount' => 10000,
            'currency_conversion' => null,
            'payment_method_whitelist' => [],
            'success_redirect' => null,
            'failure_redirect' => null,
            'cancel_redirect' => null,
            'success_callback' => null,
            'creator_agent' => 'Laravel Package',
            'platform' => 'api',
            'product' => 'CHIP',
            'created_from_ip' => null,
            'invoice_url' => null,
            'checkout_url' => 'https://gate.chip-in.asia/checkout/018f0000-0000-7000-8000-000000000385',
            'direct_post_url' => null,
            'marked_as_paid' => false,
            'order_id' => null,
        ];

        $requestData = [
            'client' => ['email' => 'test@example.com'],
            'purchase' => [
                'currency' => 'MYR',
                'products' => [
                    ['name' => 'Test Product', 'price' => 10000, 'quantity' => 1],
                ],
            ],
            'brand_id' => '018f0000-0000-7000-8000-000000000380',
            'reference' => 'ORDER_001',
        ];

        $this->client->shouldReceive('post')
            ->with('purchases/', $requestData, ['Idempotency-Key' => 'ORDER_001'])
            ->andReturn($purchaseData);

        $purchase = $this->service->createPurchase($requestData);

        expect($purchase)->toBeInstanceOf(PurchaseData::class);
        expect($purchase->id)->toBe('018f0000-0000-7000-8000-000000000385');
        expect($purchase->status)->toBe('created');
        expect($purchase->reference)->toBe('ORDER_001');
    });

    it('dedupes repeat creates on the separate idempotency argument', function (): void {
        $cache = Cache::store('array');
        $cache->clear();
        $service = new ChipCollectService($this->client, $cache);
        $requestData = [
            'client' => ['email' => 'test@example.com'],
            'purchase' => [
                'currency' => 'MYR',
                'products' => [
                    ['name' => 'Test Product', 'price' => 10000, 'quantity' => 1],
                ],
            ],
            'brand_id' => '018f0000-0000-7000-8000-000000000380',
        ];

        $this->client->shouldReceive('post')
            ->once()
            ->andReturn(chipCollectPurchaseResponse());

        $first = $service->createPurchase($requestData, 'idem-key-1');
        $second = $service->createPurchase($requestData, 'idem-key-1');

        expect($second->id)->toBe($first->id);
    });

    it('accepts an existing client reference without client payload', function (): void {
        $purchaseData = [
            'id' => 'purchase_456',
            'type' => 'payment',
            'created_on' => '2024-01-01T12:00:00Z',
            'updated_on' => '2024-01-01T12:00:00Z',
            'client' => [
                'id' => '018f0000-0000-7000-8000-000000000386',
                'email' => 'existing@example.com',
            ],
            'purchase' => [
                'currency' => 'MYR',
                'products' => [
                    [
                        'name' => 'Existing Customer Product',
                        'price' => 20000,
                        'quantity' => 1,
                    ],
                ],
            ],
            'brand_id' => '018f0000-0000-7000-8000-000000000380',
            'payment' => null,
            'issuer_details' => [],
            'transaction_data' => [],
            'status' => 'created',
            'status_history' => [],
            'viewed_on' => null,
            'company_id' => '018f0000-0000-7000-8000-000000000384',
            'is_test' => true,
            'client_id' => '018f0000-0000-7000-8000-000000000386',
            'send_receipt' => false,
            'is_recurring_token' => false,
            'skip_capture' => false,
            'force_recurring' => false,
            'reference_generated' => 'REF_456',
            'refund_availability' => 'all',
            'refundable_amount' => 20000,
            'currency_conversion' => null,
            'payment_method_whitelist' => [],
            'success_redirect' => null,
            'failure_redirect' => null,
            'cancel_redirect' => null,
            'creator_agent' => 'Laravel Package',
            'platform' => 'api',
            'product' => 'CHIP',
            'created_from_ip' => null,
            'invoice_url' => null,
            'checkout_url' => 'https://gate.chip-in.asia/checkout/purchase_456',
            'direct_post_url' => null,
            'marked_as_paid' => false,
            'order_id' => null,
        ];

        $requestData = [
            'client_id' => '018f0000-0000-7000-8000-000000000386',
            'purchase' => [
                'currency' => 'MYR',
                'products' => [
                    ['name' => 'Existing Customer Product', 'price' => 20000, 'quantity' => 1],
                ],
            ],
            'brand_id' => '018f0000-0000-7000-8000-000000000380',
        ];

        $this->client->shouldReceive('post')
            ->with('purchases/', $requestData)
            ->andReturn($purchaseData);

        $purchase = $this->service->createPurchase($requestData);

        expect($purchase)->toBeInstanceOf(PurchaseData::class);
        expect($purchase->client_id)->toBe('018f0000-0000-7000-8000-000000000386');
        expect($purchase->client->email)->toBe('existing@example.com');
    });

    it('can retrieve a purchase', function (): void {
        $purchaseData = [
            'id' => '018f0000-0000-7000-8000-000000000385',
            'type' => 'payment',
            'created_on' => '2024-01-01T12:00:00Z',
            'updated_on' => '2024-01-01T12:00:00Z',
            'client' => [
                'id' => 'client_123',
                'email' => 'test@example.com',
            ],
            'purchase' => [
                'currency' => 'MYR',
                'products' => [
                    [
                        'name' => 'Test Product',
                        'price' => 10000,
                        'quantity' => 1,
                    ],
                ],
            ],
            'brand_id' => '018f0000-0000-7000-8000-000000000380',
            'payment' => null,
            'issuer_details' => [],
            'transaction_data' => [],
            'status' => 'paid',
            'status_history' => [],
            'viewed_on' => null,
            'company_id' => '018f0000-0000-7000-8000-000000000383',
            'is_test' => true,
            'user_id' => null,
            'billing_template_id' => null,
            'client_id' => 'client_123',
            'send_receipt' => true,
            'is_recurring_token' => false,
            'recurring_token' => null,
            'skip_capture' => false,
            'force_recurring' => false,
            'reference_generated' => 'REF_123',
            'reference' => 'ORDER_001',
            'notes' => null,
            'issued' => null,
            'due' => null,
            'refund_availability' => 'full',
            'refundable_amount' => 10000,
            'currency_conversion' => null,
            'payment_method_whitelist' => [],
            'success_redirect' => null,
            'failure_redirect' => null,
            'cancel_redirect' => null,
            'success_callback' => null,
            'creator_agent' => 'Laravel Package',
            'platform' => 'api',
            'product' => 'CHIP',
            'created_from_ip' => null,
            'invoice_url' => null,
            'checkout_url' => 'https://gate.chip-in.asia/checkout/018f0000-0000-7000-8000-000000000385',
            'direct_post_url' => null,
            'marked_as_paid' => false,
            'order_id' => null,
        ];

        $this->client->shouldReceive('get')
            ->with('purchases/018f0000-0000-7000-8000-000000000385/')
            ->andReturn($purchaseData);

        $purchase = $this->service->getPurchase('018f0000-0000-7000-8000-000000000385');

        expect($purchase)->toBeInstanceOf(PurchaseData::class);
        expect($purchase->id)->toBe('018f0000-0000-7000-8000-000000000385');
        expect($purchase->status)->toBe('paid');
    });

    it('can cancel a purchase', function (): void {
        $purchaseData = [
            'id' => '018f0000-0000-7000-8000-000000000385',
            'type' => 'payment',
            'created_on' => '2024-01-01T12:00:00Z',
            'updated_on' => '2024-01-01T12:00:00Z',
            'client' => [
                'id' => 'client_123',
                'email' => 'test@example.com',
            ],
            'purchase' => [
                'currency' => 'MYR',
                'products' => [
                    [
                        'name' => 'Test Product',
                        'price' => 10000,
                        'quantity' => 1,
                    ],
                ],
            ],
            'brand_id' => '018f0000-0000-7000-8000-000000000380',
            'payment' => null,
            'issuer_details' => [],
            'transaction_data' => [],
            'status' => 'cancelled',
            'status_history' => [],
            'viewed_on' => null,
            'company_id' => '018f0000-0000-7000-8000-000000000383',
            'is_test' => true,
            'user_id' => null,
            'billing_template_id' => null,
            'client_id' => 'client_123',
            'send_receipt' => true,
            'is_recurring_token' => false,
            'recurring_token' => null,
            'skip_capture' => false,
            'force_recurring' => false,
            'reference_generated' => 'REF_123',
            'reference' => 'ORDER_001',
            'notes' => null,
            'issued' => null,
            'due' => null,
            'refund_availability' => 'none',
            'refundable_amount' => 0,
            'currency_conversion' => null,
            'payment_method_whitelist' => [],
            'success_redirect' => null,
            'failure_redirect' => null,
            'cancel_redirect' => null,
            'success_callback' => null,
            'creator_agent' => 'Laravel Package',
            'platform' => 'api',
            'product' => 'CHIP',
            'created_from_ip' => null,
            'invoice_url' => null,
            'checkout_url' => 'https://gate.chip-in.asia/checkout/018f0000-0000-7000-8000-000000000385',
            'direct_post_url' => null,
            'marked_as_paid' => false,
            'order_id' => null,
        ];

        $this->client->shouldReceive('post')
            ->with('purchases/018f0000-0000-7000-8000-000000000385/cancel/')
            ->andReturn($purchaseData);

        $purchase = $this->service->cancelPurchase('018f0000-0000-7000-8000-000000000385');

        expect($purchase)->toBeInstanceOf(PurchaseData::class);
        expect($purchase->status)->toBe('cancelled');
    });

    it('rejects malformed effective brand IDs before looking up payment methods', function (mixed $brandId): void {
        $this->client->shouldNotReceive('get');

        expect(fn () => $this->service->getPaymentMethods(['brand_id' => $brandId]))
            ->toThrow(ChipValidationException::class, 'brand_id is required');
    })->with([[''], ['   '], [123], [true], [['invalid']]]);

    it('can get payment methods', function (): void {
        $paymentMethods = [
            'available_payment_methods' => ['fpx', 'visa', 'mastercard'],
            'names' => [
                'fpx' => 'FPX Online Banking',
                'visa' => 'Visa',
                'mastercard' => 'Mastercard',
            ],
        ];

        $this->client->shouldReceive('get')
            ->with('payment_methods/?brand_id=test_brand&currency=MYR&amount=1000')
            ->andReturn($paymentMethods);

        $result = $this->service->getPaymentMethods(['brand_id' => 'test_brand', 'currency' => 'MYR']);

        expect($result)->toBe($paymentMethods);
        expect($result['available_payment_methods'])->toContain('fpx');
    });

    it('automatically uses configured brand_id and currency for payment methods', function (): void {
        config(['chip.defaults.currency' => 'MYR']);

        $paymentMethods = [
            'available_payment_methods' => ['fpx', 'visa'],
        ];

        $this->client->shouldReceive('getBrandId')
            ->andReturn('configured_brand_id');

        $this->client->shouldReceive('get')
            ->with('payment_methods/?brand_id=configured_brand_id&currency=MYR&amount=1000')
            ->andReturn($paymentMethods);

        $result = $this->service->getPaymentMethods();

        expect($result)->toBe($paymentMethods);
        expect($result['available_payment_methods'])->toContain('fpx');
    });

    it('allows overriding brand_id and currency for payment methods', function (): void {
        config(['chip.defaults.currency' => 'MYR']);

        $paymentMethods = [
            'available_payment_methods' => ['visa'],
        ];

        $this->client->shouldReceive('getBrandId')
            ->andReturn('configured_brand_id');

        $this->client->shouldReceive('get')
            ->with('payment_methods/?brand_id=override_brand&currency=SGD&amount=1000')
            ->andReturn($paymentMethods);

        $result = $this->service->getPaymentMethods(['brand_id' => 'override_brand', 'currency' => 'SGD']);

        expect($result)->toBe($paymentMethods);
    });

    it('uses cache repository when available for payment methods', function (): void {
        config(['chip.defaults.currency' => 'MYR']);

        $cache = Mockery::mock(CacheRepository::class);
        $service = new ChipCollectService($this->client, $cache);

        $filters = ['brand_id' => 'test_brand', 'currency' => 'MYR'];
        $paymentMethods = ['available_payment_methods' => ['visa']];

        $this->client->shouldReceive('get')
            ->once()
            ->with('payment_methods/?brand_id=test_brand&currency=MYR&amount=1000')
            ->andReturn($paymentMethods);

        $cache->shouldReceive('remember')
            ->once()
            ->with(
                Mockery::type('string'),
                Mockery::on(function ($ttl) {
                    $expected = config('chip.cache.ttl.payment_methods') ?? config('chip.cache.default_ttl', 3600);

                    return $ttl === $expected;
                }),
                Mockery::type('callable')
            )
            ->andReturnUsing(function ($key, $ttl, $callback) {
                return $callback();
            });

        $result = $service->getPaymentMethods($filters);

        expect($result)->toBe($paymentMethods);
    });
});

describe('ChipCollectService Client Management', function (): void {
    it('can create a client', function (): void {
        $clientData = [
            'id' => 'client_123',
            'email' => 'john@example.com',
            'phone' => '+60123456789',
            'full_name' => 'John Doe',
            'personal_code' => null,
            'brand_id' => '018f0000-0000-7000-8000-000000000380',
            'created_on' => '2024-01-01T12:00:00Z',
            'updated_on' => '2024-01-01T12:00:00Z',
        ];

        $requestData = [
            'email' => 'john@example.com',
            'phone' => '+60123456789',
            'full_name' => 'John Doe',
        ];

        $this->client->shouldReceive('post')
            ->with('clients/', $requestData)
            ->andReturn($clientData);

        $client = $this->service->createClient($requestData);

        expect($client)->toBeInstanceOf(ClientData::class);
        expect($client->id)->toBe('client_123');
        expect($client->email)->toBe('john@example.com');
        expect($client->full_name)->toBe('John Doe');
    });

    it('can retrieve a client', function (): void {
        $clientData = [
            'id' => 'client_123',
            'email' => 'john@example.com',
            'phone' => '+60123456789',
            'full_name' => 'John Doe',
            'personal_code' => null,
            'brand_id' => '018f0000-0000-7000-8000-000000000380',
            'created_on' => '2024-01-01T12:00:00Z',
            'updated_on' => '2024-01-01T12:00:00Z',
        ];

        $this->client->shouldReceive('get')
            ->with('clients/client_123/')
            ->andReturn($clientData);

        $client = $this->service->getClient('client_123');

        expect($client)->toBeInstanceOf(ClientData::class);
        expect($client->id)->toBe('client_123');
        expect($client->full_name)->toBe('John Doe');
    });

    it('can list clients', function (): void {
        $clientsData = [
            [
                'id' => 'client_123',
                'email' => 'john@example.com',
                'full_name' => 'John Doe',
            ],
            [
                'id' => '018f0000-0000-7000-8000-000000000386',
                'email' => 'jane@example.com',
                'full_name' => 'Jane Smith',
            ],
        ];

        $this->client->shouldReceive('get')
            ->with('clients/')
            ->andReturn($clientsData);

        $clients = $this->service->listClients();

        expect($clients)->toBe($clientsData);
        expect($clients)->toHaveCount(2);
    });
});

describe('ChipCollectService Purchase Actions', function (): void {
    it('returns PaymentData for a completed refund', function (): void {
        $this->client->shouldReceive('post')
            ->once()
            ->with('purchases/018f0000-0000-7000-8000-000000000385/refund/', ['amount' => 500])
            ->andReturn(chipCollectPaymentResponse([
                'id' => 'payment_refund_123',
                'related_to' => ['type' => 'purchase', 'id' => '018f0000-0000-7000-8000-000000000385'],
                'payment' => ['amount' => 500],
            ]));

        $refund = $this->service->refundPurchase('018f0000-0000-7000-8000-000000000385', 500);

        expect($refund)->toBeInstanceOf(PaymentData::class);
        expect($refund->getPaymentId())->toBe('payment_refund_123');
        expect($refund->getRelatedPurchaseId())->toBe('018f0000-0000-7000-8000-000000000385');
        expect($refund->getAmountInCents())->toBe(500);
    });

    it('returns PurchaseData for a pending refund', function (): void {
        $this->client->shouldReceive('post')
            ->once()
            ->with('purchases/018f0000-0000-7000-8000-000000000385/refund/', ['amount' => 500])
            ->andReturn(chipCollectPurchaseResponse(['status' => 'pending_refund', 'refundable_amount' => 500]));

        $purchase = $this->service->refundPurchase('018f0000-0000-7000-8000-000000000385', 500);

        expect($purchase)->toBeInstanceOf(PurchaseData::class);
        expect($purchase->status)->toBe('pending_refund');
        expect($purchase->getRefundableAmountInCents())->toBe(500);
    });

    it('can charge a recurring purchase using a token', function (): void {
        $this->client->shouldReceive('post')
            ->once()
            ->with('purchases/018f0000-0000-7000-8000-000000000385/charge/', ['recurring_token' => 'rt_456'])
            ->andReturn(chipCollectPurchaseResponse(['id' => '018f0000-0000-7000-8000-000000000385', 'is_recurring_token' => true]));

        $purchase = $this->service->chargePurchase('018f0000-0000-7000-8000-000000000385', 'rt_456');

        expect($purchase->id)->toBe('018f0000-0000-7000-8000-000000000385');
        expect($purchase->is_recurring_token)->toBeTrue();
    });

    it('can capture a purchase without specifying an amount', function (): void {
        $this->client->shouldReceive('post')
            ->once()
            ->with('purchases/018f0000-0000-7000-8000-000000000385/capture/', [])
            ->andReturn(chipCollectPurchaseResponse(['status' => 'paid']));

        $purchase = $this->service->capturePurchase('018f0000-0000-7000-8000-000000000385');

        expect($purchase->status)->toBe('paid');
    });

    it('can release a purchase', function (): void {
        $this->client->shouldReceive('post')
            ->once()
            ->with('purchases/018f0000-0000-7000-8000-000000000385/release/')
            ->andReturn(chipCollectPurchaseResponse(['status' => 'released']));

        $purchase = $this->service->releasePurchase('018f0000-0000-7000-8000-000000000385');

        expect($purchase->status)->toBe('released');
    });

    it('can mark a purchase as paid without timestamp', function (): void {
        $this->client->shouldReceive('post')
            ->once()
            ->with('purchases/018f0000-0000-7000-8000-000000000385/mark_as_paid/', [])
            ->andReturn(chipCollectPurchaseResponse(['status' => 'paid', 'marked_as_paid' => true]));

        $purchase = $this->service->markPurchaseAsPaid('018f0000-0000-7000-8000-000000000385');

        expect($purchase->status)->toBe('paid');
        expect($purchase->marked_as_paid)->toBeTrue();
    });

    it('can resend a purchase invoice', function (): void {
        $this->client->shouldReceive('post')
            ->once()
            ->with('purchases/018f0000-0000-7000-8000-000000000385/resend_invoice/')
            ->andReturn(chipCollectPurchaseResponse(['id' => '018f0000-0000-7000-8000-000000000385']));

        $purchase = $this->service->resendInvoice('018f0000-0000-7000-8000-000000000385');

        expect($purchase->id)->toBe('018f0000-0000-7000-8000-000000000385');
    });

    it('can delete a recurring token for a purchase', function (): void {
        $this->client->shouldReceive('post')
            ->once()
            ->with('purchases/018f0000-0000-7000-8000-000000000385/delete_recurring_token/')
            ->andReturn(chipCollectPurchaseResponse([
                'id' => '018f0000-0000-7000-8000-000000000385',
                'is_recurring_token' => false,
            ]));

        $purchase = $this->service->deleteRecurringToken('018f0000-0000-7000-8000-000000000385');

        expect($purchase->id)->toBe('018f0000-0000-7000-8000-000000000385');
        expect($purchase->is_recurring_token)->toBeFalse();
    });
});

describe('ChipCollectService Account & Reporting', function (): void {
    it('retrieves account balance', function (): void {
        $this->client->shouldReceive('get')
            ->once()
            ->with('account/json/balance/')
            ->andReturn(['balance' => 10000]);

        expect($this->service->getAccountBalance())->toBe(['balance' => 10000]);
    });

    it('retrieves account balance with filters', function (): void {
        $this->client->shouldReceive('get')
            ->once()
            ->with('account/json/balance/?currency=MYR')
            ->andReturn(['balance' => 10000]);

        expect($this->service->getAccountBalance(['currency' => 'MYR']))->toBe(['balance' => 10000]);
    });

    it('retrieves account turnover with filters', function (): void {
        $this->client->shouldReceive('get')
            ->once()
            ->with('account/json/turnover/?date_from=2024-01-01')
            ->andReturn(['turnover' => []]);

        expect($this->service->getAccountTurnover(['date_from' => '2024-01-01']))->toBe(['turnover' => []]);
    });

    it('lists company statements', function (): void {
        $payload = [[
            'id' => 'statement_123',
            'type' => 'statement',
            'format' => 'csv',
            'timezone' => 'Europe/Oslo',
            'is_test' => false,
            'company_uid' => '018f0000-0000-7000-8000-000000000384',
            'status' => 'queued',
            'created_on' => 1712070000,
            'updated_on' => 1712073600,
        ]];

        $this->client->shouldReceive('get')
            ->once()
            ->with('company_statements/?status=active')
            ->andReturn(['results' => $payload, 'next' => null, 'previous' => null]);

        $statements = $this->service->listCompanyStatements(['status' => 'active']);

        expect($statements)->toHaveKey('results');
        expect($statements['results'][0])->toBeInstanceOf(CompanyStatementData::class);
        expect($statements['results'][0]->status)->toBe('queued');
    });

    it('retrieves a specific company statement', function (): void {
        $this->client->shouldReceive('get')
            ->once()
            ->with('company_statements/statement_123/')
            ->andReturn([
                'id' => 'statement_123',
                'type' => 'statement',
                'format' => 'pdf',
                'timezone' => 'UTC',
                'is_test' => false,
                'company_uid' => '018f0000-0000-7000-8000-000000000384',
                'status' => 'finished',
                'created_on' => 1712070000,
                'updated_on' => 1712073600,
            ]);

        $statement = $this->service->getCompanyStatement('statement_123');

        expect($statement)->toBeInstanceOf(CompanyStatementData::class);
        expect($statement->status)->toBe('finished');
    });

    it('cancels a company statement', function (): void {
        $this->client->shouldReceive('post')
            ->once()
            ->with('company_statements/statement_123/cancel/')
            ->andReturn([
                'id' => 'statement_123',
                'type' => 'statement',
                'format' => 'csv',
                'timezone' => 'UTC',
                'is_test' => false,
                'company_uid' => '018f0000-0000-7000-8000-000000000384',
                'status' => 'cancelled',
                'created_on' => 1712070000,
                'updated_on' => 1712073600,
            ]);

        $cancelled = $this->service->cancelCompanyStatement('statement_123');

        expect($cancelled)->toBeInstanceOf(CompanyStatementData::class);
        expect($cancelled->isCancelled())->toBeTrue();
    });

    it('schedules a company statement', function (): void {
        $this->client->shouldReceive('post')
            ->once()
            ->with('company_statements/?status=paid', ['format' => 'csv', 'timezone' => 'UTC'])
            ->andReturn([
                'id' => 'statement_123',
                'type' => 'statement',
                'format' => 'csv',
                'timezone' => 'UTC',
                'is_test' => false,
                'company_uid' => '018f0000-0000-7000-8000-000000000384',
                'status' => 'queued',
                'created_on' => 1712070000,
                'updated_on' => 1712073600,
            ]);

        $statement = $this->service->scheduleCompanyStatement(
            ['format' => 'csv', 'timezone' => 'UTC'],
            ['status' => 'paid']
        );

        expect($statement)->toBeInstanceOf(CompanyStatementData::class);
        expect($statement->status)->toBe('queued');
    });

    it('rejects an unsupported statement format without calling the api', function (): void {
        $this->client->shouldNotReceive('post');

        expect(fn () => $this->service->scheduleCompanyStatement(['format' => 'pdf']))
            ->toThrow(ChipValidationException::class, 'csv or xlsx');
    });

    it('rejects a blank statement timezone without calling the api', function (): void {
        $this->client->shouldNotReceive('post');

        expect(fn () => $this->service->scheduleCompanyStatement(['format' => 'csv', 'timezone' => '  ']))
            ->toThrow(ChipValidationException::class, 'non-empty string');
    });
});

describe('ChipCollectService Webhooks', function (): void {
    it('creates a webhook', function (): void {
        $payload = ['url' => 'https://example.com/webhook'];

        $this->client->shouldReceive('post')
            ->once()
            ->with('webhooks/', $payload)
            ->andReturn(['id' => 'wh_123'] + $payload);

        expect($this->service->createWebhook($payload))
            ->toBe(['id' => 'wh_123'] + $payload);
    });

    it('retrieves a webhook', function (): void {
        $this->client->shouldReceive('get')
            ->once()
            ->with('webhooks/wh_123/')
            ->andReturn(['id' => 'wh_123']);

        expect($this->service->getWebhook('wh_123'))->toBe(['id' => 'wh_123']);
    });

    it('updates a webhook', function (): void {
        $updatePayload = ['events' => ['purchase.paid']];

        $this->client->shouldReceive('put')
            ->once()
            ->with('webhooks/wh_123/', $updatePayload)
            ->andReturn(['id' => 'wh_123'] + $updatePayload);

        expect($this->service->updateWebhook('wh_123', $updatePayload))
            ->toBe(['id' => 'wh_123'] + $updatePayload);
    });

    it('deletes a webhook', function (): void {
        $this->client->shouldReceive('delete')
            ->once()
            ->with('webhooks/wh_123/')
            ->andReturn([]);

        $this->service->deleteWebhook('wh_123');

        expect(true)->toBeTrue();
    });

    it('lists webhooks with filters', function (): void {
        $this->client->shouldReceive('get')
            ->once()
            ->with('webhooks/?status=active')
            ->andReturn(['data' => []]);

        expect($this->service->listWebhooks(['status' => 'active']))
            ->toBe(['data' => []]);
    });
});

describe('ChipCollectService Client Tokens', function (): void {
    it('lists recurring tokens for a client', function (): void {
        $this->client->shouldReceive('get')
            ->once()
            ->with('clients/client_123/recurring_tokens/')
            ->andReturn([['id' => 'token_1']]);

        expect($this->service->listClientRecurringTokens('client_123'))
            ->toBe([['id' => 'token_1']]);
    });

    it('retrieves a specific recurring token', function (): void {
        $this->client->shouldReceive('get')
            ->once()
            ->with('clients/client_123/recurring_tokens/token_456/')
            ->andReturn(['id' => 'token_456']);

        expect($this->service->getClientRecurringToken('client_123', 'token_456'))
            ->toBe(['id' => 'token_456']);
    });

    it('deletes a recurring token', function (): void {
        $this->client->shouldReceive('delete')
            ->once()
            ->with('clients/client_123/recurring_tokens/token_456/')
            ->andReturn([]);

        $this->service->deleteClientRecurringToken('client_123', 'token_456');

        expect(true)->toBeTrue();
    });
});

describe('ChipCollectService Utilities', function (): void {
    it('returns the configured brand id from the client', function (): void {
        $this->client->shouldReceive('getBrandId')
            ->once()
            ->andReturn('brand_from_service');

        expect($this->service->getBrandId())->toBe('brand_from_service');
    });

    it('creates checkout purchases via the service facade', function (): void {
        $clientDetails = ClientDetailsData::from(['email' => 'checkout@example.com']);
        $products = [ProductData::from(['name' => 'Subscription', 'price' => 5000, 'quantity' => '1'])];

        $this->client->shouldReceive('getBrandId')
            ->andReturn('018f0000-0000-7000-8000-000000000381');

        $this->client->shouldReceive('post')
            ->once()
            ->with('purchases/', Mockery::on(function (array $payload) {
                return $payload['brand_id'] === '018f0000-0000-7000-8000-000000000381'
                    && $payload['client']['email'] === 'checkout@example.com'
                    && $payload['purchase']['products'][0]['name'] === 'Subscription';
            }), Mockery::on(function ($headers) {
                return str_starts_with($headers['Idempotency-Key'] ?? '', 'checkout-');
            }))
            ->andReturn(chipCollectPurchaseResponse(['brand_id' => '018f0000-0000-7000-8000-000000000381']));

        $purchase = $this->service->createCheckoutPurchase($products, $clientDetails, []);

        expect($purchase->brand_id)->toBe('018f0000-0000-7000-8000-000000000381');
    });

    it('reuses the same subscription service instance', function (): void {
        $first = $this->service->subscriptions();
        $second = $this->service->subscriptions();

        expect($first)->toBeInstanceOf(SubscriptionService::class);
        expect($second)->toBe($first);
    });
});
