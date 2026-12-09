<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalSubject;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;
use Carbon\CarbonImmutable;

uses(SignalsTestCase::class);

beforeEach(function (): void {
    app()->bind(ConsentTokenResolver::class, RequestConsentTokenResolver::class);
});

it('durably accepts valid batch members, rejects invalid members, deduplicates and processes without storing credentials', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Batch', 'slug' => 'batch-inbox', 'currency' => 'MYR']);
    $token = app(ManageSignalConsent::class)->grant($property->id, 'subject', ['analytics'], CarbonImmutable::now()->addDay());
    $event = ['event_name' => 'custom.batch', 'idempotency_key' => 'batch-1', 'consent_token' => $token, 'path' => '/pricing?token=secret', 'properties' => ['title' => 'Pricing', 'password' => 'private']];
    $payload = ['write_key' => $property->write_key, 'events' => [$event, ['event_name' => 'custom.invalid'], [...$event, 'idempotency_key' => 'batch-2', 'consent_token' => str_repeat('b', 64)], $event]];

    $this->postJson('/api/signals/collect/browser-batch', $payload)->assertAccepted()
        ->assertJsonPath('receipts.0.status', 'pending')
        ->assertJsonPath('receipts.1.status', 'rejected')
        ->assertJsonPath('receipts.2.code', 'consent_denied')
        ->assertJsonPath('receipts.3.duplicate', true);

    $row = SignalInbox::query()->sole();
    expect($row->payload)->not->toHaveKey('consent_token')
        ->and($row->payload['path'])->toBe('/pricing')
        ->and($row->payload['properties'])->not->toHaveKey('password')
        ->and(SignalEvent::query()->count())->toBe(0);

    $worker = app(ProcessSignalInbox::class);
    expect($worker->run()['processed'])->toBe(1)
        ->and($worker->run()['processed'])->toBe(0)
        ->and(SignalEvent::query()->count())->toBe(1)
        ->and($row->fresh()->payload)->toBeNull()
        ->and($row->fresh()->status)->toBe('processed');

    $this->postJson('/api/signals/collect/browser-batch', ['write_key' => $property->write_key, 'events' => [$event]])->assertAccepted()
        ->assertJsonPath('receipts.0.receipt_id', $row->id)
        ->assertJsonPath('receipts.0.status', 'processed')
        ->assertJsonPath('receipts.0.duplicate', true);
});

it('scrubs deferred telemetry on withdrawal and deletes receipts during subject erasure', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Batch privacy', 'slug' => 'batch-privacy', 'currency' => 'MYR']);
    $consent = app(ManageSignalConsent::class);
    $token = $consent->grant($property->id, 'subject', ['analytics'], CarbonImmutable::now()->addDay());
    $this->postJson('/api/signals/collect/browser-batch', [
        'write_key' => $property->write_key,
        'events' => [['event_name' => 'custom.batch', 'idempotency_key' => 'batch-private', 'consent_token' => $token]],
    ])->assertAccepted()->assertJsonPath('receipts.0.status', 'pending');

    $consent->withdraw($property->id, 'subject');
    expect(SignalInbox::query()->sole()->status)->toBe('discarded')
        ->and(SignalInbox::query()->sole()->payload)->toBeNull()
        ->and(app(ProcessSignalInbox::class)->run()['processed'])->toBe(0);

    app(ManageSignalSubject::class)->delete($property->id, 'subject');
    expect(SignalInbox::query()->count())->toBe(0)
        ->and(SignalEvent::query()->count())->toBe(0);
});


it('requires signatures for server batches and prevents browser financial events', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Signed batch', 'slug' => 'signed-batch', 'currency' => 'MYR']);
    $token = app(ManageSignalConsent::class)->grant($property->id, 'subject', ['analytics'], CarbonImmutable::now()->addDay());
    config()->set('signals.ingestion.trusted.secret', 'test-secret');
    $event = ['event_name' => 'order.paid', 'event_category' => 'conversion', 'idempotency_key' => 'server-1', 'transaction_id' => 'payment-1', 'revenue_minor' => 1200, 'currency' => 'MYR', 'consent_token' => $token];
    $payload = ['write_key' => $property->write_key, 'events' => [$event]];

    $this->postJson('/api/signals/collect/server-batch', $payload)->assertUnauthorized();
    $this->postJson('/api/signals/collect/browser-batch', $payload)->assertAccepted()->assertJsonPath('receipts.0.status', 'rejected');
    $body = json_encode($payload, JSON_THROW_ON_ERROR);
    $timestamp = (string) time();
    $signature = hash_hmac('sha256', $timestamp . '.' . $body, 'test-secret');
    $this->call('POST', '/api/signals/collect/server-batch', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SIGNALS_TIMESTAMP' => $timestamp, 'HTTP_X_SIGNALS_SIGNATURE' => $signature], $body)
        ->assertAccepted()->assertJsonPath('receipts.0.status', 'pending');

    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1)
        ->and(SignalEvent::query()->sole()->revenue_minor)->toBe(1200);
});
