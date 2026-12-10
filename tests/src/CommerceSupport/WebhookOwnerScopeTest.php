<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Features\Webhooks\Api\ReadWebhookCalls;
use AIArmada\CommerceSupport\Features\Webhooks\Api\StoreWebhookCall;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookOwnerTuple;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookRetention;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookRetries;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookStats;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    Schema::dropIfExists('webhook_calls');
    /** @var Migration $migration */
    $migration = require dirname(__DIR__, 3) . '/packages/commerce-support/database/migrations/1970_01_01_000004_create_webhook_calls_table.php.stub';
    $migration->up();

    config([
        'chip.owner.enabled' => true,
        'chip.owner.include_global' => false,
        'evil.owner.enabled' => false,
    ]);
});

function webhookScopeOwner(string $key): Model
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

function webhookScopeSeedRow(?string $ownerId, string $status = 'failed', ?CarbonImmutable $createdAt = null): int
{
    return (int) DB::table('webhook_calls')->insertGetId([
        'name' => 'chip.webhook',
        'url' => 'https://example.test/webhook',
        'owner_type' => $ownerId === null ? null : 'tenant',
        'owner_id' => $ownerId,
        'status' => $status,
        'event_type' => 'purchase.paid',
        'payload' => json_encode(['id' => 'evt_scope'], JSON_THROW_ON_ERROR),
        'retry_count' => 0,
        'created_at' => $createdAt ?? CarbonImmutable::now(),
        'updated_at' => $createdAt ?? CarbonImmutable::now(),
    ]);
}

/** @return list<array{0: ?string, 1: ?string}> */
function webhookScopeSeedTenants(): array
{
    return [
        ['tenant', 'one'],
        ['tenant', 'two'],
        [null, null],
    ];
}

it('denies reading webhook calls with another owners tuple', function (): void {
    foreach (['one', 'two', null] as $ownerId) {
        webhookScopeSeedRow($ownerId);
    }

    OwnerContext::withOwner(webhookScopeOwner('one'), function (): void {
        $reads = app(ReadWebhookCalls::class);

        expect(fn () => $reads->listByProvider(
            provider: 'chip.webhook',
            status: null,
            eventOrFailedOnly: false,
            since: null,
            orderBy: 'id',
            direction: 'asc',
            limit: 100,
            owner: new WebhookOwnerTuple('tenant', 'two'),
        ))->toThrow(LogicException::class, 'does not match the current owner context');

        expect(fn () => app(WebhookStats::class)->health(
            'chip.webhook',
            CarbonImmutable::now()->subDay(),
            new WebhookOwnerTuple('tenant', 'two'),
        ))->toThrow(LogicException::class, 'does not match the current owner context');

        $own = $reads->listByProvider(
            provider: 'chip.webhook',
            status: null,
            eventOrFailedOnly: false,
            since: null,
            orderBy: 'id',
            direction: 'asc',
            limit: 100,
            owner: new WebhookOwnerTuple('tenant', 'one'),
        );

        expect(array_map(fn ($row): ?string => $row->ownerId, $own))->toBe(['one']);
    });
});

it('does not leak rows through a disabled decoy owner config key', function (): void {
    foreach (['one', 'two', null] as $ownerId) {
        webhookScopeSeedRow($ownerId);
    }

    OwnerContext::withOwner(webhookScopeOwner('one'), function (): void {
        $reads = app(ReadWebhookCalls::class)->listByProvider(
            provider: 'chip.webhook',
            status: null,
            eventOrFailedOnly: false,
            since: null,
            orderBy: 'id',
            direction: 'asc',
            limit: 100,
        );

        expect(array_map(fn ($row): ?string => $row->ownerId, $reads))->toBe(['one']);

        expect(fn () => app(ReadWebhookCalls::class)->listByProvider(
            provider: 'evil.webhook',
            status: null,
            eventOrFailedOnly: false,
            since: null,
            orderBy: 'id',
            direction: 'asc',
            limit: 100,
        ))->toThrow(LogicException::class, 'Unknown webhook provider');
    });
});

