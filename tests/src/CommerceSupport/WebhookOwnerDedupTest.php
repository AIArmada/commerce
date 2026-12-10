<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Features\Webhooks\Actions\ProcessWebhookCallAction;
use AIArmada\CommerceSupport\Features\Webhooks\Api\ProcessWebhookCall;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\WebhookClient\Jobs\ProcessWebhookJob;
use Spatie\WebhookClient\Models\WebhookCall;

beforeEach(function (): void {
    OwnerDedupWebhookProcessor::reset();

    Schema::dropIfExists('webhook_calls');

    ownerDedupMigration('1970_01_01_000004_create_webhook_calls_table.php.stub')->up();
});

it('processes identical provider events for two different owners', function (): void {
    $first = WebhookCall::query()->create([
        'name' => 'owner-dedup',
        'url' => 'https://example.test/webhooks/owner-dedup',
        'headers' => [],
        'payload' => [
            'event_type' => 'payment.completed',
            'id' => 'evt_shared_across_owners',
            '__owner_type' => 'team',
            '__owner_id' => 'owner-one',
        ],
        'exception' => null,
    ]);

    $second = WebhookCall::query()->create([
        'name' => 'owner-dedup',
        'url' => 'https://example.test/webhooks/owner-dedup',
        'headers' => [],
        'payload' => [
            'event_type' => 'payment.completed',
            'id' => 'evt_shared_across_owners',
            '__owner_type' => 'team',
            '__owner_id' => 'owner-two',
        ],
        'exception' => null,
    ]);

    (new OwnerDedupWebhookProcessor($first))->handle();
    (new OwnerDedupWebhookProcessor($second))->handle();

    expect(OwnerDedupWebhookProcessor::$processed)->toHaveCount(2)
        ->and($first->fresh()?->processed_at)->not->toBeNull()
        ->and($second->fresh()?->processed_at)->not->toBeNull()
        ->and($first->fresh()?->getAttribute('owner_hash'))->not->toBeNull()
        ->and($first->fresh()?->getAttribute('owner_hash'))
        ->not->toBe($second->fresh()?->getAttribute('owner_hash'));
});

it('still deduplicates repeated deliveries for the same owner', function (): void {
    $payload = [
        'event_type' => 'payment.completed',
        'id' => 'evt_same_owner_repeat',
        '__owner_type' => 'team',
        '__owner_id' => 'owner-one',
    ];

    $first = WebhookCall::query()->create([
        'name' => 'owner-dedup',
        'url' => 'https://example.test/webhooks/owner-dedup',
        'headers' => [],
        'payload' => $payload,
        'exception' => null,
    ]);

    $second = WebhookCall::query()->create([
        'name' => 'owner-dedup',
        'url' => 'https://example.test/webhooks/owner-dedup',
        'headers' => [],
        'payload' => $payload,
        'exception' => null,
    ]);

    (new OwnerDedupWebhookProcessor($first))->handle();
    (new OwnerDedupWebhookProcessor($second))->handle();

    expect(OwnerDedupWebhookProcessor::$processed)->toHaveCount(1)
        ->and($first->fresh()?->processed_at)->not->toBeNull()
        ->and($second->fresh()?->processed_at)->not->toBeNull();
});

it('stamps ownerless deliveries with the ownerless sentinel so they collide', function (): void {
    $payload = [
        'event_type' => 'payment.completed',
        'id' => 'evt_ownerless_repeat',
    ];

    $first = WebhookCall::query()->create([
        'name' => 'owner-dedup',
        'url' => 'https://example.test/webhooks/owner-dedup',
        'headers' => [],
        'payload' => $payload,
        'exception' => null,
    ]);

    $second = WebhookCall::query()->create([
        'name' => 'owner-dedup',
        'url' => 'https://example.test/webhooks/owner-dedup',
        'headers' => [],
        'payload' => $payload,
        'exception' => null,
    ]);

    (new OwnerDedupWebhookProcessor($first))->handle();
    (new OwnerDedupWebhookProcessor($second))->handle();

    expect(OwnerDedupWebhookProcessor::$processed)->toHaveCount(1)
        ->and($first->fresh()?->processed_at)->not->toBeNull()
        ->and($second->fresh()?->processed_at)->not->toBeNull()
        ->and($first->fresh()?->getAttribute('owner_hash'))->not->toBeNull()
        ->and($first->fresh()?->getAttribute('owner_hash'))
        ->toBe(ProcessWebhookCallAction::ownerHashFor([null, null]));
});

