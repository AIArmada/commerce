<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Features\Webhooks\Actions\ProcessWebhookCallAction;
use AIArmada\CommerceSupport\Features\Webhooks\Api\DecideWebhookProfile;
use AIArmada\CommerceSupport\Features\Webhooks\Api\ProcessWebhookCall;
use AIArmada\CommerceSupport\Features\Webhooks\Api\UnlinkWebhookOrder;
use AIArmada\CommerceSupport\Features\Webhooks\Api\ValidateWebhookSignature;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookOwnerTuple;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookProviderRegistry;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookRetention;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookRetries;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\WebhookClient\Jobs\ProcessWebhookJob;
use Spatie\WebhookClient\Models\WebhookCall;
use Spatie\WebhookClient\SignatureValidator\SignatureValidator;
use Spatie\WebhookClient\WebhookConfig;
use Spatie\WebhookClient\WebhookProfile\ProcessEverythingWebhookProfile;

beforeEach(function (): void {
    SupportWebhookProcessor::reset();

    Schema::dropIfExists('webhook_calls');
    commerceSupportMigration('1970_01_01_000004_create_webhook_calls_table.php.stub')->up();

    $providers = app(WebhookProviderRegistry::class);
    $providers->register('provider.status', 'commerce-support.owner');
    $providers->register('carrier.status', 'commerce-support.owner');
    $providers->register('other.status', 'commerce-support.owner');
});

function supportWebhookOwner(string $key): Model
{
    return new class($key) extends Model
    {
        public $timestamps = false;

        public function __construct(private string $key = '')
        {
            parent::__construct();
        }

        public function getMorphClass(): string
        {
            return 'tenant';
        }

        public function getKey(): mixed
        {
            return $this->key;
        }
    };
}

it('validates commerce webhook signatures with constant time comparison', function (): void {
    $payload = json_encode(['event_type' => 'payment.completed'], JSON_THROW_ON_ERROR);
    $secret = 'super-secret';
    $request = Request::create('/webhooks/test', 'POST', [], [], [], [], $payload);
    $request->headers->set('X-Commerce-Signature', hash_hmac('sha256', $payload, $secret));

    $validator = new SupportWebhookSignatureValidator;

    expect($validator->isValid($request, supportWebhookConfig($secret)))->toBeTrue();
});

it('rejects unsigned invalid or unconfigured commerce webhook signatures', function (): void {
    $payload = json_encode(['event_type' => 'payment.completed'], JSON_THROW_ON_ERROR);
    $validator = new SupportWebhookSignatureValidator;
    $request = Request::create('/webhooks/test', 'POST', [], [], [], [], $payload);

    expect($validator->isValid($request, supportWebhookConfig('super-secret')))->toBeFalse();

    $request->headers->set('X-Commerce-Signature', 'invalid');

    expect($validator->isValid($request, supportWebhookConfig('super-secret')))->toBeFalse()
        ->and($validator->isValid($request, supportWebhookConfig('')))->toBeFalse();
});

it('processes a webhook and ignores subsequent deliveries of the same row', function (): void {
    $webhookCall = WebhookCall::query()->create([
        'name' => 'support-test',
        'url' => 'https://example.test/webhooks/support-test',
        'headers' => [],
        'payload' => ['event_type' => 'payment.completed', 'id' => 'evt_dupe'],
        'exception' => null,
    ]);

    (new SupportWebhookProcessor($webhookCall))->handle();

    expect(SupportWebhookProcessor::$processed)->toBe([
        ['payment.completed', ['event_type' => 'payment.completed', 'id' => 'evt_dupe']],
    ])->and($webhookCall->fresh()?->processed_at)->not->toBeNull();

    (new SupportWebhookProcessor($webhookCall->fresh()))->handle();

    expect(SupportWebhookProcessor::$processed)->toBe([
        ['payment.completed', ['event_type' => 'payment.completed', 'id' => 'evt_dupe']],
    ])->and($webhookCall->fresh()?->processed_at)->not->toBeNull();
});

