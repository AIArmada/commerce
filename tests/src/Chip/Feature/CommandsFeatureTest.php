<?php

declare(strict_types=1);

use AIArmada\Chip\Features\Collect\Persistence\PurchaseIdempotencyLedger;
use AIArmada\Chip\Features\WebhookDelivery\Actions\CleanWebhooks;
use AIArmada\Chip\Features\WebhookDelivery\Actions\WebhookRetryManager;
use AIArmada\Chip\Features\WebhookDelivery\EntryPoints\Commands\CleanWebhooksCommand;
use AIArmada\Chip\Features\WebhookDelivery\EntryPoints\Commands\RetryWebhooksCommand;
use AIArmada\Chip\Features\WebhookDelivery\Models\Webhook;
use AIArmada\Chip\Features\WebhookDelivery\Support\WebhookOwnerBatchRunner;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Spatie\WebhookClient\Models\WebhookCall;

describe('CleanWebhooksCommand', function (): void {
    it('rejects nonpositive retention periods and unknown statuses', function (): void {
        $this->artisan(CleanWebhooksCommand::class, ['--days' => -1])
            ->assertFailed();

        $this->artisan(CleanWebhooksCommand::class, ['--status' => 'unexpected'])
            ->assertFailed();
    });

    it('shows message when no webhooks found', function (): void {
        $this->artisan(CleanWebhooksCommand::class)
            ->expectsOutput('No webhooks found matching the criteria.')
            ->assertSuccessful();
    });

    it('preserves old webhooks in dry-run and on refusal, then deletes on confirmation with an ambient owner in unscoped mode', function (): void {
        config()->set('chip.owner.enabled', false);
        expect(OwnerContext::resolve())->not->toBeNull();

        $webhook = Webhook::forceCreate([
            'title' => 'Test Webhook',
            'event_type' => 'purchase.paid',
            'events' => ['purchase.paid'],
            'payload' => ['test' => 'data'],
            'status' => 'processed',
            'created_at' => now()->subDays(60),
            'created_on' => now()->subDays(60)->timestamp,
            'updated_on' => now()->subDays(60)->timestamp,
            'callback' => 'http://example.com/webhook',
        ]);

        expect($webhook->owner_type)->toBeNull()
            ->and($webhook->owner_id)->toBeNull();

        $this->artisan(CleanWebhooksCommand::class, ['--dry-run' => true])
            ->expectsOutputToContain('Found 1 webhook(s) older than 30 days')
            ->expectsOutput('Dry run mode - no webhooks will be deleted.')
            ->assertSuccessful();

        expect(Webhook::count())->toBe(1);

        $this->artisan(CleanWebhooksCommand::class)
            ->expectsConfirmation('Are you sure you want to delete 1 webhook records?', 'no')
            ->expectsOutput('Operation cancelled.')
            ->assertSuccessful();

        expect(Webhook::count())->toBe(1);

        $this->artisan(CleanWebhooksCommand::class, ['--days' => 30, '--status' => 'processed'])
            ->expectsOutputToContain('Found 1 webhook(s) older than 30 days')
            ->expectsConfirmation('Are you sure you want to delete 1 webhook records?', 'yes')
            ->expectsOutput('Successfully deleted 1 webhook record(s).')
            ->assertSuccessful();

        expect(Webhook::count())->toBe(0);
    });

    it('respects custom days option', function (): void {
        Webhook::forceCreate([
            'title' => 'Test Webhook',
            'event_type' => 'purchase.paid',
            'events' => ['purchase.paid'],
            'payload' => ['test' => 'data'],
            'status' => 'processed',
            'created_at' => now()->subDays(10),
            'created_on' => now()->subDays(10)->timestamp,
            'updated_on' => now()->subDays(10)->timestamp,
            'callback' => 'http://example.com/webhook',
        ]);

        $this->artisan(CleanWebhooksCommand::class, ['--days' => 30])
            ->expectsOutput('No webhooks found matching the criteria.')
            ->assertSuccessful();

        $this->artisan(CleanWebhooksCommand::class, ['--days' => 5, '--dry-run' => true])
            ->expectsOutputToContain('Found 1 webhook(s)')
            ->assertSuccessful();
    });

    it('respects status all option', function (): void {
        Webhook::forceCreate([
            'title' => 'Test Webhook',
            'event_type' => 'purchase.paid',
            'events' => ['purchase.paid'],
            'payload' => ['test' => 'data'],
            'status' => 'failed',
            'created_at' => now()->subDays(60),
            'created_on' => now()->subDays(60)->timestamp,
            'updated_on' => now()->subDays(60)->timestamp,
            'callback' => 'http://example.com/webhook',
        ]);

        $this->artisan(CleanWebhooksCommand::class, ['--status' => 'processed'])
            ->expectsOutput('No webhooks found matching the criteria.')
            ->assertSuccessful();

        $this->artisan(CleanWebhooksCommand::class, ['--status' => 'all', '--dry-run' => true])
            ->expectsOutputToContain('Found 1 webhook(s)')
            ->assertSuccessful();
    });
});

