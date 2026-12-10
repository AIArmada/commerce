<?php

declare(strict_types=1);

use AIArmada\Chip\Features\WebhookDelivery\Actions\CleanWebhooks;
use AIArmada\Chip\Features\WebhookDelivery\Actions\WebhookRetryManager;
use AIArmada\Chip\Features\WebhookDelivery\EntryPoints\Commands\CleanWebhooksCommand;
use AIArmada\Chip\Features\WebhookDelivery\EntryPoints\Commands\RetryWebhooksCommand;
use AIArmada\Chip\Features\WebhookDelivery\Support\WebhookOwnerBatchRunner;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use Carbon\CarbonImmutable;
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

        $webhook = $this->storeChipWebhook([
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

        expect($webhook->ownerType)->toBeNull()
            ->and($webhook->ownerId)->toBeNull();

        $this->artisan(CleanWebhooksCommand::class, ['--dry-run' => true])
            ->expectsOutputToContain('Found 1 webhook(s) older than 30 days')
            ->expectsOutput('Dry run mode - no webhooks will be deleted.')
            ->assertSuccessful();

        expect($this->countChipWebhooks())->toBe(1);

        $this->artisan(CleanWebhooksCommand::class)
            ->expectsConfirmation('Are you sure you want to delete 1 webhook records?', 'no')
            ->expectsOutput('Operation cancelled.')
            ->assertSuccessful();

        expect($this->countChipWebhooks())->toBe(1);

        $this->artisan(CleanWebhooksCommand::class, ['--days' => 30, '--status' => 'processed'])
            ->expectsOutputToContain('Found 1 webhook(s) older than 30 days')
            ->expectsConfirmation('Are you sure you want to delete 1 webhook records?', 'yes')
            ->expectsOutput('Successfully deleted 1 webhook record(s).')
            ->assertSuccessful();

        expect($this->countChipWebhooks())->toBe(0);
    });

    it('respects custom days option', function (): void {
        $this->storeChipWebhook([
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
        $this->storeChipWebhook([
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
        config()->set('chip.owner.enabled', false);

        $this->artisan(RetryWebhooksCommand::class)
            ->expectsOutput('No webhooks are eligible for retry.')
            ->assertSuccessful();
    });

    it('shows table in dry-run mode without claiming the delivery', function (): void {
        config()->set('chip.owner.enabled', false);

        $webhook = $this->storeChipWebhook([
            'title' => 'Test Webhook',
            'event_type' => 'purchase.paid',
            'retry_count' => 2,
            'last_error' => 'Connection timeout',
            'payload' => [],
            'status' => 'failed',
        ]);

        $this->artisan(RetryWebhooksCommand::class, ['--dry-run' => true])
            ->expectsOutputToContain('Found 1 webhook(s) eligible for retry')
            ->expectsOutput('Dry run mode - no webhooks will be processed.')
            ->assertSuccessful();

        expect($this->findChipWebhook($webhook->id)?->retryCount)->toBe(2)
            ->and($this->findChipWebhook($webhook->id)?->status)->toBe('failed');
    });

    it('respects limit option', function (): void {
        config()->set('chip.owner.enabled', false);

        for ($i = 0; $i < 3; $i++) {
            $this->storeChipWebhook([
                'event_type' => 'purchase.paid',
                'payload' => ['id' => 'retry-' . $i],
                'status' => 'failed',
                'retry_count' => 0,
            ]);
        }

        $this->artisan(RetryWebhooksCommand::class, ['--limit' => 2, '--dry-run' => true])
            ->expectsOutputToContain('Found 2 webhook(s) eligible for retry')
            ->assertSuccessful();

        expect(count($this->listChipWebhooks('failed')))->toBe(3);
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

        $webhook = OwnerContext::withOwner($ownerB, fn () => $this->storeChipWebhook([
            'event_type' => 'purchase.paid',
            'payload' => ['id' => 'retry-target'],
            'status' => 'failed',
            'retry_count' => 0,
        ]));

        $result = OwnerContext::withOwner($ownerA, fn () => app(WebhookRetryManager::class)->retry($webhook));

        expect($result->isSkipped())->toBeTrue()
            ->and(OwnerContext::withOwner($ownerB, fn () => $this->findChipWebhook($webhook->id)?->retryCount))->toBe(0);
    });

    it('treats limit as a global cap across owners', function (): void {
        config()->set('chip.owner.enabled', true);
        app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver(null));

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

        foreach ([$ownerA, $ownerB] as $owner) {
            OwnerContext::withOwner($owner, function (): void {
                for ($i = 0; $i < 2; $i++) {
                    $this->storeChipWebhook([
                        'event_type' => 'purchase.paid',
                        'payload' => ['id' => 'owner-retry-' . $i],
                        'status' => 'failed',
                        'retry_count' => 0,
                    ]);
                }
            });
        }

        $this->artisan(RetryWebhooksCommand::class, ['--limit' => 3, '--dry-run' => true])
            ->expectsOutputToContain('Found 2 webhook(s) eligible for retry')
            ->expectsOutputToContain('Found 1 webhook(s) eligible for retry')
            ->assertSuccessful();

        foreach ([$ownerA, $ownerB] as $owner) {
            expect(OwnerContext::withOwner($owner, fn (): int => count(array_filter($this->listChipWebhooks('failed'), fn ($row) => $row->retryCount === 0))))->toBe(2);
        }
    });
});

it('prunes old duplicate deliveries only for the requested owner', function (): void {
    config()->set('chip.owner.enabled', true);
    $owner = User::query()->create(['name' => 'Cleanup Owner', 'email' => 'cleanup-owner@example.com', 'password' => 'secret']);
    $other = User::query()->create(['name' => 'Other Cleanup Owner', 'email' => 'other-cleanup-owner@example.com', 'password' => 'secret']);

    $rows = [];
    foreach ([$owner, $other] as $tenant) {
        $rows[] = WebhookCall::query()->forceCreate([
            'name' => 'chip.webhook',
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
        'name' => 'chip.webhook',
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
