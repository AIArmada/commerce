<?php

declare(strict_types=1);

use AIArmada\Cashier\Drivers\Stripe\StripePaymentMethod;
use AIArmada\Cashier\Drivers\StripeGateway;
use AIArmada\Commerce\Tests\Cashier\CashierTestCase;
use AIArmada\Commerce\Tests\Cashier\Fixtures\OwnerScopedBillableUser;
use AIArmada\Commerce\Tests\Cashier\Fixtures\Tenant;
use AIArmada\Commerce\Tests\Cashier\Fixtures\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Laravel\Cashier\PaymentMethod;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Stripe\HttpClient\CurlClient;
use Stripe\PaymentMethod as StripeSdkPaymentMethod;

uses(CashierTestCase::class);

final class StripePortalTransportClient implements ClientInterface
{
    /** @var list<array{params: array<string, mixed>, url: string}> */
    public array $calls = [];

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $this->calls[] = ['params' => $params, 'url' => (string) $absUrl];

        if (str_contains((string) $absUrl, '/v1/setup_intents')) {
            return [(string) json_encode([
                'id' => 'seti_test',
                'object' => 'setup_intent',
                'status' => 'requires_payment_method',
            ]), 200, []];
        }

        if (str_contains((string) $absUrl, '/v1/payment_intents')) {
            return [(string) json_encode([
                'id' => 'pi_hardening',
                'object' => 'payment_intent',
                'amount' => $params['amount'] ?? 0,
                'currency' => mb_strtolower((string) ($params['currency'] ?? 'usd')),
                'status' => 'succeeded',
            ]), 200, []];
        }

        if (! str_contains((string) $absUrl, '/v1/billing_portal/sessions')) {
            return [(string) json_encode(['error' => ['message' => 'Unexpected endpoint']]), 400, []];
        }

        return [(string) json_encode([
            'id' => 'bps_test',
            'object' => 'billing_portal.session',
            'url' => 'https://billing.stripe.test/session',
        ]), 200, []];
    }

    public function useFake(): void
    {
        ApiRequestor::setHttpClient($this);
    }

    public function restore(): void
    {
        ApiRequestor::setHttpClient(CurlClient::instance());
    }
}

function stripePortalBillable(?string $customerId): User
{
    $billable = new class extends User
    {
        public ?PaymentMethod $nativePaymentMethod = null;

        public function gatewayId(?string $gateway = null): ?string
        {
            return $this->stripe_id;
        }

        public function findPaymentMethod(string $paymentMethodId): ?PaymentMethod
        {
            return $this->nativePaymentMethod;
        }
    };

    $billable->forceFill([
        'id' => 1001,
        'name' => 'Portal Customer',
        'email' => 'portal-customer@example.com',
        'stripe_id' => $customerId,
    ]);
    $billable->exists = true;

    return $billable;
}

it('binds both stripe portal methods to the canonical customer and explicit return url', function (): void {
    config()->set('cashier.secret', 'sk_test_portal');

    $http = new StripePortalTransportClient;
    $http->useFake();

    try {
        $gateway = new StripeGateway([]);
        $billable = stripePortalBillable('cus_portal');

        $url = $gateway->customerPortalUrl($billable, 'https://app.test/return', [
            'customer' => 'cus_override',
            'return_url' => 'https://evil.test',
        ]);

        $session = $gateway->createBillingPortalSession($billable, 'https://app.test/return', [
            'customer' => 'cus_override',
            'return_url' => 'https://evil.test',
        ]);

        expect($url)->toBe('https://billing.stripe.test/session')
            ->and($session->url)->toBe('https://billing.stripe.test/session')
            ->and($http->calls)->toHaveCount(2)
            ->and($http->calls[0]['params']['customer'])->toBe('cus_portal')
            ->and($http->calls[0]['params']['return_url'])->toBe('https://app.test/return')
            ->and($http->calls[1]['params']['customer'])->toBe('cus_portal')
            ->and($http->calls[1]['params']['return_url'])->toBe('https://app.test/return');
    } finally {
        $http->restore();
    }
});