it('excludes global webhook rows without explicit global context', function (): void {
    foreach (['one', 'two', null] as $ownerId) {
        webhookScopeSeedRow($ownerId);
    }

    OwnerContext::withOwner(webhookScopeOwner('one'), function (): void {
        $reads = app(ReadWebhookCalls::class)->listByProvider(
            provider: 'chip.webhook',
            status: null,
            eventOrFailedOnly: false,
            since: null,
            orderBy: 'id',
            direction: 'asc',
            limit: 100,
        );

        expect(array_map(fn ($row): ?string => $row->ownerId, $reads))->toBe(['one'])
            ->and(app(WebhookStats::class)->health('chip.webhook', CarbonImmutable::now()->subDay())->total)->toBe(1);
    });

    OwnerContext::withOwner(null, function (): void {
        $reads = app(ReadWebhookCalls::class)->listByProvider(
            provider: 'chip.webhook',
            status: null,
            eventOrFailedOnly: false,
            since: null,
            orderBy: 'id',
            direction: 'asc',
            limit: 100,
        );

        expect(array_map(fn ($row): ?string => $row->ownerId, $reads))->toBe([null]);
    });
});

it('denies retention and retry claims with another owners tuple', function (): void {
    $old = CarbonImmutable::now()->subDays(40);
    $ownedByTwo = webhookScopeSeedRow('two', 'processed', $old);
    webhookScopeSeedRow('one', 'processed', $old);
    $retryableForTwo = webhookScopeSeedRow('two');

    OwnerContext::withOwner(webhookScopeOwner('one'), function () use ($ownedByTwo, $retryableForTwo): void {
        $cutoff = CarbonImmutable::now()->subDays(30);

        expect(fn () => app(WebhookRetention::class)->count('chip.webhook', new WebhookOwnerTuple('tenant', 'two'), $cutoff, 'all'))
            ->toThrow(LogicException::class, 'does not match the current owner context')
            ->and(fn () => app(WebhookRetries::class)->claim('chip.webhook', $retryableForTwo, new WebhookOwnerTuple('tenant', 'two'), [1 => 60], 30))
            ->toThrow(LogicException::class, 'does not match the current owner context')
            ->and(app(WebhookRetention::class)->count('chip.webhook', null, $cutoff, 'all'))->toBe(1);

        expect(DB::table('webhook_calls')->where('id', $ownedByTwo)->exists())->toBeTrue();
    });
});

it('denies storing a webhook call owned by another tenant', function (): void {
    OwnerContext::withOwner(webhookScopeOwner('one'), function (): void {
        expect(fn () => app(StoreWebhookCall::class)->store('chip.webhook', [
            'url' => 'https://example.test/webhook',
            'owner_type' => 'tenant',
            'owner_id' => 'two',
            'payload' => ['id' => 'evt_forged'],
        ]))->toThrow(LogicException::class, 'do not match the current owner context');

        $stored = app(StoreWebhookCall::class)->store('chip.webhook', [
            'url' => 'https://example.test/webhook',
            'payload' => ['id' => 'evt_own'],
        ]);

        expect($stored->ownerType)->toBe('tenant')
            ->and($stored->ownerId)->toBe('one')
            ->and(DB::table('webhook_calls')->count())->toBe(1);
    });
});

it('scopes distinct owner enumeration to the current owner context', function (): void {
    foreach (['one', 'two', null] as $ownerId) {
        webhookScopeSeedRow($ownerId);
    }

    OwnerContext::withOwner(webhookScopeOwner('one'), function (): void {
        $tuples = app(ReadWebhookCalls::class)->distinctOwnerTuples('chip.webhook');

        expect(array_map(fn (WebhookOwnerTuple $tuple): array => [$tuple->ownerType, $tuple->ownerId], $tuples))->toBe([['tenant', 'one']]);
    });

    OwnerContext::withOwner(null, function (): void {
        $tuples = app(ReadWebhookCalls::class)->distinctOwnerTuples('chip.webhook');

        expect(array_map(fn (WebhookOwnerTuple $tuple): array => [$tuple->ownerType, $tuple->ownerId], $tuples))
            ->toContain([null, null])
            ->and($tuples)->toHaveCount(3);
    });
});

it('derives webhook reads from the current owner context without a tuple', function (): void {
    foreach (webhookScopeSeedTenants() as [$ownerType, $ownerId]) {
        webhookScopeSeedRow($ownerId);
    }

    OwnerContext::withOwner(webhookScopeOwner('two'), function (): void {
        $reads = app(ReadWebhookCalls::class)->listByProvider(
            provider: 'chip.webhook',
            status: null,
            eventOrFailedOnly: false,
            since: null,
            orderBy: 'id',
            direction: 'asc',
            limit: 100,
        );

        expect(array_map(fn ($row): ?string => $row->ownerId, $reads))->toBe(['two']);
    });
});