it('deduplicates deliveries without a provider event id by payload hash', function (): void {
    $payload = [
        'event_type' => 'payment.completed',
        'amount_minor' => 1000,
    ];

    $first = WebhookCall::query()->create([
        'name' => 'owner-dedup',
        'url' => 'https://example.test/webhooks/owner-dedup',
        'headers' => [],
        'payload' => $payload,
        'exception' => null,
    ]);

    $second = WebhookCall::query()->create([
        'name' => 'owner-dedup',
        'url' => 'https://example.test/webhooks/owner-dedup',
        'headers' => [],
        'payload' => $payload,
        'exception' => null,
    ]);

    $distinct = WebhookCall::query()->create([
        'name' => 'owner-dedup',
        'url' => 'https://example.test/webhooks/owner-dedup',
        'headers' => [],
        'payload' => [
            'event_type' => 'payment.completed',
            'amount_minor' => 2000,
        ],
        'exception' => null,
    ]);

    (new OwnerDedupWebhookProcessor($first))->handle();
    (new OwnerDedupWebhookProcessor($second))->handle();
    (new OwnerDedupWebhookProcessor($distinct))->handle();

    expect(OwnerDedupWebhookProcessor::$processed)->toHaveCount(2)
        ->and($first->fresh()?->getAttribute('event_id'))->not->toBeNull()
        ->and($second->fresh()?->processed_at)->not->toBeNull()
        ->and($second->fresh()?->getAttribute('event_id'))->toBeNull()
        ->and($distinct->fresh()?->getAttribute('event_id'))->not->toBeNull()
        ->and($distinct->fresh()?->getAttribute('event_id'))->not->toBe($first->fresh()?->getAttribute('event_id'));
});

function ownerDedupMigration(string $migrationFile): Migration
{
    /** @var Migration $migration */
    $migration = require dirname(__DIR__, 3) . '/packages/commerce-support/database/migrations/' . $migrationFile;

    return $migration;
}

