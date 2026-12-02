<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Communications\Contracts\CommunicationAuditRecorder;
use AIArmada\Communications\Contracts\IdempotencyLock;
use AIArmada\Communications\Contracts\WebhookOwnerResolver;
use AIArmada\Communications\Drivers\Audit\NullCommunicationAuditRecorder;
use AIArmada\Communications\Drivers\Webhooks\NullProviderEventNormalizer;
use AIArmada\Communications\Drivers\Webhooks\ProviderWebhookRegistrarService;
use AIArmada\Communications\EntryPoints\Http\Controllers\WebhookController;
use AIArmada\Communications\EntryPoints\Http\Middleware\VerifyWebhookSignature;
use AIArmada\Communications\EntryPoints\Jobs\ProcessWebhookEventJob;
use AIArmada\Communications\Enums\CommunicationCategory;
use AIArmada\Communications\Enums\CommunicationDirection;
use AIArmada\Communications\Enums\CommunicationPriority;
use AIArmada\Communications\Enums\CommunicationStatus;
use AIArmada\Communications\Enums\DeliveryStatus;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationRecipient;
use AIArmada\Communications\Features\Delivery\Actions\ApplyProviderEventAction;
use AIArmada\Communications\Features\Delivery\Models\CommunicationDelivery;
use AIArmada\Communications\Features\Delivery\Models\CommunicationEvent;
use AIArmada\Communications\Models\Communication;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class WebhookTestOwner extends Model
{
    use HasUuids;

    protected $guarded = [];

    public function getTable(): string
    {
        return 'webhook_test_owners';
    }
}

beforeEach(function (): void {
    Schema::dropIfExists('webhook_test_owners');

    Schema::create('webhook_test_owners', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('name');
        $table->timestamps();
    });

    Config::set('communications.http.route_prefix', 'communications');
    Config::set('communications.webhooks.providers.sendgrid.secret', 'test-secret');
});

test('route returns 202 for valid webhook request', function (): void {
    Queue::fake();

    $response = postSignedCommunicationsWebhook($this, [
        'event' => 'delivery.delivered',
        'delivery_id' => 'test-delivery-id',
    ]);

    $response->assertStatus(202);
    $response->assertJson(['status' => 'accepted']);
});

test('job is dispatched on valid webhook request', function (): void {
    Queue::fake();

    postSignedCommunicationsWebhook($this, [
        'event' => 'delivery.delivered',
        'delivery_id' => 'test-delivery-id',
    ]);

    Queue::assertPushed(ProcessWebhookEventJob::class, function (ProcessWebhookEventJob $job): bool {
        return $job->provider === 'sendgrid'
            && $job->payload['event'] === 'delivery.delivered'
            && $job->signatureValidatedAt !== null;
    });
});

test('route uses configurable middleware', function (): void {
    $middleware = config('communications.webhooks.middleware');
    expect($middleware)->toContain('api', 'throttle:communications-webhooks', VerifyWebhookSignature::class);
});

test('webhook route name honors the configured prefix', function (): void {
    $routes = app('router')->getRoutes();
    $routes->refreshNameLookups();

    expect($routes->getByName('communications.webhooks.handle'))->not->toBeNull();
});

test('provider webhook registrar does not resolve nested configuration as a provider', function (): void {
    Config::set('communications.webhooks.providers.sendgrid.nested', ['secret' => 'nested-secret']);

    $registrar = new ProviderWebhookRegistrarService;

    expect($registrar->supports('sendgrid.nested'))->toBeFalse()
        ->and($registrar->getSecret('sendgrid.nested'))->toBeNull();
});

test('provider webhook registrar reads the configured provider secret', function (): void {
    Config::set('communications.webhooks.providers.sendgrid.secret', 'test-secret');

    $registrar = new ProviderWebhookRegistrarService;

    expect($registrar->supports('sendgrid'))->toBeTrue()
        ->and($registrar->supports('unknown'))->toBeFalse()
        ->and($registrar->getSecret('sendgrid'))->toBe('test-secret');
});

test('signature middleware rejects providers outside the configured allowlist', function (): void {
    $response = postSignedCommunicationsWebhook(
        $this,
        ['event' => 'delivery.delivered'],
        provider: 'unknown',
    );

    $response->assertStatus(404);
});

