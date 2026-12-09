<?php

declare(strict_types=1);

use AIArmada\Chip\Actions\DispatchChipWebhookAction;
use AIArmada\Chip\Data\EnrichedWebhookPayload;
use AIArmada\Chip\Data\WebhookResult;
use AIArmada\Chip\Features\WebhookDelivery\Actions\WebhookRetryManager;
use AIArmada\Chip\Features\WebhookDelivery\Models\Webhook;
use AIArmada\Chip\Webhooks\WebhookEnricher;
use AIArmada\Chip\Webhooks\WebhookRouter;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookRetries;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class FakeRetryWebhookRouter extends WebhookRouter
{
    public ?WebhookResult $result = null;

    public function route(string $event, EnrichedWebhookPayload $payload): WebhookResult
    {
        return $this->result ?? WebhookResult::handled('OK');
    }
}

describe('WebhookRetryManager', function (): void {
    beforeEach(function (): void {
        $enricher = Mockery::mock(WebhookEnricher::class);
        $enricher->shouldReceive('enrich')->andReturnUsing(
            fn (string $event, array $payload): EnrichedWebhookPayload => new EnrichedWebhookPayload($event, $payload),
        );
        $this->router = new FakeRetryWebhookRouter;
        $this->manager = new WebhookRetryManager(new DispatchChipWebhookAction($enricher, $this->router), app(WebhookRetries::class));
    });

    describe('shouldRetry', function (): void {
        it('returns false for non-failed webhooks', function (): void {
            $webhook = Webhook::forceCreate([
                'title' => 'Test Webhook',
                'event_type' => 'purchase.paid',
                'events' => ['purchase.paid'],
                'payload' => ['test' => 'data'],
                'status' => 'processed',
                'retry_count' => 0,
                'created_on' => time(),
                'updated_on' => time(),
                'callback' => 'http://example.com/webhook',
            ]);

            expect($this->manager->shouldRetry($webhook))->toBeFalse();
        });

        it('returns true for failed webhooks with retries remaining', function (): void {
            $webhook = Webhook::forceCreate([
                'title' => 'Test Webhook',
                'event_type' => 'purchase.paid',
                'events' => ['purchase.paid'],
                'payload' => ['test' => 'data'],
                'status' => 'failed',
                'retry_count' => 2,
                'created_on' => time(),
                'updated_on' => time(),
                'callback' => 'http://example.com/webhook',
            ]);

            expect($this->manager->shouldRetry($webhook))->toBeTrue();
        });

        it('returns false for failed webhooks with max retries reached', function (): void {
            $webhook = Webhook::forceCreate([
                'title' => 'Test Webhook',
                'event_type' => 'purchase.paid',
                'events' => ['purchase.paid'],
                'payload' => ['test' => 'data'],
                'status' => 'failed',
                'retry_count' => 5,
                'created_on' => time(),
                'updated_on' => time(),
                'callback' => 'http://example.com/webhook',
            ]);

            expect($this->manager->shouldRetry($webhook))->toBeFalse();
        });
    });

    describe('getNextRetryDelay', function (): void {
        it('returns correct delay for first retry', function (): void {
            $webhook = Webhook::forceCreate([
                'title' => 'Test Webhook',
                'event_type' => 'purchase.paid',
                'events' => ['purchase.paid'],
                'payload' => ['test' => 'data'],
                'status' => 'failed',
                'retry_count' => 0,
                'created_on' => time(),
                'updated_on' => time(),
                'callback' => 'http://example.com/webhook',
            ]);

            expect($this->manager->getNextRetryDelay($webhook))->toBe(60);
        });

        it('returns correct delay for second retry', function (): void {
            $webhook = Webhook::forceCreate([
                'title' => 'Test Webhook',
                'event_type' => 'purchase.paid',
                'events' => ['purchase.paid'],
                'payload' => ['test' => 'data'],
                'status' => 'failed',
                'exception' => ['class' => RuntimeException::class, 'message' => 'Old failure'],
                'retry_count' => 1,
                'created_on' => time(),
                'updated_on' => time(),
                'callback' => 'http://example.com/webhook',
            ]);

            expect($this->manager->getNextRetryDelay($webhook))->toBe(300);
        });

        it('returns last delay for attempts beyond schedule', function (): void {
            $webhook = Webhook::forceCreate([
                'title' => 'Test Webhook',
                'event_type' => 'purchase.paid',
                'events' => ['purchase.paid'],
                'payload' => ['test' => 'data'],
                'status' => 'failed',
                'retry_count' => 10,
                'created_on' => time(),
                'updated_on' => time(),
                'callback' => 'http://example.com/webhook',
            ]);

            expect($this->manager->getNextRetryDelay($webhook))->toBe(14400);
        });
    });

    describe('retry', function (): void {
        it('processes retry successfully and marks webhook as processed with an ambient owner in unscoped mode', function (): void {
            config()->set('chip.owner.enabled', false);
            expect(OwnerContext::resolve())->not->toBeNull();

            $this->router->result = WebhookResult::handled('Success');

            $webhook = Webhook::forceCreate([
                'title' => 'Test Webhook',
                'event_type' => 'purchase.paid',
                'events' => ['purchase.paid'],
                'payload' => ['id' => 'purchase-123', 'type' => 'purchase'],
                'status' => 'failed',
                'retry_count' => 1,
                'created_on' => time(),
                'updated_on' => time(),
                'callback' => 'http://example.com/webhook',
            ]);

            expect($webhook->owner_type)->toBeNull()
                ->and($webhook->owner_id)->toBeNull();

            $result = $this->manager->retry($webhook);

            expect($result->isHandled())->toBeTrue();

            $webhook->refresh();
            expect($webhook->retry_count)->toBe(2);
            expect($webhook->status)->toBe('processed');
            expect($webhook->last_error)->toBeNull()
                ->and($webhook->exception)->toBeNull()
                ->and($webhook->processing_time_ms)->not->toBeNull();
        });

        it('handles retry failure and updates last_error', function (): void {
            $this->router->result = WebhookResult::failed('Handler error');

            $webhook = Webhook::forceCreate([
                'title' => 'Test Webhook',
                'event_type' => 'purchase.paid',
                'events' => ['purchase.paid'],
                'payload' => ['id' => 'purchase-123', 'type' => 'purchase'],
                'status' => 'failed',
                'retry_count' => 0,
                'created_on' => time(),
                'updated_on' => time(),
                'callback' => 'http://example.com/webhook',
            ]);

            $result = $this->manager->retry($webhook);

            expect($result->isFailed())->toBeTrue();

            $webhook->refresh();
            expect($webhook->last_error)->toBe('Handler error')
                ->and($webhook->exception['message'])->toBe('Handler error')
                ->and($webhook->processing_time_ms)->not->toBeNull();
            expect($webhook->status)->toBe('failed');
        });

    });

    it('does not dispatch the same failed delivery twice before the backoff elapses', function (): void {
        $webhook = Webhook::forceCreate([
            'title' => 'Retry test',
            'event_type' => 'purchase.paid',
            'events' => ['purchase.paid'],
            'payload' => ['id' => 'retry-once'],
            'status' => 'failed',
            'retry_count' => 0,
            'created_on' => time(),
            'updated_on' => time(),
            'callback' => 'https://example.com/webhook',
        ]);

        $this->router->result = WebhookResult::failed('Retry later');
        expect($this->manager->retry($webhook)->isFailed())->toBeTrue();
        expect($this->manager->retry($webhook)->isSkipped())->toBeTrue();
        expect($webhook->refresh()->retry_count)->toBe(1);
    });

    describe('withBackoffSchedule', function (): void {
        it('allows setting custom backoff schedule', function (): void {
            $customSchedule = [
                1 => 30,
                2 => 120,
                3 => 600,
            ];

            $result = $this->manager->withBackoffSchedule($customSchedule);

            expect($result)->not->toBe($this->manager);

            $webhook = Webhook::forceCreate([
                'title' => 'Test Webhook',
                'event_type' => 'purchase.paid',
                'events' => ['purchase.paid'],
                'payload' => ['test' => 'data'],
                'status' => 'failed',
                'retry_count' => 0,
                'created_on' => time(),
                'updated_on' => time(),
                'callback' => 'http://example.com/webhook',
            ]);

            expect($result->getNextRetryDelay($webhook))->toBe(30)
                ->and($this->manager->getNextRetryDelay($webhook))->toBe(60)
                ->and(fn () => $this->manager->withBackoffSchedule([]))->toThrow(InvalidArgumentException::class)
                ->and(fn () => $this->manager->withBackoffSchedule([2 => 60]))->toThrow(InvalidArgumentException::class)
                ->and(fn () => $this->manager->withBackoffSchedule([1 => -1]))->toThrow(InvalidArgumentException::class);
        });
    });

    describe('getRetryableWebhooks', function (): void {
        it('returns only failed webhooks whose retry delay has elapsed', function (): void {
            $now = CarbonImmutable::parse('2026-04-22 12:00:00');
            CarbonImmutable::setTestNow($now);

            $manager = $this->manager->withBackoffSchedule([
                1 => 60,
            ]);

            $eligibleWebhook = Webhook::forceCreate([
                'title' => 'Eligible webhook',
                'event_type' => 'purchase.paid',
                'events' => ['purchase.paid'],
                'payload' => ['id' => 'purchase-eligible', 'type' => 'purchase'],
                'status' => 'failed',
                'retry_count' => 0,
                'last_retry_at' => $now->subSeconds(61),
                'created_on' => $now->subMinutes(5)->timestamp,
                'updated_on' => $now->subSeconds(61)->timestamp,
                'callback' => 'http://example.com/webhook',
            ]);

            Webhook::forceCreate([
                'title' => 'Too recent webhook',
                'event_type' => 'purchase.paid',
                'events' => ['purchase.paid'],
                'payload' => ['id' => 'purchase-recent', 'type' => 'purchase'],
                'status' => 'failed',
                'retry_count' => 0,
                'last_retry_at' => $now->subSeconds(30),
                'created_on' => $now->subMinutes(5)->timestamp,
                'updated_on' => $now->subSeconds(30)->timestamp,
                'callback' => 'http://example.com/webhook',
            ]);

            Webhook::forceCreate([
                'title' => 'Processed webhook',
                'event_type' => 'purchase.paid',
                'events' => ['purchase.paid'],
                'payload' => ['id' => 'purchase-processed', 'type' => 'purchase'],
                'status' => 'processed',
                'retry_count' => 0,
                'last_retry_at' => $now->subSeconds(120),
                'created_on' => $now->subMinutes(5)->timestamp,
                'updated_on' => $now->subSeconds(120)->timestamp,
                'callback' => 'http://example.com/webhook',
            ]);

            $retryable = $manager->getRetryableWebhooks();

            expect($retryable->pluck('id')->all())->toBe([$eligibleWebhook->id]);
        });

        it('reclaims a stale processing claim left by a dead retry worker', function (): void {
            $now = CarbonImmutable::now();

            $stale = Webhook::forceCreate([
                'title' => 'Stale processing webhook',
                'event_type' => 'purchase.paid',
                'events' => ['purchase.paid'],
                'payload' => ['id' => 'purchase-stale-processing', 'type' => 'purchase'],
                'status' => 'processing',
                'retry_count' => 0,
                'created_on' => $now->subHour()->timestamp,
                'updated_on' => $now->subHour()->timestamp,
                'callback' => 'http://example.com/webhook',
            ]);

            DB::table($stale->getTable())
                ->where('id', $stale->getKey())
                ->update(['updated_at' => $now->subMinutes(31)]);

            $fresh = Webhook::forceCreate([
                'title' => 'Fresh processing webhook',
                'event_type' => 'purchase.paid',
                'events' => ['purchase.paid'],
                'payload' => ['id' => 'purchase-fresh-processing', 'type' => 'purchase'],
                'status' => 'processing',
                'retry_count' => 0,
                'created_on' => $now->timestamp,
                'updated_on' => $now->timestamp,
                'callback' => 'http://example.com/webhook',
            ]);

            $retryable = $this->manager->getRetryableWebhooks();

            expect($this->manager->shouldRetry($stale->refresh()))->toBeTrue()
                ->and($this->manager->shouldRetry($fresh->refresh()))->toBeFalse()
                ->and($retryable->pluck('id')->all())->toContain($stale->id)
                ->and($retryable->pluck('id')->all())->not->toContain($fresh->id);
        });
    });
});