describe('RetryWebhooksCommand', function (): void {
    it('shows message when no webhooks are eligible in owner mode without stored owners', function (): void {
        config()->set('chip.owner.enabled', true);

        $this->artisan(RetryWebhooksCommand::class)
            ->expectsOutput('No webhooks are eligible for retry.')
            ->assertSuccessful();
    });

    it('shows message when no webhooks are eligible', function (): void {
        $retryManager = Mockery::mock(WebhookRetryManager::class);
        $retryManager->shouldReceive('getRetryableWebhooks')
            ->once()
            ->andReturn(new EloquentCollection);

        $this->app->instance(WebhookRetryManager::class, $retryManager);

        $this->artisan(RetryWebhooksCommand::class)
            ->expectsOutput('No webhooks are eligible for retry.')
            ->assertSuccessful();
    });

    it('shows table in dry-run mode', function (): void {
        $mockWebhook = new Webhook([
            'id' => 'webhook-123',
            'title' => 'Test Webhook',
            'event_type' => 'purchase.paid',
            'retry_count' => 2,
            'last_error' => 'Connection timeout',
            'payload' => [],
            'created_on' => time(),
            'updated_on' => time(),
            'callback' => 'http://example.com/webhook',
            'events' => ['purchase.paid'],
        ]);

        $retryManager = Mockery::mock(WebhookRetryManager::class);
        $retryManager->shouldReceive('getRetryableWebhooks')
            ->once()
            ->andReturn(new EloquentCollection([$mockWebhook]));

        $this->app->instance(WebhookRetryManager::class, $retryManager);

        $this->artisan(RetryWebhooksCommand::class, ['--dry-run' => true])
            ->expectsOutputToContain('Found 1 webhook(s) eligible for retry')
            ->expectsOutput('Dry run mode - no webhooks will be processed.')
            ->assertSuccessful();
    });

    it('respects limit option', function (): void {
        $webhooks = collect([
            new Webhook(['id' => 'w1', 'title' => 'Test Webhook', 'events' => ['purchase.paid'], 'event_type' => 'purchase.paid', 'retry_count' => 1, 'payload' => [], 'created_on' => time(), 'updated_on' => time(), 'callback' => 'http://example.com/webhook']),
            new Webhook(['id' => 'w2', 'title' => 'Test Webhook', 'events' => ['purchase.paid'], 'event_type' => 'purchase.paid', 'retry_count' => 1, 'payload' => [], 'created_on' => time(), 'updated_on' => time(), 'callback' => 'http://example.com/webhook']),
            new Webhook(['id' => 'w3', 'title' => 'Test Webhook', 'events' => ['purchase.paid'], 'event_type' => 'purchase.paid', 'retry_count' => 1, 'payload' => [], 'created_on' => time(), 'updated_on' => time(), 'callback' => 'http://example.com/webhook']),
        ]);

        $retryManager = Mockery::mock(WebhookRetryManager::class);
        $retryManager->shouldReceive('getRetryableWebhooks')
            ->once()
            ->andReturn(new EloquentCollection($webhooks->all()));

        $this->app->instance(WebhookRetryManager::class, $retryManager);

        $this->artisan(RetryWebhooksCommand::class, ['--limit' => 2, '--dry-run' => true])
            ->expectsOutputToContain('Found 2 webhook(s) eligible for retry')
            ->assertSuccessful();
    });

    it('does not switch tenant context when asked to retry another owner delivery', function (): void {
        config()->set('chip.owner.enabled', true);

        $ownerA = User::query()->create([
            'name' => 'Retry Caller',
            'email' => 'retry-caller@example.com',
            'password' => 'secret',
        ]);

        $ownerB = User::query()->create([
            'name' => 'Retry Target',
            'email' => 'retry-target@example.com',
            'password' => 'secret',
        ]);

        $webhook = OwnerContext::withOwner($ownerB, fn () => Webhook::forceCreate([
            'event_type' => 'purchase.paid',
            'payload' => ['id' => 'retry-target'],
            'status' => 'failed',
            'retry_count' => 0,
        ]));

        $result = OwnerContext::withOwner($ownerA, fn () => app(WebhookRetryManager::class)->retry($webhook));

        expect($result->isSkipped())->toBeTrue()
            ->and(OwnerContext::withOwner($ownerB, fn () => $webhook->fresh()->retry_count))->toBe(0);
    });

    it('treats limit as a global cap across owners', function (): void {
        config()->set('chip.owner.enabled', true);

        $ownerA = User::query()->create([
            'name' => 'Retry Owner A',
            'email' => 'retry-owner-a@example.com',
            'password' => 'secret',
        ]);

        $ownerB = User::query()->create([
            'name' => 'Retry Owner B',
            'email' => 'retry-owner-b@example.com',
            'password' => 'secret',
        ]);

        OwnerContext::withOwner($ownerA, function (): void {
            Webhook::forceCreate([
                'title' => 'Owner A webhook',
                'event_type' => 'purchase.paid',
                'events' => ['purchase.paid'],
                'payload' => ['test' => 'owner-a'],
                'status' => 'failed',
                'created_on' => time(),
                'updated_on' => time(),
                'callback' => 'http://example.com/webhook',
            ]);
        });

        OwnerContext::withOwner($ownerB, function (): void {
            Webhook::forceCreate([
                'title' => 'Owner B webhook',
                'event_type' => 'purchase.paid',
                'events' => ['purchase.paid'],
                'payload' => ['test' => 'owner-b'],
                'status' => 'failed',
                'created_on' => time(),
                'updated_on' => time(),
                'callback' => 'http://example.com/webhook',
            ]);
        });

        $retryManager = Mockery::mock(WebhookRetryManager::class);
        $retryManager->shouldReceive('getRetryableWebhooks')
            ->once()
            ->andReturnUsing(function (): EloquentCollection {
                $owner = OwnerContext::resolve();

                expect($owner)->not->toBeNull();

                return new EloquentCollection([
                    new Webhook(['id' => 'w-owner-1', 'title' => 'Test Webhook', 'events' => ['purchase.paid'], 'event_type' => 'purchase.paid', 'retry_count' => 1, 'payload' => [], 'created_on' => time(), 'updated_on' => time(), 'callback' => 'http://example.com/webhook']),
                    new Webhook(['id' => 'w-owner-2', 'title' => 'Test Webhook', 'events' => ['purchase.paid'], 'event_type' => 'purchase.paid', 'retry_count' => 1, 'payload' => [], 'created_on' => time(), 'updated_on' => time(), 'callback' => 'http://example.com/webhook']),
                ]);
            });

        $this->app->instance(WebhookRetryManager::class, $retryManager);

        $this->artisan(RetryWebhooksCommand::class, ['--limit' => 2, '--dry-run' => true])
            ->expectsOutputToContain('Found 2 webhook(s) eligible for retry')
            ->assertSuccessful();
    });
});