test('signature middleware rejects stale webhook timestamps', function (): void {
    $response = postSignedCommunicationsWebhook(
        $this,
        ['event' => 'delivery.delivered'],
        timestamp: CarbonImmutable::now()->subSeconds(301)->timestamp,
    );

    $response->assertStatus(401);
});

test('signature middleware rejects a replay with a replaced timestamp', function (): void {
    Queue::fake();

    $timestamp = CarbonImmutable::now()->timestamp;
    $body = json_encode(['event' => 'delivery.delivered'], JSON_THROW_ON_ERROR);
    $signature = hash_hmac('sha256', ($timestamp - 600) . '.' . $body, 'test-secret');

    $this->call('POST', 'communications/webhooks/sendgrid', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_WEBHOOK_SIGNATURE' => $signature,
        'HTTP_X_WEBHOOK_TIMESTAMP' => (string) $timestamp,
    ], $body)->assertUnauthorized();

    Queue::assertNothingPushed();
});

test('signature middleware aborts on missing signature when secret is set', function (): void {
    Config::set('communications.webhooks.providers.sendgrid.secret', 'test-secret');

    $request = Request::create(
        'communications/webhooks/sendgrid',
        'POST',
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBHOOK_TIMESTAMP' => (string) CarbonImmutable::now()->timestamp,
        ],
        json_encode(['event' => 'delivery.delivered'])
    );

    $request->setRouteResolver(function () use ($request) {
        $route = Route::post('communications/webhooks/{provider}', [WebhookController::class, 'handle']);
        $route->bind($request);
        $route->setParameter('provider', 'sendgrid');

        return $route;
    });

    $middleware = new VerifyWebhookSignature(new ProviderWebhookRegistrarService);

    try {
        $middleware->handle($request, fn ($req) => response()->json(['status' => 'ok']));
        $this->fail('Expected HttpException was not thrown.');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(401);
    }
});

test('recordWebhookReplay does not throw on NullCommunicationAuditRecorder', function (): void {
    $recorder = new NullCommunicationAuditRecorder;

    expect(fn () => $recorder->recordWebhookReplay(
        communicationId: 'test-comm-id',
        actorType: null,
        actorId: null,
        reason: 'test replay',
        metadata: ['test' => true],
    ))->not->toThrow(Exception::class);
});

test('NullCommunicationAuditRecorder implements CommunicationAuditRecorder', function (): void {
    $recorder = new NullCommunicationAuditRecorder;

    expect($recorder)->toBeInstanceOf(
        CommunicationAuditRecorder::class,
    );
});

test('signature middleware accepts valid signature', function (): void {
    $secret = 'test-secret';
    Config::set('communications.webhooks.providers.sendgrid.secret', $secret);

    $payload = ['event' => 'delivery.delivered', 'delivery_id' => 'test-id'];
    $body = json_encode($payload);
    $timestamp = (string) CarbonImmutable::now()->timestamp;
    $signature = hash_hmac('sha256', $timestamp . '.' . $body, $secret);

    $request = Request::create(
        'communications/webhooks/sendgrid',
        'POST',
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_Webhook_Signature' => $signature,
            'HTTP_X_Webhook_Timestamp' => $timestamp,
        ],
        $body
    );

    $request->setRouteResolver(function () use ($request) {
        $route = Route::post('communications/webhooks/{provider}', [WebhookController::class, 'handle']);
        $route->bind($request);
        $route->setParameter('provider', 'sendgrid');

        return $route;
    });

    $middleware = new VerifyWebhookSignature(new ProviderWebhookRegistrarService);
    $response = $middleware->handle($request, fn ($req) => response()->json(['status' => 'ok']));

    expect($response->getStatusCode())->toBe(200);
});

test('signature middleware rejects providers without a configured secret', function (): void {
    Config::set('communications.webhooks.providers.sendgrid.secret');
    Config::set('services.webhooks.sendgrid.secret', 'removed-configuration-key');

    $request = Request::create(
        'communications/webhooks/sendgrid',
        'POST',
        [],
        [],
        [],
        ['CONTENT_TYPE' => 'application/json'],
        json_encode(['event' => 'delivery.delivered'])
    );

    $request->setRouteResolver(function () use ($request) {
        $route = Route::post('communications/webhooks/{provider}', [WebhookController::class, 'handle']);
        $route->bind($request);
        $route->setParameter('provider', 'sendgrid');

        return $route;
    });

    expect(fn () => (new VerifyWebhookSignature(new ProviderWebhookRegistrarService))
        ->handle($request, fn ($req) => response()->json(['status' => 'ok'])))
        ->toThrow(HttpException::class);
});

