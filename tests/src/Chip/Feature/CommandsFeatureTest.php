<?php

declare(strict_types=1);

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
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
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

    it('shows count and does not delete in dry-run mode', function (): void {
        // Create old webhook
        Webhook::forceCreate([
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

        $this->artisan(CleanWebhooksCommand::class, ['--dry-run' => true])
            ->expectsOutputToContain('Found 1 webhook(s) older than 30 days')
            ->expectsOutput('Dry run mode - no webhooks will be deleted.')
            ->assertSuccessful();

        expect(Webhook::count())->toBe(1); // Still exists
    });

    it('deletes webhooks when confirmed', function (): void {
        // Create old webhook
        Webhook::forceCreate([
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

        $this->artisan(CleanWebhooksCommand::class, ['--days' => 30, '--status' => 'processed'])
            ->expectsOutputToContain('Found 1 webhook(s) older than 30 days')
            ->expectsConfirmation('Are you sure you want to delete 1 webhook records?', 'yes')
            ->expectsOutput('Successfully deleted 1 webhook record(s).')
            ->assertSuccessful();

        expect(Webhook::count())->toBe(0);
    });

    it('cancels when user declines confirmation', function (): void {
        Webhook::forceCreate([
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

        $this->artisan(CleanWebhooksCommand::class)
            ->expectsConfirmation('Are you sure you want to delete 1 webhook records?', 'no')
            ->expectsOutput('Operation cancelled.')
            ->assertSuccessful();

        expect(Webhook::count())->toBe(1); // Still exists
    });

    it('respects custom days option', function (): void {
        Webhook::forceCreate([
            'title' => 'Test Webhook',
            'event_type' => 'purchase.paid',
            'events' => ['purchase.paid'],
            'payload' => ['test' => 'data'],
            'status' => 'processed',
            'created_at' => now()->subDays(10), // Only 10 days old
            'created_on' => now()->subDays(10)->timestamp,
            'updated_on' => now()->subDays(10)->timestamp,
            'callback' => 'http://example.com/webhook',
        ]);

        // Default 30 days should not find it
        $this->artisan(CleanWebhooksCommand::class, ['--days' => 30])
            ->expectsOutput('No webhooks found matching the criteria.')
            ->assertSuccessful();

        // 5 days should find it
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

        // Default status 'processed' should not find 'failed'
        $this->artisan(CleanWebhooksCommand::class, ['--status' => 'processed'])
            ->expectsOutput('No webhooks found matching the criteria.')
            ->assertSuccessful();

        // status 'all' should find it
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

        // With limit 2, should only show 2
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
