<?php

declare(strict_types=1);

use AIArmada\Chip\Actions\DispatchChipWebhookAction;
use AIArmada\Chip\EntryPoints\Http\Controllers\WebhookController;
use AIArmada\Chip\EntryPoints\Http\Middleware\VerifyWebhookSignature;
use AIArmada\Chip\EntryPoints\Listeners\StoreWebhookData;
use AIArmada\Chip\Events\WebhookReceived;
use AIArmada\Chip\Features\Collect\Models\Purchase;
use AIArmada\Chip\Features\WebhookDelivery\EntryPoints\Jobs\ProcessChipWebhook;
use AIArmada\Chip\Features\WebhookDelivery\Models\Webhook;
use AIArmada\Chip\Testing\WebhookFactory;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Spatie\WebhookClient\Models\WebhookCall;

beforeEach(function (): void {
    config()->set('chip.webhooks.verify_signature', false);
    config()->set('chip.webhooks.store_webhooks', true);
    config()->set('queue.default', 'sync');
    Event::listen(WebhookReceived::class, StoreWebhookData::class);

    if (! Schema::hasTable('webhook_calls')) {
        (require dirname(__DIR__, 4) . '/packages/commerce-support/database/migrations/1970_01_01_000004_create_webhook_calls_table.php.stub')->up();
        (require dirname(__DIR__, 4) . '/packages/chip/database/migrations/2000_07_01_000003_add_chip_webhook_columns_to_webhook_calls_table.php')->up();
    }
});

it('assigns purchase owner from brand_id mapping when owner context is missing', function (): void {
    Route::post('/chip/webhook-test', [WebhookController::class, 'handle'])
        ->withoutMiddleware([VerifyWebhookSignature::class]);

    config()->set('chip.owner.enabled', true);

    $owner = User::query()->create([
        'name' => 'Webhook Owner',
        'email' => 'webhook-owner@example.com',
        'password' => 'secret',
    ]);

    config()->set('chip.owner.webhook_brand_id_map', [
        '01920000-0000-7000-8000-000000003201' => [
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => (string) $owner->getKey(),
        ],
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver(null));

    $payload = WebhookFactory::purchaseCreated([
        'brand_id' => '01920000-0000-7000-8000-000000003201',
    ]);

    $this->postJson('/chip/webhook-test', $payload)
        ->assertStatus(200);

    /** @var Purchase|null $purchase */
    $purchase = Purchase::query()->withoutOwnerScope()->where('id', $payload['id'])->first();

    expect($purchase)->not->toBeNull();
    expect($purchase?->owner_type)->toBe($owner->getMorphClass());
    expect($purchase?->owner_id)->toBe((string) $owner->getKey());
});

it('fails closed when owner scoping is enabled but brand_id has no owner mapping', function (): void {
    Route::post('/chip/webhook-test', [WebhookController::class, 'handle'])
        ->withoutMiddleware([VerifyWebhookSignature::class]);

    config()->set('chip.owner.enabled', true);
    config()->set('chip.owner.webhook_brand_id_map', []);
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver(null));

    $payload = WebhookFactory::purchaseCreated([
        'brand_id' => '01920000-0000-7000-8000-000000003202',
    ]);

    $this->postJson('/chip/webhook-test', $payload)
        ->assertStatus(500);

    expect(Purchase::query()->withoutOwnerScope()->where('id', $payload['id'])->exists())->toBeFalse();
});

it('fails closed when the brand mapping has an empty owner type', function (): void {
    Route::post('/chip/webhook-test', [WebhookController::class, 'handle'])
        ->withoutMiddleware([VerifyWebhookSignature::class]);

    config()->set('chip.owner.enabled', true);

    config()->set('chip.owner.webhook_brand_id_map', [
        '01920000-0000-7000-8000-000000003203' => [
            'owner_type' => '',
            'owner_id' => 'owner-123',
        ],
    ]);
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver(null));

    $payload = WebhookFactory::purchaseCreated([
        'brand_id' => '01920000-0000-7000-8000-000000003203',
    ]);

    $this->postJson('/chip/webhook-test', $payload)
        ->assertStatus(500);

    expect(Purchase::query()->withoutOwnerScope()->where('id', $payload['id'])->exists())->toBeFalse();
});

it('keeps webhook owner columns empty when owner mode is disabled', function (): void {
    Route::post('/chip/webhook-test', [WebhookController::class, 'handle'])
        ->withoutMiddleware([VerifyWebhookSignature::class]);

    config()->set('chip.owner.enabled', false);

    $owner = User::query()->create([
        'name' => 'Disabled Owner Mode',
        'email' => 'disabled-owner-mode@example.com',
        'password' => 'secret',
    ]);

    config()->set('chip.owner.webhook_brand_id_map', [
        '01920000-0000-7000-8000-000000003204' => [
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => (string) $owner->getKey(),
        ],
    ]);
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver(null));

    $payload = WebhookFactory::payoutSuccess([
        'brand_id' => '01920000-0000-7000-8000-000000003204',
    ]);

    $this->postJson('/chip/webhook-test', $payload)
        ->assertStatus(200);

    $webhook = Webhook::query()
        ->withoutOwnerScope()
        ->where('event_type', 'payout.success')
        ->first();

    expect($webhook)->not->toBeNull()
        ->and($webhook?->owner_type)->toBeNull()
        ->and($webhook?->owner_id)->toBeNull();
});