test('webhook payload cannot choose its owner context', function (): void {
    Queue::fake();

    postSignedCommunicationsWebhook($this, [
        'event' => 'delivery.delivered',
        '__owner_type' => WebhookTestOwner::class,
        '__owner_id' => 'attacker-owner',
    ]);

    Queue::assertPushed(ProcessWebhookEventJob::class, function (ProcessWebhookEventJob $job): bool {
        return $job->ownerType === null
            && $job->ownerId === null
            && ! array_key_exists('__owner_type', $job->payload)
            && ! array_key_exists('__owner_id', $job->payload);
    });
});

test('webhook owner context comes from the configured resolver', function (): void {
    Queue::fake();

    $owner = WebhookTestOwner::query()->create(['name' => 'Resolved Owner']);

    app()->instance(WebhookOwnerResolver::class, new class($owner) implements WebhookOwnerResolver
    {
        public function __construct(
            private readonly Model $owner,
        ) {}

        public function resolve(string $provider, array $payload): ?RecordReference
        {
            return new RecordReference($this->owner->getMorphClass(), (string) $this->owner->getKey());
        }
    });

    postSignedCommunicationsWebhook($this, [
        'event' => 'delivery.delivered',
    ]);

    Queue::assertPushed(ProcessWebhookEventJob::class, function (ProcessWebhookEventJob $job) use ($owner): bool {
        return $job->ownerType === $owner->getMorphClass()
            && $job->ownerId === (string) $owner->getKey();
    });
});

test('process webhook job restores owner context before applying the event', function (): void {
    $owner = WebhookTestOwner::query()->create([
        'name' => 'Webhook Owner',
    ]);

    $communication = OwnerContext::withOwner($owner, function (): Communication {
        $ownedCommunication = (new Communication)->forceFill([
            'direction' => CommunicationDirection::Outbound,
            'category' => CommunicationCategory::Transactional,
            'priority' => CommunicationPriority::Normal,
            'purpose' => 'webhook-owner-test',
            'status' => CommunicationStatus::Draft,
        ]);
        $ownedCommunication->save();

        return $ownedCommunication;
    });

    $recipient = OwnerContext::withOwner($owner, function () use ($communication): CommunicationRecipient {
        return CommunicationRecipient::create([
            'communication_id' => $communication->id,
            'role' => 'to',
        ]);
    });

    $delivery = OwnerContext::withOwner($owner, function () use ($communication, $recipient): CommunicationDelivery {
        $ownedDelivery = (new CommunicationDelivery)->forceFill([
            'communication_id' => $communication->id,
            'recipient_id' => $recipient->id,
            'channel' => 'mail',
            'provider' => 'array',
            'status' => DeliveryStatus::Pending,
            'attempt_count' => 0,
            'max_attempts' => 3,
        ]);
        $ownedDelivery->save();

        return $ownedDelivery;
    });

    $job = new ProcessWebhookEventJob(
        provider: 'sendgrid',
        payload: [
            'id' => 'evt-owner-1',
            'event' => 'delivery',
            'communication_id' => $communication->id,
            'delivery_id' => $delivery->id,
        ],
        ownerId: (string) $owner->getKey(),
        ownerType: WebhookTestOwner::class,
        signatureValidatedAt: CarbonImmutable::now()->toIso8601String(),
    );
    $lock = new TrackingWebhookLock;

    $job->handle(
        new NullProviderEventNormalizer,
        app(ApplyProviderEventAction::class),
        $lock,
    );

    expect($delivery->fresh()->status->value)->toBe('delivered')
        ->and($lock->acquireCalls)->toBe(1)
        ->and($lock->lastTtlSeconds)->toBe(3600)
        ->and($lock->releaseCalls)->toBe(0);

    $event = OwnerContext::withOwner($owner, static fn (): CommunicationEvent => CommunicationEvent::query()->sole());

    expect($event->signature_validated_at)->not->toBeNull();
});

