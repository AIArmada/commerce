<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Features\Webhooks\Api\ReadWebhookCalls;
use AIArmada\CommerceSupport\Features\Webhooks\Api\StoreWebhookCall;
use AIArmada\Jnt\Features\Tracking\Actions\StoreJntWebhookLog;
use Illuminate\Support\Facades\DB;

it('limits stored JNT webhook reads to JNT rows in the shared webhook table', function (): void {
    config(['jnt.owner.enabled' => false]);

    app(StoreWebhookCall::class)->store('other.webhooks.status', [
        'url' => '/webhooks/other/status',
        'payload' => ['provider' => 'other'],
        'processing_status' => StoreJntWebhookLog::STATUS_PENDING,
    ]);

    $jnt = app(StoreJntWebhookLog::class)->handle([
        'url' => '/webhooks/jnt/status',
        'payload' => ['provider' => 'jnt'],
        'processing_status' => StoreJntWebhookLog::STATUS_PENDING,
    ]);

    $reads = app(ReadWebhookCalls::class)->listByProvider(
        provider: StoreJntWebhookLog::WEBHOOK_NAME,
        ownerConfigKey: 'jnt.owner',
        ownerType: null,
        ownerId: null,
        includeGlobal: false,
        status: null,
        eventOrFailedOnly: false,
        since: null,
        orderBy: 'id',
        direction: 'asc',
        limit: 100,
    );

    expect(array_column($reads, 'id'))->toBe([$jnt->id])
        ->and(DB::table('webhook_calls')->where('name', 'other.webhooks.status')->count())->toBe(1);
});