it('prunes old duplicate deliveries only for the requested owner', function (): void {
    config()->set('chip.owner.enabled', true);
    $owner = User::query()->create(['name' => 'Cleanup Owner', 'email' => 'cleanup-owner@example.com', 'password' => 'secret']);
    $other = User::query()->create(['name' => 'Other Cleanup Owner', 'email' => 'other-cleanup-owner@example.com', 'password' => 'secret']);

    $rows = [];
    foreach ([$owner, $other] as $tenant) {
        $rows[] = WebhookCall::query()->forceCreate([
            'name' => Webhook::WEBHOOK_NAME,
            'url' => 'https://example.test/webhook',
            'payload' => [],
            'status' => 'processed',
            'processed_at' => now()->subDays(40),
            'created_at' => now()->subDays(40),
            'owner_type' => $tenant->getMorphClass(),
            'owner_id' => (string) $tenant->getKey(),
        ]);
    }

    $cleaner = app(CleanWebhooks::class);
    $cutoff = CarbonImmutable::now()->subDays(30);

    expect(OwnerContext::withOwner($owner, fn () => $cleaner->handle($cutoff, 'processed', $owner)))->toBe(1)
        ->and($rows[0]->fresh())->toBeNull()
        ->and($rows[1]->fresh())->not->toBeNull();
});