final class OwnerDedupWebhookProcessor extends ProcessWebhookJob
{
    public function handle(): void
    {
        app(ProcessWebhookCall::class)->process(
            webhookCallId: (int) $this->webhookCall->getKey(),
            processEvent: function (string $eventType, array $payload): void {
                $this->processEvent($eventType, $payload);
            },
            extractOwner: fn (array $payload): array => $this->extractOwner($payload),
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
    protected function extractOwner(array $payload): array
    {
        return [$payload['__owner_type'] ?? null, $payload['__owner_id'] ?? null];
    }

    protected function processEvent(string $eventType, array $payload): void
    {
        self::$processed[] = [$eventType, $payload];
    }
}

it('yields distinct payload hashes for distinct invalid utf-8 payloads', function (): void {
    $method = new ReflectionMethod(ProcessWebhookCallAction::class, 'payloadHash');
    $method->setAccessible(true);

    $first = $method->invoke(null, ['event_type' => 'payment.completed', 'raw' => "\xB1\x31"]);
    $second = $method->invoke(null, ['event_type' => 'payment.completed', 'raw' => "\xB1\x32"]);

    expect($first)->toBeString()
        ->and($second)->toBeString()
        ->and($first)->not->toBe($second);
});

it('clears dedup stamps on the unique-violation loser', function (): void {
    $sharedEventId = 'evt_collision';

    $winner = WebhookCall::query()->create([
        'name' => 'owner-dedup',
        'url' => 'https://example.test/webhooks/owner-dedup',
        'headers' => [],
        'payload' => ['event_type' => 'payment.completed', 'id' => $sharedEventId],
        'exception' => null,
    ]);

    $loser = WebhookCall::query()->create([
        'name' => 'owner-dedup',
        'url' => 'https://example.test/webhooks/owner-dedup',
        'headers' => [],
        'payload' => ['event_type' => 'payment.completed', 'id' => 'evt_original'],
        'exception' => null,
    ]);

    (new OwnerDedupWebhookProcessor($loser))->handle();

    DB::table((new WebhookCall)->getTable())
        ->where('id', $loser->getKey())
        ->update([
            'processed_at' => null,
            'status' => 'pending',
            'payload' => json_encode(['event_type' => 'payment.completed', 'id' => $sharedEventId]),
        ]);

    (new OwnerDedupWebhookProcessor($winner))->handle();

    $hydratedLoser = WebhookCall::query()->findOrFail($loser->getKey());

    expect($hydratedLoser->getAttribute('event_id'))->toBe('evt_original');

    (new OwnerDedupWebhookProcessor($hydratedLoser))->handle();

    $settled = WebhookCall::query()->findOrFail($loser->getKey());

    expect($settled->getAttribute('processed_at'))->not->toBeNull()
        ->and($settled->getAttribute('status'))->toBe('processed')
        ->and($settled->getAttribute('event_id'))->toBeNull()
        ->and($settled->getAttribute('event_type'))->toBeNull()
        ->and($settled->getAttribute('owner_type'))->toBeNull()
        ->and($settled->getAttribute('owner_id'))->toBeNull()
        ->and($settled->getAttribute('owner_hash'))->toBeNull();
});

it('avoids schema probes and redundant by-key selects while handling a webhook', function (): void {
    $call = WebhookCall::query()->create([
        'name' => 'owner-dedup',
        'url' => 'https://example.test/webhooks/owner-dedup',
        'headers' => [],
        'payload' => ['event_type' => 'payment.completed', 'id' => 'evt_no_probe'],
        'exception' => null,
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();

    (new OwnerDedupWebhookProcessor($call))->handle();

    $log = DB::getQueryLog();
    DB::disableQueryLog();

    $schemaProbes = array_filter($log, static fn (array $entry): bool => str_contains((string) $entry['query'], 'pg_catalog')
        || str_contains((string) $entry['query'], 'information_schema'));

    $byKeySelects = array_filter($log, static function (array $entry): bool {
        $sql = mb_strtolower(mb_ltrim((string) $entry['query']));

        return str_starts_with($sql, 'select')
            && str_contains($sql, 'webhook_calls')
            && str_contains($sql, '"id" = ');
    });

    $duplicateQueries = array_filter($log, static fn (array $entry): bool => str_contains(mb_strtolower((string) $entry['query']), 'select exists'));

    expect($schemaProbes)->toBe([])
        ->and($duplicateQueries)->toBe([])
        ->and($byKeySelects)->toHaveCount(2)
        ->and(OwnerDedupWebhookProcessor::$processed)->toHaveCount(1);
});

final class FailingOnceWebhookProcessor extends ProcessWebhookJob
{
    public function handle(): void
    {
        app(ProcessWebhookCall::class)->process(
            webhookCallId: (int) $this->webhookCall->getKey(),
            processEvent: function (string $eventType, array $payload): void {
                $this->processEvent($eventType, $payload);
            },
            extractOwner: fn (array $payload): array => $this->extractOwner($payload),
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function extractOwner(array $payload): array
    {
        return [$payload['__owner_type'] ?? null, $payload['__owner_id'] ?? null];
    }

    protected function processEvent(string $eventType, array $payload): void
    {
        throw new RuntimeException('delivery processing failed');
    }
}

it('recovers a failed delivery when the provider redelivers the same event', function (): void {
    OwnerDedupWebhookProcessor::reset();

    $payload = [
        'event_type' => 'payment.completed',
        'id' => 'evt_failed_redelivery',
        '__owner_type' => 'team',
        '__owner_id' => 'owner-one',
    ];

    $failed = WebhookCall::query()->create([
        'name' => 'owner-dedup',
        'url' => 'https://example.test/webhooks/owner-dedup',
        'headers' => [],
        'payload' => $payload,
        'exception' => null,
    ]);

    expect(fn () => (new FailingOnceWebhookProcessor($failed))->handle())
        ->toThrow(RuntimeException::class);

    $retry = WebhookCall::query()->create([
        'name' => 'owner-dedup',
        'url' => 'https://example.test/webhooks/owner-dedup',
        'headers' => [],
        'payload' => $payload,
        'exception' => null,
    ]);

    (new OwnerDedupWebhookProcessor($retry))->handle();

    $failed->refresh();
    (new OwnerDedupWebhookProcessor($failed))->handle();

    expect(OwnerDedupWebhookProcessor::$processed)->toHaveCount(1)
        ->and($retry->fresh()?->processed_at)->not->toBeNull()
        ->and($failed->status)->toBe('superseded')
        ->and($failed->getAttribute('event_id'))->toStartWith('superseded:')
        ->and($failed->getAttribute('exception'))->not->toBeNull()
        ->and($retry->fresh()?->getAttribute('failed_at'))->toBeNull()
        ->and($retry->fresh()?->getAttribute('exception'))->toBeNull();
});

it('does not release a processed holder for a stale redelivery', function (): void {
    OwnerDedupWebhookProcessor::reset();

    $payload = [
        'event_type' => 'payment.completed',
        'id' => 'evt_processed_redelivery',
        '__owner_type' => 'team',
        '__owner_id' => 'owner-one',
    ];

    $processed = WebhookCall::query()->create([
        'name' => 'owner-dedup',
        'url' => 'https://example.test/webhooks/owner-dedup',
        'headers' => [],
        'payload' => $payload,
        'exception' => null,
    ]);

    (new OwnerDedupWebhookProcessor($processed))->handle();

    $redelivery = WebhookCall::query()->create([
        'name' => 'owner-dedup',
        'url' => 'https://example.test/webhooks/owner-dedup',
        'headers' => [],
        'payload' => $payload,
        'exception' => null,
    ]);

    (new OwnerDedupWebhookProcessor($redelivery))->handle();

    expect(OwnerDedupWebhookProcessor::$processed)->toHaveCount(1)
        ->and($processed->fresh()?->status)->toBe('processed')
        ->and($redelivery->fresh()?->processed_at)->not->toBeNull()
        ->and($redelivery->fresh()?->getAttribute('event_id'))->toBeNull();
});

it('deduplicates an overlapping same-owner delivery while a different owner can proceed', function (): void {
    $payload = ['type' => 'payment.completed', 'id' => 'evt_active', '__owner_type' => 'team', '__owner_id' => 'owner-one'];
    $first = WebhookCall::query()->create(['name' => 'owner-dedup', 'url' => 'https://example.test/webhooks', 'payload' => $payload]);
    $duplicate = WebhookCall::query()->create(['name' => 'owner-dedup', 'url' => 'https://example.test/webhooks', 'payload' => $payload]);
    $other = WebhookCall::query()->create(['name' => 'owner-dedup', 'url' => 'https://example.test/webhooks', 'payload' => array_replace($payload, ['__owner_id' => 'owner-two'])]);

    ProcessWebhookCallAction::run(
        webhookCall: $first,
        extractEventType: fn (array $data): string => $data['type'],
        extractEventId: fn (array $data): string => $data['id'],
        processEvent: function (string $eventType, array $data) use ($first, $duplicate, $other): void {
            expect($first->fresh()?->status)->toBe('processing');

            (new OwnerDedupWebhookProcessor($duplicate))->handle();
            (new OwnerDedupWebhookProcessor($other))->handle();

            expect(OwnerDedupWebhookProcessor::$processed)->toHaveCount(1)
                ->and($duplicate->fresh()?->getAttribute('event_id'))->toBeNull()
                ->and($other->fresh()?->getAttribute('event_type'))->toBe($eventType);
        },
        extractOwner: fn (array $data): array => [$data['__owner_type'], $data['__owner_id']],
    );

    expect($first->fresh()?->status)->toBe('processed')
        ->and($other->fresh()?->status)->toBe('processed');
});

it('supersedes a stale processing holder and rejects its late outcome', function (): void {
    $payload = ['event_type' => 'payment.completed', 'id' => 'evt_zombie'];
    $first = WebhookCall::query()->create(['name' => 'owner-dedup', 'url' => 'https://example.test/webhooks', 'payload' => $payload]);
    $second = WebhookCall::query()->create(['name' => 'owner-dedup', 'url' => 'https://example.test/webhooks', 'payload' => $payload]);

    expect(fn () => ProcessWebhookCallAction::run(
        webhookCall: $first,
        extractEventType: fn (array $data): string => $data['event_type'],
        extractEventId: fn (array $data): string => $data['id'],
        processEvent: function () use ($first, $second): void {
            DB::table('webhook_calls')->where('id', $first->getKey())->update(['updated_at' => now()->subMinutes(31)]);
            (new OwnerDedupWebhookProcessor($second))->handle();

            throw new RuntimeException('late failure');
        },
    ))->toThrow(RuntimeException::class, 'late failure');

    expect($first->fresh()?->status)->toBe('superseded')
        ->and($second->fresh()?->status)->toBe('processed')
        ->and($first->fresh()?->getAttribute('claim_token'))->toBeNull()
        ->and(OwnerDedupWebhookProcessor::$processed)->toHaveCount(1);
});

it('fences an old worker after the same delivery is reclaimed', function (): void {
    $call = WebhookCall::query()->create([
        'name' => 'owner-dedup',
        'url' => 'https://example.test/webhooks',
        'payload' => ['event_type' => 'payment.completed', 'id' => 'evt_reclaimed'],
    ]);

    expect(fn () => ProcessWebhookCallAction::run(
        webhookCall: $call,
        extractEventType: fn (array $data): string => $data['event_type'],
        extractEventId: fn (array $data): string => $data['id'],
        processEvent: function () use ($call): void {
            DB::table('webhook_calls')->where('id', $call->getKey())->update(['updated_at' => now()->subMinutes(31)]);
            (new OwnerDedupWebhookProcessor($call->fresh()))->handle();

            throw new RuntimeException('late failure');
        },
    ))->toThrow(RuntimeException::class, 'late failure');

    expect($call->fresh()?->status)->toBe('processed')
        ->and($call->fresh()?->exception)->toBeNull()
        ->and($call->fresh()?->getAttribute('claim_token'))->toBeNull();
});

it('skips identity and owner extraction for settled deliveries', function (string $status): void {
    $call = WebhookCall::query()->forceCreate([
        'name' => 'owner-dedup',
        'url' => 'https://example.test/webhooks',
        'payload' => ['event_type' => 'payment.completed', 'id' => 'evt_settled'],
        'status' => $status,
        'processed_at' => $status === 'processed' ? now() : null,
    ]);

    ProcessWebhookCallAction::run(
        webhookCall: $call,
        extractEventType: fn (): string => throw new RuntimeException('Unexpected event extraction'),
        extractEventId: fn (): ?string => throw new RuntimeException('Unexpected identity extraction'),
        processEvent: fn () => throw new RuntimeException('Unexpected processing'),
        extractOwner: fn (): array => throw new RuntimeException('Removed tenant'),
    );

    expect($call->fresh()?->status)->toBe($status);
})->with(['processed', 'superseded']);

it('records pre-claim failures without mutating the caller model', function (): void {
    $call = WebhookCall::query()->forceCreate([
        'name' => 'owner-dedup',
        'url' => 'https://example.test/webhooks',
        'payload' => ['event_type' => 'payment.completed', 'id' => 'evt_preclaim_failure'],
        'status' => 'pending',
    ]);
    $original = $call->getAttributes();

    expect(fn () => ProcessWebhookCallAction::run(
        webhookCall: $call,
        extractEventType: fn (array $data): string => $data['event_type'],
        extractEventId: fn (array $data): string => $data['id'],
        processEvent: fn () => throw new RuntimeException('Unexpected processing'),
        extractOwner: fn (): array => throw new RuntimeException('Owner resolution failed'),
    ))->toThrow(RuntimeException::class, 'Owner resolution failed');

    expect($call->getAttributes())->toBe($original)
        ->and($call->fresh()?->status)->toBe('failed')
        ->and($call->fresh()?->getAttribute('exception')['message'])->toBe('Owner resolution failed');
});