it('requires a stripe customer before opening the billing portal', function (): void {
    config()->set('cashier.secret', 'sk_test_portal');

    $http = new StripePortalTransportClient;
    $http->useFake();

    try {
        $gateway = new StripeGateway([]);
        $billable = stripePortalBillable(null);

        expect(fn () => $gateway->customerPortalUrl($billable, 'https://app.test/return'))
            ->toThrow(RuntimeException::class, 'linked Stripe customer')
            ->and(fn () => $gateway->createBillingPortalSession($billable, 'https://app.test/return'))
            ->toThrow(RuntimeException::class, 'linked Stripe customer')
            ->and($http->calls)->toBeEmpty();
    } finally {
        $http->restore();
    }
});

it('returns a stripe payment method only when its sdk customer matches the billable', function (): void {
    $gateway = new StripeGateway([]);

    $matching = stripePortalBillable('cus_match');
    $matchingSdk = StripeSdkPaymentMethod::constructFrom([
        'id' => 'pm_match',
        'customer' => 'cus_match',
        'type' => 'card',
    ]);
    $matchingNative = Mockery::mock(PaymentMethod::class);
    $matchingNative->shouldReceive('asStripePaymentMethod')->andReturn($matchingSdk);
    $matching->nativePaymentMethod = $matchingNative;

    $foreign = stripePortalBillable('cus_match');
    $foreignSdk = StripeSdkPaymentMethod::constructFrom([
        'id' => 'pm_foreign',
        'customer' => 'cus_foreign',
        'type' => 'card',
    ]);
    $foreignNative = Mockery::mock(PaymentMethod::class);
    $foreignNative->shouldReceive('asStripePaymentMethod')->andReturn($foreignSdk);
    $foreign->nativePaymentMethod = $foreignNative;

    $method = $gateway->findPaymentMethod($matching, 'pm_match');
    $blocked = $gateway->findPaymentMethod($foreign, 'pm_foreign');

    expect($method)->toBeInstanceOf(StripePaymentMethod::class)
        ->and($method?->id())->toBe('pm_match')
        ->and($blocked)->toBeNull();
});

it('revalidates the owner before direct stripe payment method mutations', function (): void {
    config()->set('cashier.models.billable', OwnerScopedBillableUser::class);
    config()->set('cashier.tests.owner.enabled', true);
    config()->set('commerce-support.owner.enabled', false);

    $owner = Tenant::query()->create(['name' => 'Method owner']);
    $other = Tenant::query()->create(['name' => 'Method other']);

    $billable = OwnerContext::withOwner($owner, fn () => OwnerScopedBillableUser::query()->create([
        'name' => 'Method customer',
        'email' => 'method-customer@example.com',
        'stripe_id' => 'cus_method',
    ]));

    $sdk = StripeSdkPaymentMethod::constructFrom([
        'id' => 'pm_method',
        'customer' => 'cus_method',
        'type' => 'card',
    ]);

    $method = new StripePaymentMethod(new PaymentMethod($billable, $sdk), $billable);

    OwnerContext::withOwner($other, function () use ($method): void {
        expect(fn () => $method->makeDefault())->toThrow(AuthorizationException::class)
            ->and(fn () => $method->delete())->toThrow(AuthorizationException::class);
    });
});

it('uses the canonical trimmed billable gateway id for non-frozen stripe charges', function (): void {
    config()->set('cashier.secret', 'sk_test_canonical');
    config()->set('cashier.currency', 'USD');

    $http = new StripePortalTransportClient;
    $http->useFake();

    try {
        $billable = new class extends User
        {
            public function gatewayId(?string $gateway = null): ?string
            {
                return '  cus_canonical  ';
            }
        };

        $billable->forceFill([
            'id' => 2001,
            'name' => 'Canonical Customer',
            'email' => 'canonical@example.com',
        ]);
        $billable->exists = true;

        app(StripeGateway::class)->charge($billable, 1200, 'pm_card_visa');

        expect($http->calls)->toHaveCount(1)
            ->and($http->calls[0]['params']['customer'])->toBe('cus_canonical');
    } finally {
        $http->restore();
    }
});