it('stores matching webhook payloads separately for different owners', function (): void {
    Route::post('/chip/webhook-test', [WebhookController::class, 'handle'])
        ->withoutMiddleware([VerifyWebhookSignature::class]);

    config()->set('chip.owner.enabled', true);

    $ownerOne = User::query()->create([
        'name' => 'Webhook Owner One',
        'email' => 'webhook-owner-one@example.com',
        'password' => 'secret',
    ]);

    $ownerTwo = User::query()->create([
        'name' => 'Webhook Owner Two',
        'email' => 'webhook-owner-two@example.com',
        'password' => 'secret',
    ]);

    config()->set('chip.owner.webhook_brand_id_map', [
        '01920000-0000-7000-8000-000000003205' => [
            'owner_type' => $ownerOne->getMorphClass(),
            'owner_id' => (string) $ownerOne->getKey(),
        ],
        '01920000-0000-7000-8000-000000003206' => [
            'owner_type' => $ownerTwo->getMorphClass(),
            'owner_id' => (string) $ownerTwo->getKey(),
        ],
    ]);
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver(null));

    $timestamp = time();

    $payloadOne = WebhookFactory::payoutSuccess([
        'id' => 'payout-shared-id',
        'brand_id' => '01920000-0000-7000-8000-000000003205',
        'created_on' => $timestamp,
        'updated_on' => $timestamp,
    ]);

    $payloadTwo = WebhookFactory::payoutSuccess([
        'id' => 'payout-shared-id',
        'brand_id' => '01920000-0000-7000-8000-000000003206',
        'created_on' => $timestamp,
        'updated_on' => $timestamp,
    ]);

    $this->postJson('/chip/webhook-test', $payloadOne)
        ->assertStatus(200);

    $this->postJson('/chip/webhook-test', $payloadTwo)
        ->assertStatus(200);

    $webhooks = Webhook::query()
        ->withoutOwnerScope()
        ->where('event_type', 'payout.success')
        ->get();

    expect($webhooks)->toHaveCount(2)
        ->and($webhooks->pluck('owner_id')->sort()->values()->all())
        ->toBe(collect([(string) $ownerOne->getKey(), (string) $ownerTwo->getKey()])->sort()->values()->all());
});

it('persists a mismatched queued CHIP owner as an unattributed failure', function (): void {
    config()->set('chip.owner.enabled', true);
    $owner = User::query()->create(['name' => 'Trusted Owner', 'email' => 'trusted-webhook-owner@example.com', 'password' => 'secret']);
    config()->set('chip.owner.webhook_brand_id_map', [
        '01920000-0000-7000-8000-000000003207' => ['owner_type' => $owner->getMorphClass(), 'owner_id' => (string) $owner->getKey()],
    ]);

    $call = WebhookCall::query()->create([
        'name' => Webhook::WEBHOOK_NAME,
        'url' => 'https://example.test/webhook',
        'payload' => [
            'event_type' => 'purchase.paid',
            'id' => 'owner-mismatch',
            'brand_id' => '01920000-0000-7000-8000-000000003207',
            '__owner_type' => $owner->getMorphClass(),
            '__owner_id' => 'forged-owner',
        ],
    ]);

    expect(fn () => (new ProcessChipWebhook($call))->handle())->toThrow(RuntimeException::class, 'Owner metadata does not match');
    $failed = $call->fresh();

    expect($failed?->status)->toBe('failed')
        ->and($failed?->getAttribute('owner_type'))->toBeNull()
        ->and($failed?->getAttribute('owner_id'))->toBeNull()
        ->and($failed?->exception['message'])->toBe('Owner metadata does not match the trusted brand owner.')
        ->and($failed?->getAttribute('last_error'))->toBe('Owner metadata does not match the trusted brand owner.');
});

it('resolves dispatch owner from the brand map when ambient owner context is missing', function (): void {
    config()->set('chip.owner.enabled', true);
    $owner = User::query()->create(['name' => 'Dispatch Brand Owner', 'email' => 'dispatch-brand-owner@example.com', 'password' => 'secret']);
    config()->set('chip.owner.webhook_brand_id_map', [
        '01920000-0000-7000-8000-000000003208' => [
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => (string) $owner->getKey(),
        ],
    ]);
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver(null));

    $seenOwnerId = null;
    Event::listen(WebhookReceived::class, function () use (&$seenOwnerId): void {
        $seenOwnerId = OwnerContext::resolve()?->getKey();
    });

    $payload = WebhookFactory::purchasePendingRefund([
        'brand_id' => '01920000-0000-7000-8000-000000003208',
    ]);

    $result = app(DispatchChipWebhookAction::class)->execute('purchase.pending_refund', $payload);

    expect($result->isHandled())->toBeTrue()
        ->and($seenOwnerId)->toBe($owner->getKey());
});

it('resolves dispatch owner from embedded owner tuple when no brand mapping exists', function (): void {
    config()->set('chip.owner.enabled', true);
    config()->set('chip.owner.webhook_brand_id_map', []);
    $owner = User::query()->create(['name' => 'Dispatch Tuple Owner', 'email' => 'dispatch-tuple-owner@example.com', 'password' => 'secret']);
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver(null));

    $seenOwnerId = null;
    Event::listen(WebhookReceived::class, function () use (&$seenOwnerId): void {
        $seenOwnerId = OwnerContext::resolve()?->getKey();
    });

    $payload = WebhookFactory::purchasePendingRefund([
        '__owner_type' => $owner->getMorphClass(),
        '__owner_id' => (string) $owner->getKey(),
    ]);

    $result = app(DispatchChipWebhookAction::class)->execute('purchase.pending_refund', $payload);

    expect($result->isHandled())->toBeTrue()
        ->and($seenOwnerId)->toBe($owner->getKey());
});