it('discovers owners with only duplicate webhook rows for retention', function (): void {
    config()->set('chip.owner.enabled', true);
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver(null));
    $owner = User::query()->create(['name' => 'Duplicate Only Owner', 'email' => 'duplicate-only-owner@example.com', 'password' => 'secret']);
    $row = WebhookCall::query()->forceCreate([
        'name' => Webhook::WEBHOOK_NAME,
        'url' => 'https://example.test/webhook',
        'payload' => [],
        'status' => 'processed',
        'processed_at' => now()->subDays(40),
        'created_at' => now()->subDays(40),
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => (string) $owner->getKey(),
    ]);

    $cleaner = app(CleanWebhooks::class);
    $cutoff = CarbonImmutable::now()->subDays(30);
    expect(OwnerContext::resolve())->toBeNull();

    $deleted = app(WebhookOwnerBatchRunner::class)->run(function ($tenant) use ($cleaner, $cutoff, $owner): array {
        expect($tenant?->getKey())->toBe($owner->getKey());
        $count = $cleaner->handle($cutoff, 'processed', $tenant);

        return ['processed' => $count, 'succeeded' => $count, 'failed' => 0];
    });

    expect($deleted['succeeded'])->toBe(1)
        ->and($row->fresh())->toBeNull();
});

it('discovers only owners with rows matching the batch filter and honors the limit', function (): void {
    config()->set('chip.owner.enabled', true);
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver(null));

    $ineligibleOwner = User::query()->create(['name' => 'Ineligible Owner', 'email' => 'ineligible-owner@example.com', 'password' => 'secret']);
    $eligibleOwner = User::query()->create(['name' => 'Eligible Owner', 'email' => 'eligible-owner@example.com', 'password' => 'secret']);

    OwnerContext::withOwner($ineligibleOwner, function (): void {
        Webhook::forceCreate([
            'title' => 'Processed webhook',
            'event_type' => 'purchase.paid',
            'events' => ['purchase.paid'],
            'payload' => [],
            'status' => 'processed',
            'created_on' => time(),
            'updated_on' => time(),
            'callback' => 'https://example.test/webhook',
        ]);
    });

    OwnerContext::withOwner($eligibleOwner, function (): void {
        Webhook::forceCreate([
            'title' => 'Failed webhook',
            'event_type' => 'purchase.paid',
            'events' => ['purchase.paid'],
            'payload' => [],
            'status' => 'failed',
            'created_on' => time(),
            'updated_on' => time(),
            'callback' => 'https://example.test/webhook',
        ]);
    });

    $seenOwners = [];
    $totals = app(WebhookOwnerBatchRunner::class)->run(
        function ($tenant) use (&$seenOwners): array {
            $seenOwners[] = (string) $tenant?->getKey();

            return ['processed' => 1, 'succeeded' => 1, 'failed' => 0];
        },
        1,
        function (Builder $query): void {
            $query->where('status', 'failed');
        },
    );

    expect($seenOwners)->toBe([(string) $eligibleOwner->getKey()])
        ->and($totals['processed'])->toBe(1);
});

it('skips owners that only have non-stub purchases during prune discovery', function (): void {
    config()->set('chip.owner.enabled', true);
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver(null));

    $stubOwner = User::query()->create(['name' => 'Stub Owner', 'email' => 'stub-owner@example.com', 'password' => 'secret']);
    $noiseOwner = User::query()->create(['name' => 'Noise Owner', 'email' => 'noise-owner@example.com', 'password' => 'secret']);

    DB::table('chip_purchases')->insert([
        'id' => '01920000-0000-7000-8000-000000009301',
        'type' => 'purchase',
        'brand_id' => '01920000-0000-7000-8000-000000009302',
        'created_on' => time(),
        'updated_on' => time(),
        'client' => json_encode([]),
        'purchase' => json_encode(['total' => 1000, 'currency' => 'MYR']),
        'issuer_details' => json_encode([]),
        'transaction_data' => json_encode([]),
        'status_history' => json_encode([]),
        'status' => 'paid',
        'refund_availability' => 'all',
        'refundable_amount' => 1000,
        'send_receipt' => false,
        'is_test' => true,
        'is_recurring_token' => false,
        'skip_capture' => false,
        'force_recurring' => false,
        'marked_as_paid' => false,
        'platform' => 'api',
        'product' => 'purchases',
        'owner_type' => $noiseOwner->getMorphClass(),
        'owner_id' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    OwnerContext::withOwner($stubOwner, function (): void {
        $ledger = new PurchaseIdempotencyLedger;
        $stub = $ledger->reserve(
            '01920000-0000-7000-8000-000000009310',
            'owner-filter-prune',
            hash('sha256', 'owner-filter'),
            [
                'client' => ['email' => 'buyer@example.com'],
                'purchase' => ['currency' => 'MYR'],
            ],
        );
        $metadata = $stub->metadata;
        $metadata['chip_idempotency']['reserved_at'] = time() - 90000;
        $stub->forceFill(['metadata' => $metadata])->save();
    });

    $this->artisan('chip:prune-idempotency-stubs', ['--dry-run' => true, '--limit' => 5])
        ->expectsOutput('Found 1 expired idempotency stub(s).')
        ->assertSuccessful();
});