it('deduplicates processed provider events across separate webhook rows', function (): void {
    $first = WebhookCall::query()->create([
        'name' => 'support-test',
        'url' => 'https://example.test/webhooks/support-test',
        'headers' => [],
        'payload' => ['event_type' => 'payment.completed', 'id' => 'evt_provider_1'],
        'exception' => null,
    ]);

    $second = WebhookCall::query()->create([
        'name' => 'support-test',
        'url' => 'https://example.test/webhooks/support-test',
        'headers' => [],
        'payload' => ['event_type' => 'payment.completed', 'id' => 'evt_provider_1'],
        'exception' => null,
    ]);

    (new SupportWebhookProcessor($first))->handle();
    (new SupportWebhookProcessor($second))->handle();

    expect(SupportWebhookProcessor::$processed)->toBe([
        ['payment.completed', ['event_type' => 'payment.completed', 'id' => 'evt_provider_1']],
    ])->and($first->fresh()?->processed_at)->not->toBeNull()
        ->and($second->fresh()?->processed_at)->not->toBeNull()
        ->and($second->fresh()?->status)->toBe('processed');
});

it('does not deduplicate rows that share an event_id but have different event types', function (): void {
    $first = WebhookCall::query()->create([
        'name' => 'support-test',
        'url' => 'https://example.test/webhooks/support-test',
        'headers' => [],
        'payload' => ['event_type' => 'payment.completed', 'id' => 'evt_shared_id'],
        'exception' => null,
    ]);

    $second = WebhookCall::query()->create([
        'name' => 'support-test',
        'url' => 'https://example.test/webhooks/support-test',
        'headers' => [],
        'payload' => ['event_type' => 'payment.refunded', 'id' => 'evt_shared_id'],
        'exception' => null,
    ]);

    (new SupportWebhookProcessor($first))->handle();
    (new SupportWebhookProcessor($second))->handle();

    expect(SupportWebhookProcessor::$processed)->toBe([
        ['payment.completed', ['event_type' => 'payment.completed', 'id' => 'evt_shared_id']],
        ['payment.refunded', ['event_type' => 'payment.refunded', 'id' => 'evt_shared_id']],
    ])->and($first->fresh()?->processed_at)->not->toBeNull()
        ->and($second->fresh()?->processed_at)->not->toBeNull();
});

it('deduplicates identical events without a provider id by payload hash', function (): void {
    $first = WebhookCall::query()->create([
        'name' => 'support-test',
        'url' => 'https://example.test/webhooks/support-test',
        'headers' => [],
        'payload' => ['event_type' => 'payment.completed'],
        'exception' => null,
    ]);

    $second = WebhookCall::query()->create([
        'name' => 'support-test',
        'url' => 'https://example.test/webhooks/support-test',
        'headers' => [],
        'payload' => ['event_type' => 'payment.completed'],
        'exception' => null,
    ]);

    (new SupportWebhookProcessor($first))->handle();
    (new SupportWebhookProcessor($second))->handle();

    expect(SupportWebhookProcessor::$processed)->toHaveCount(1)
        ->and($first->fresh()?->processed_at)->not->toBeNull()
        ->and($second->fresh()?->processed_at)->not->toBeNull();
});

it('processes distinct events without a provider id independently', function (): void {
    $first = WebhookCall::query()->create([
        'name' => 'support-test',
        'url' => 'https://example.test/webhooks/support-test',
        'headers' => [],
        'payload' => ['event_type' => 'payment.completed', 'amount_minor' => 1000],
        'exception' => null,
    ]);

    $second = WebhookCall::query()->create([
        'name' => 'support-test',
        'url' => 'https://example.test/webhooks/support-test',
        'headers' => [],
        'payload' => ['event_type' => 'payment.completed', 'amount_minor' => 2000],
        'exception' => null,
    ]);

    (new SupportWebhookProcessor($first))->handle();
    (new SupportWebhookProcessor($second))->handle();

    expect(SupportWebhookProcessor::$processed)->toHaveCount(2)
        ->and($first->fresh()?->processed_at)->not->toBeNull()
        ->and($second->fresh()?->processed_at)->not->toBeNull();
});

it('processes all commerce webhooks by default', function (): void {
    expect(app(DecideWebhookProfile::class)->shouldProcess([]))->toBeTrue();
});

it('distinguishes PostgreSQL duplicate keys from other database errors', function (): void {
    $classify = function (array $errorInfo): bool {
        $previous = new PDOException('duplicate key value violates unique constraint');
        $previous->errorInfo = $errorInfo;
        $exception = new QueryException('testing', 'update "webhook_calls" set status = ?', [], $previous);

        return (bool) (new ReflectionMethod(ProcessWebhookCallAction::class, 'isUniqueViolation'))
            ->invoke(new ProcessWebhookCallAction, $exception);
    };

    expect($classify(['23505', 0, 'duplicate key value violates unique constraint']))->toBeTrue()
        ->and($classify(['23503', 7, 'foreign key constraint violation']))->toBeFalse()
        ->and($classify(['55P03', 7, 'lock not available']))->toBeFalse();
});