it('strips a setup intent customer override and binds the canonical customer', function (): void {
    $billable = new class extends User
    {
        /** @var array<string, mixed> */
        public array $setupOptions = [];

        public function gatewayId(?string $gateway = null): ?string
        {
            return 'cus_setup_canonical';
        }

        public function createSetupIntent(array $options = []): array
        {
            $this->setupOptions = $options;

            return $options;
        }
    };

    $billable->forceFill([
        'id' => 2002,
        'name' => 'Setup Customer',
        'email' => 'setup-canonical@example.com',
    ]);
    $billable->exists = true;

    app(StripeGateway::class)->createSetupIntent($billable, [
        'customer' => 'cus_override',
        'usage' => 'off_session',
    ]);

    expect($billable->setupOptions)->toMatchArray([
        'customer' => 'cus_setup_canonical',
        'usage' => 'off_session',
    ]);
});

it('filters listed stripe payment methods to the canonical customer attachment', function (): void {
    $billable = new class extends User
    {
        /** @var list<PaymentMethod> */
        public array $nativeMethods = [];

        public function gatewayId(?string $gateway = null): ?string
        {
            return 'cus_listed';
        }

        public function paymentMethods(?string $type = null, array $parameters = []): Collection
        {
            return collect($this->nativeMethods);
        }

        public function defaultPaymentMethod(): mixed
        {
            return null;
        }
    };

    $billable->forceFill([
        'id' => 2003,
        'name' => 'Listed Customer',
        'email' => 'listed@example.com',
    ]);
    $billable->exists = true;

    $matchingSdk = StripeSdkPaymentMethod::constructFrom([
        'id' => 'pm_listed_ok',
        'customer' => 'cus_listed',
        'type' => 'card',
    ]);
    $foreignSdk = StripeSdkPaymentMethod::constructFrom([
        'id' => 'pm_listed_foreign',
        'customer' => 'cus_foreign',
        'type' => 'card',
    ]);
    $missingAttachmentSdk = StripeSdkPaymentMethod::constructFrom([
        'id' => 'pm_listed_missing',
        'type' => 'card',
    ]);

    $nativeMethod = static function (StripeSdkPaymentMethod $sdk): PaymentMethod {
        $method = Mockery::mock(PaymentMethod::class);
        $method->shouldReceive('asStripePaymentMethod')->andReturn($sdk);

        return $method;
    };

    $billable->nativeMethods = [
        $nativeMethod($matchingSdk),
        $nativeMethod($foreignSdk),
        $nativeMethod($missingAttachmentSdk),
    ];

    $methods = app(StripeGateway::class)->paymentMethods($billable);

    expect($methods)->toHaveCount(1)
        ->and(($methods[0] ?? null)?->id())->toBe('pm_listed_ok');
});

it('fails closed before stripe transport when a frozen customer belongs to another owner', function (): void {
    config()->set('cashier.models.billable', OwnerScopedBillableUser::class);
    config()->set('cashier.tests.owner.enabled', true);
    config()->set('commerce-support.owner.enabled', false);
    config()->set('cashier.secret', 'sk_test_frozen_owner');

    $owner = Tenant::query()->create(['name' => 'Frozen owner']);
    $billable = OwnerContext::withOwner($owner, fn () => OwnerScopedBillableUser::query()->create([
        'name' => 'Frozen Owner Customer',
        'email' => 'frozen-owner@example.com',
    ]));

    $http = new StripePortalTransportClient;
    $http->useFake();

    try {
        OwnerContext::withOwner($owner, function () use ($billable): void {
            expect(fn () => app(StripeGateway::class)->charge($billable, 1500, 'pm_card_visa', [
                'provider_customer_frozen' => true,
                'provider_customer_id' => 'cus_other_owner',
            ]))->toThrow(AuthorizationException::class, 'Frozen Stripe customer');
        });

        expect($http->calls)->toBeEmpty();
    } finally {
        $http->restore();
    }
});