test('process webhook job stops when it cannot acquire the idempotency lock', function (): void {
    $lock = new RejectingWebhookLock;
    $job = new ProcessWebhookEventJob(
        provider: 'sendgrid',
        payload: ['event' => 'unknown'],
    );

    $job->handle(
        new NullProviderEventNormalizer,
        app(ApplyProviderEventAction::class),
        $lock,
    );

    expect($lock->acquireCalls)->toBe(1)
        ->and($lock->releaseCalls)->toBe(0);
});

test('process webhook job releases its idempotency lock after failure', function (): void {
    $lock = new TrackingWebhookLock;
    $job = new ProcessWebhookEventJob(
        provider: 'sendgrid',
        payload: ['event' => 'unknown'],
    );

    expect(fn () => $job->handle(
        new NullProviderEventNormalizer,
        app(ApplyProviderEventAction::class),
        $lock,
    ))->toThrow(RuntimeException::class);

    expect($lock->acquireCalls)->toBe(1)
        ->and($lock->releaseCalls)->toBe(1);
});

/**
 * @param  array<string, mixed>  $payload
 */
function postSignedCommunicationsWebhook(
    object $testCase,
    array $payload,
    ?int $timestamp = null,
    string $provider = 'sendgrid',
) {
    $timestamp ??= CarbonImmutable::now()->timestamp;
    $body = json_encode($payload, JSON_THROW_ON_ERROR);
    $signature = hash_hmac('sha256', $timestamp . '.' . $body, 'test-secret');

    return $testCase->call(
        'POST',
        'communications/webhooks/' . $provider,
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBHOOK_SIGNATURE' => $signature,
            'HTTP_X_WEBHOOK_TIMESTAMP' => (string) $timestamp,
        ],
        $body,
    );
}

final class RejectingWebhookLock implements IdempotencyLock
{
    public int $acquireCalls = 0;

    public int $releaseCalls = 0;

    public function acquire(string $key, int $ttlSeconds): bool
    {
        $this->acquireCalls++;

        return false;
    }

    public function release(string $key): void
    {
        $this->releaseCalls++;
    }

    public function exists(string $key): bool
    {
        return false;
    }
}

final class TrackingWebhookLock implements IdempotencyLock
{
    public int $acquireCalls = 0;

    public int $releaseCalls = 0;

    public ?int $lastTtlSeconds = null;

    public function acquire(string $key, int $ttlSeconds): bool
    {
        $this->acquireCalls++;
        $this->lastTtlSeconds = $ttlSeconds;

        return true;
    }

    public function release(string $key): void
    {
        $this->releaseCalls++;
    }

    public function exists(string $key): bool
    {
        return $this->acquireCalls > $this->releaseCalls;
    }
}

test('rejects malformed or scalar signed webhook payloads without queueing', function (string $body): void {
    Queue::fake();
    $timestamp = (string) CarbonImmutable::now()->timestamp;

    $this->call('POST', 'communications/webhooks/sendgrid', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_WEBHOOK_SIGNATURE' => hash_hmac('sha256', $timestamp . '.' . $body, 'test-secret'),
        'HTTP_X_WEBHOOK_TIMESTAMP' => $timestamp,
    ], $body)->assertStatus(400);

    Queue::assertNothingPushed();
})->with(['{', 'null', '42', '"event"']);

test('rejects duplicate webhook signature and timestamp headers', function (string $header): void {
    $body = '{"event":"delivery.delivered"}';
    $timestamp = (string) CarbonImmutable::now()->timestamp;
    $request = Request::create('communications/webhooks/sendgrid', 'POST', [], [], [], [], $body);
    $request->headers->set('X-Webhook-Timestamp', $timestamp);
    $request->headers->set('X-Webhook-Signature', hash_hmac('sha256', $timestamp . '.' . $body, 'test-secret'));
    $request->headers->set($header, [$request->headers->get($header), 'duplicate']);
    $request->setRouteResolver(function () use ($request) {
        $route = Route::post('communications/webhooks/{provider}', [WebhookController::class, 'handle']);
        $route->bind($request);
        $route->setParameter('provider', 'sendgrid');

        return $route;
    });

    expect(fn () => (new VerifyWebhookSignature(new ProviderWebhookRegistrarService))->handle($request, fn () => response()->json([])))
        ->toThrow(HttpException::class);
})->with(['X-Webhook-Signature', 'X-Webhook-Timestamp']);