it('stores only the exception class and truncated message on failure', function (): void {
    $webhookCall = WebhookCall::query()->create([
        'name' => 'support-test',
        'url' => 'https://example.test/webhooks/support-test',
        'headers' => [],
        'payload' => ['event_type' => 'payment.completed', 'id' => 'evt_fail_1'],
        'exception' => null,
    ]);

    try {
        (new SupportFailingWebhookProcessor($webhookCall))->handle();
        $this->fail('Expected the webhook processor to rethrow.');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('boom with a very long message that should be truncated when persisted to the database column');
    }

    $stored = $webhookCall->fresh()?->exception;

    expect($webhookCall->fresh()?->status)->toBe('failed')
        ->and($stored)->toBeArray()
        ->and($stored['class'] ?? null)->toBe(RuntimeException::class)
        ->and($stored['message'] ?? null)->toBeString()
        ->and($stored['message'] ?? '')->not->toContain('#0 ')
        ->and($stored['message'] ?? '')->not->toContain('Stack trace');
});

function supportWebhookConfig(string $secret): WebhookConfig
{
    return new WebhookConfig([
        'name' => 'support-test',
        'signing_secret' => $secret,
        'signature_header_name' => 'X-Commerce-Signature',
        'signature_validator' => SupportWebhookSignatureValidator::class,
        'webhook_profile' => ProcessEverythingWebhookProfile::class,
        'webhook_model' => WebhookCall::class,
        'process_webhook_job' => SupportWebhookProcessor::class,
    ]);
}

final class SupportWebhookSignatureValidator implements SignatureValidator
{
    public function isValid(Request $request, WebhookConfig $config): bool
    {
        return app(ValidateWebhookSignature::class)->isValid(
            signature: $request->header('X-Commerce-Signature'),
            signingSecret: $config->signingSecret,
            payload: $request->getContent(),
            timestamp: null,
            enforceTimestamp: false,
            timestampToleranceSeconds: 300,
            hashAlgorithm: 'sha256',
        );
    }
}

final class SupportWebhookProcessor extends ProcessWebhookJob
{
    public function handle(): void
    {
        app(ProcessWebhookCall::class)->process(
            webhookCallId: (int) $this->webhookCall->getKey(),
            processEvent: function (string $eventType, array $payload): void {
                $this->processEvent($eventType, $payload);
            },
        );
    }

    /**
     * @var array<int, array{0: string, 1: array<string, mixed>}>
     */
    public static array $processed = [];