final class StripeRefundTransportClient implements ClientInterface
{
    /** @var list<array{method: string, url: string, params: array<string, mixed>}> */
    public array $calls = [];

    public function __construct(private readonly ?string $customer) {}

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $this->calls[] = ['method' => (string) $method, 'url' => (string) $absUrl, 'params' => is_array($params) ? $params : []];

        if (mb_strtolower((string) $method) === 'post') {
            return [(string) json_encode([
                'id' => 're_test',
                'object' => 'refund',
                'payment_intent' => 'pi_refund_override',
                'amount' => 1000,
                'currency' => 'usd',
                'status' => 'succeeded',
            ]), 200, []];
        }

        return [(string) json_encode([
            'id' => 'pi_refund_override',
            'object' => 'payment_intent',
            'customer' => $this->customer,
            'amount' => 1000,
            'currency' => 'usd',
            'status' => 'succeeded',
        ]), 200, []];
    }

    public function restore(): void
    {
        ApiRequestor::setHttpClient(CurlClient::instance());
    }
}

it('keeps the configured owner boundary for stripe refunds with a gateway model override', function (): void {
    config()->set('cashier.models.billable', OwnerScopedBillableUser::class);
    config()->set('cashier.tests.owner.enabled', true);
    config()->set('commerce-support.owner.enabled', false);
    config()->set('cashier.secret', 'sk_test_refund_override');

    $owner = Tenant::query()->create(['name' => 'Refund override owner']);
    $other = Tenant::query()->create(['name' => 'Refund override other']);

    OwnerContext::withOwner($owner, fn () => OwnerScopedBillableUser::query()->create([
        'name' => 'Refund override customer',
        'email' => 'refund-override@example.com',
        'stripe_id' => 'cus_refund_override',
    ]));

    $http = new StripeRefundTransportClient('cus_refund_override');
    ApiRequestor::setHttpClient($http);

    try {
        $gateway = new StripeGateway(['model' => User::class]);

        OwnerContext::withOwner($owner, fn () => $gateway->refund('pi_refund_override'));

        expect($http->calls)->toHaveCount(3)
            ->and(mb_strtolower($http->calls[0]['method']))->toBe('get')
            ->and(mb_strtolower($http->calls[1]['method']))->toBe('post')
            ->and(mb_strtolower($http->calls[2]['method']))->toBe('get');

        $http->calls = [];

        expect(fn () => OwnerContext::withOwner($other, fn () => $gateway->refund('pi_refund_override')))
            ->toThrow(AuthorizationException::class);

        expect($http->calls)->toHaveCount(1)
            ->and(mb_strtolower($http->calls[0]['method']))->toBe('get');
    } finally {
        $http->restore();
    }
});

it('denies stripe refunds without owner context before provider access', function (): void {
    config()->set('cashier.models.billable', OwnerScopedBillableUser::class);
    config()->set('cashier.tests.owner.enabled', true);
    config()->set('commerce-support.owner.enabled', false);
    config()->set('cashier.secret', 'sk_test_refund_missing');

    $http = new StripeRefundTransportClient('cus_refund_missing');
    ApiRequestor::setHttpClient($http);

    try {
        expect(fn () => (new StripeGateway)->refund('pi_refund_missing'))
            ->toThrow(AuthorizationException::class);

        expect($http->calls)->toBeEmpty();
    } finally {
        $http->restore();
    }
});

it('rejects empty stripe payment identifiers before provider access', function (): void {
    $http = new StripeRefundTransportClient('cus_refund_empty');
    ApiRequestor::setHttpClient($http);

    try {
        expect(fn () => (new StripeGateway)->refund('   '))
            ->toThrow(InvalidArgumentException::class);

        expect($http->calls)->toBeEmpty();
    } finally {
        $http->restore();
    }
});