    public static function reset(): void
    {
        self::$processed = [];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function processEvent(string $eventType, array $payload): void
    {
        ksort($payload);

        self::$processed[] = [$eventType, $payload];
    }
}

final class SupportFailingWebhookProcessor extends ProcessWebhookJob
{
    public function handle(): void
    {
        app(ProcessWebhookCall::class)->process(
            webhookCallId: (int) $this->webhookCall->getKey(),
            processEvent: function (string $eventType, array $payload): void {
                $this->processEvent($eventType, $payload);
            },
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function processEvent(string $eventType, array $payload): void
    {
        throw new RuntimeException('boom with a very long message that should be truncated when persisted to the database column');
    }
}

function commerceSupportMigration(string $migrationFile): Migration
{
    /** @var Migration $migration */
    $migration = require dirname(__DIR__, 3) . '/packages/commerce-support/database/migrations/' . $migrationFile;

    return $migration;
}

it('extracts standard provider event and type envelopes without stamping unknown', function (): void {
    foreach (['event', 'type'] as $key) {
        $call = WebhookCall::query()->create([
            'name' => 'support-test',
            'url' => 'https://example.test/webhooks/support-test',
            'payload' => [$key => 'payment.completed', 'id' => 'evt_' . $key],
        ]);

        (new SupportWebhookProcessor($call))->handle();

        expect($call->fresh()?->getAttribute('event_type'))->toBe('payment.completed');
    }
});

it('ignores untrusted owner metadata in the default processor', function (): void {
    foreach (['attacker-one', 'attacker-two'] as $owner) {
        $call = WebhookCall::query()->create([
            'name' => 'support-test',
            'url' => 'https://example.test/webhooks/support-test',
            'payload' => ['event_type' => 'payment.completed', 'id' => 'evt_injection', '__owner_type' => 'team', '__owner_id' => $owner],
        ]);
        (new SupportWebhookProcessor($call))->handle();
    }

    expect(SupportWebhookProcessor::$processed)->toHaveCount(1);
});

it('persists owner extraction failure diagnostics without claiming an untrusted owner', function (): void {
    $call = WebhookCall::query()->create([
        'name' => 'support-test',
        'url' => 'https://example.test/webhooks/support-test',
        'payload' => ['event_type' => 'payment.completed', 'id' => 'evt_bad_owner'],
    ]);

    expect(fn () => ProcessWebhookCallAction::run(
        webhookCall: $call,
        extractEventType: fn (array $payload): string => $payload['event_type'],
        extractEventId: fn (array $payload): string => $payload['id'],
        processEvent: fn () => throw new LogicException('must not dispatch'),
        extractOwner: fn () => throw new RuntimeException('owner mismatch'),
    ))->toThrow(RuntimeException::class, 'owner mismatch');

    expect($call->fresh()?->status)->toBe('failed')
        ->and($call->fresh()?->exception['message'])->toBe('owner mismatch')
        ->and($call->fresh()?->getAttribute('owner_hash'))->toBeNull();
});

it('bounds provider identifiers without collapsing different long values', function (): void {
    foreach (['a', 'b', 'a'] as $suffix) {
        $call = WebhookCall::query()->create([
            'name' => 'support-test',
            'url' => 'https://example.test/webhooks/support-test',
            'payload' => ['event_type' => 'payment.completed', 'id' => str_repeat('x', 200) . $suffix],
        ]);
        (new SupportWebhookProcessor($call))->handle();
    }

    expect(SupportWebhookProcessor::$processed)->toHaveCount(2)
        ->and(WebhookCall::query()->whereNotNull('event_id')->count())->toBe(2);
});

it('unlinks only the selected provider and owner order reference', function (): void {
    Schema::table('webhook_calls', function (Blueprint $table): void {
        $table->uuid('order_id')->nullable();
    });
    $orderId = (string) Str::uuid();
    $otherOrderId = (string) Str::uuid();
    $rows = [];
    foreach ([
        ['carrier.status', 'tenant', 'one', $orderId],
        ['carrier.status', 'tenant', 'two', $orderId],
        ['other.status', 'tenant', 'one', $orderId],
        ['carrier.status', 'tenant', 'one', $otherOrderId],
        ['carrier.status', null, null, $orderId],
    ] as [$name, $ownerType, $ownerId, $reference]) {
        $rows[] = DB::table('webhook_calls')->insertGetId([
            'name' => $name,
            'url' => 'https://example.test/webhook',
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'order_id' => $reference,
        ]);
    }

    expect(OwnerContext::withOwner(supportWebhookOwner('one'), fn (): int => app(UnlinkWebhookOrder::class)->handle('carrier.status', $orderId, new WebhookOwnerTuple('tenant', 'one'))))->toBe(1)
        ->and(DB::table('webhook_calls')->where('id', $rows[0])->value('order_id'))->toBeNull()
        ->and(DB::table('webhook_calls')->where('id', $rows[1])->value('order_id'))->toBe($orderId)
        ->and(DB::table('webhook_calls')->where('id', $rows[2])->value('order_id'))->toBe($orderId)
        ->and(DB::table('webhook_calls')->where('id', $rows[3])->value('order_id'))->toBe($otherOrderId)
        ->and(DB::table('webhook_calls')->where('id', $rows[4])->value('order_id'))->toBe($orderId);
});

it('retains processing and unrelated provider or owner records', function (bool $enabled): void {
    config(['commerce-support.owner.enabled' => $enabled]);
    $cutoff = CarbonImmutable::now()->subDays(30);
    $old = $cutoff->subDay();
    $rows = [];
    foreach ([
        ['provider.status', 'one', 'processed', $old],
        ['provider.status', 'two', 'processed', $old],
        ['other.status', 'one', 'processed', $old],
        ['provider.status', 'one', 'processing', $old],
        ['provider.status', 'one', 'processed', $cutoff->addDay()],
    ] as [$name, $ownerId, $status, $createdAt]) {
        $rows[] = DB::table('webhook_calls')->insertGetId([
            'name' => $name,
            'url' => 'https://example.test/webhook',
            'owner_type' => 'tenant',
            'owner_id' => $ownerId,
            'status' => $status,
            'created_at' => $createdAt,
        ]);
    }

    $retention = app(WebhookRetention::class);
    OwnerContext::withOwner(supportWebhookOwner('one'), function () use ($retention, $cutoff): void {
        $owner = new WebhookOwnerTuple('tenant', 'one');
        expect($retention->count('provider.status', $owner, $cutoff, 'all'))->toBe(1)
            ->and($retention->delete('provider.status', $owner, $cutoff, 'all'))->toBe(1);
    });
    expect(DB::table('webhook_calls')->where('id', $rows[0])->exists())->toBeFalse()
        ->and(DB::table('webhook_calls')->whereIn('id', array_slice($rows, 1))->count())->toBe(4);
})->with([true, false]);

it('claims and finishes only an eligible retry for the selected provider and owner', function (bool $enabled): void {
    config(['commerce-support.owner.enabled' => $enabled]);
    $id = (int) DB::table('webhook_calls')->insertGetId([
        'name' => 'provider.status',
        'url' => 'https://example.test/webhook',
        'owner_type' => 'tenant',
        'owner_id' => 'one',
        'event_type' => 'delivery.updated',
        'payload' => json_encode(['number' => 3], JSON_THROW_ON_ERROR),
        'status' => 'failed',
        'retry_count' => 0,
    ]);
    $retries = app(WebhookRetries::class);
    $ownerOne = new WebhookOwnerTuple('tenant', 'one');
    $ownerTwo = new WebhookOwnerTuple('tenant', 'two');

    OwnerContext::withOwner(supportWebhookOwner('one'), function () use ($retries, $ownerOne, $ownerTwo, $id, $enabled): void {
        expect($retries->claim('other.status', $id, $ownerOne, [1 => 60], 30))->toBeNull();

        if ($enabled) {
            expect(fn () => $retries->claim('provider.status', $id, $ownerTwo, [1 => 60], 30))->toThrow(LogicException::class);
        } else {
            expect($retries->claim('provider.status', $id, $ownerTwo, [1 => 60], 30))->toBeNull();
        }

        $claim = $retries->claim('provider.status', $id, $ownerOne, [1 => 60], 30);

        expect($claim)->not->toBeNull()
            ->and($claim->payload)->toBe(['number' => 3])
            ->and($claim->eventType)->toBe('delivery.updated')
            ->and(fn () => $retries->finish($claim, null, null, ['owner_id' => 'two']))->toThrow(InvalidArgumentException::class)
            ->and($retries->claim('provider.status', $id, $ownerOne, [1 => 60], 30))->toBeNull()
            ->and($retries->finish($claim, null, null))->toBeTrue()
            ->and($retries->finish($claim, 'error', 'old claim'))->toBeFalse();
    });

    $row = DB::table('webhook_calls')->where('id', $id)->first();
    expect($row->status)->toBe('processed')
        ->and($row->claim_token)->toBeNull()
        ->and($row->retry_count)->toBe(1)
        ->and($row->owner_id)->toBe('one');
})->with([true, false]);

it('does not unlink orders when the optional webhook order column is absent', function (): void {
    expect(Schema::hasColumn('webhook_calls', 'order_id'))->toBeFalse()
        ->and(app(UnlinkWebhookOrder::class)->handle('carrier.status', (string) Str::uuid(), new WebhookOwnerTuple('tenant', 'one')))->toBe(0);
});

it('does not consume a retry attempt for an empty event type', function (): void {
    $id = (int) DB::table('webhook_calls')->insertGetId([
        'name' => 'provider.status',
        'url' => 'https://example.test/webhook',
        'event_type' => '',
        'status' => 'failed',
        'retry_count' => 0,
    ]);

    expect(app(WebhookRetries::class)->claim('provider.status', $id, null, [1 => 60], 30))->toBeNull();

    $row = DB::table('webhook_calls')->where('id', $id)->first();
    expect($row->status)->toBe('failed')
        ->and($row->retry_count)->toBe(0)
        ->and($row->claim_token)->toBeNull();
});

it('reclaims a processing webhook at the exact stale cutoff', function (): void {
    $now = CarbonImmutable::now()->startOfSecond();
    CarbonImmutable::setTestNow($now);

    try {
        $id = (int) DB::table('webhook_calls')->insertGetId([
            'name' => 'provider.status',
            'url' => 'https://example.test/webhook',
            'event_type' => 'delivery.updated',
            'status' => 'processing',
            'retry_count' => 0,
            'updated_at' => $now->subMinutes(30),
        ]);

        expect(app(WebhookRetries::class)->claim('provider.status', $id, null, [1 => 60], 30))->not->toBeNull();
    } finally {
        CarbonImmutable::setTestNow();
    }
});
