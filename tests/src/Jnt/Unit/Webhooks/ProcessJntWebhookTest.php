<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Jnt\Data\TrackingData;
use AIArmada\Jnt\Data\TrackingStatus;
use AIArmada\Jnt\Events\TrackingUpdatedEvent;
use AIArmada\Jnt\Features\Orders\Models\JntOrder;
use AIArmada\Jnt\Features\Tracking\Actions\ProcessTrackingWebhook;
use AIArmada\Jnt\Features\Tracking\EntryPoints\Jobs\ProcessJntWebhook;
use AIArmada\Jnt\Features\Tracking\Models\JntTrackingEvent;
use AIArmada\Jnt\Features\Tracking\Models\JntWebhookLog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Spatie\WebhookClient\Models\WebhookCall;

describe('ProcessJntWebhook', function (): void {
    it('uses queued retries and backoff for transient webhook processing', function (): void {
        config([
            'jnt.webhooks.retry_times' => 4,
            'jnt.webhooks.retry_backoff_seconds' => 90,
        ]);

        $webhookCall = Mockery::mock(WebhookCall::class)->makePartial();
        $processor = new ProcessJntWebhook($webhookCall);

        expect($processor->tries)->toBe(4)
            ->and($processor->backoff())->toBe(90);
    });

    it('extracts event type from latest detail scanType when bizContent is present', function (): void {
        $webhookCall = Mockery::mock(WebhookCall::class)->makePartial();

        $processor = new ProcessJntWebhook($webhookCall);

        $reflection = new ReflectionClass($processor);
        $method = $reflection->getMethod('extractEventType');

        $payload = [
            'bizContent' => json_encode([
                'billCode' => 'JNTMY123',
                'details' => [
                    ['scanType' => 'PICKUP'],
                ],
            ]),
        ];

        expect($method->invoke($processor, $payload))->toBe('PICKUP');

        expect($method->invoke($processor, ['scantype' => 'PICKUP']))->toBe('PICKUP');
        expect($method->invoke($processor, ['event' => 'tracking.update']))->toBe('tracking.update');
        expect($method->invoke($processor, ['type' => 'DELIVERY']))->toBe('tracking.update');
        expect($method->invoke($processor, []))->toBe('tracking.update');
    });

    it('memoizes bizContent by raw bytes without bypassing the size limit', function (): void {
        $processor = new ProcessJntWebhook(Mockery::mock(WebhookCall::class)->makePartial());
        $method = new ReflectionMethod($processor, 'decodeBizContent');
        $first = ['billCode' => 'JNT-FIRST'];
        $second = ['billCode' => 'JNT-SECOND'];
        $firstPayload = ['bizContent' => json_encode($first, JSON_THROW_ON_ERROR)];
        $secondPayload = ['bizContent' => json_encode($second, JSON_THROW_ON_ERROR)];

        expect($method->invoke($processor, $firstPayload))->toBe($first)
            ->and($method->invoke($processor, $firstPayload))->toBe($first)
            ->and($method->invoke($processor, $secondPayload))->toBe($second)
            ->and($method->invoke($processor, ['bizContent' => '{']))->toBeNull()
            ->and($method->invoke($processor, ['bizContent' => '{']))->toBeNull()
            ->and($method->invoke($processor, $firstPayload))->toBe($first);

        config(['jnt.webhooks.max_biz_content_bytes' => 1]);

        expect($method->invoke($processor, $firstPayload))->toBeNull();
    });

    it('maps scan types to tracking statuses', function (): void {
        $webhookCall = Mockery::mock(WebhookCall::class)->makePartial();

        $processor = new ProcessTrackingWebhook($webhookCall);

        $reflection = new ReflectionClass($processor);
        $method = $reflection->getMethod('mapToStatus');

        expect($method->invoke($processor, 'PICKUP', []))->toBe(TrackingStatus::PickedUp);
        expect($method->invoke($processor, 'COLLECTED', []))->toBe(TrackingStatus::PickedUp);
        expect($method->invoke($processor, 'IN_TRANSIT', []))->toBe(TrackingStatus::InTransit);
        expect($method->invoke($processor, 'TRANSIT', []))->toBe(TrackingStatus::InTransit);
        expect($method->invoke($processor, 'ARRIVED', []))->toBe(TrackingStatus::InTransit);
        expect($method->invoke($processor, 'DEPARTED', []))->toBe(TrackingStatus::InTransit);
        expect($method->invoke($processor, 'OUT_FOR_DELIVERY', []))->toBe(TrackingStatus::OutForDelivery);
        expect($method->invoke($processor, 'DELIVERING', []))->toBe(TrackingStatus::OutForDelivery);
        expect($method->invoke($processor, 'DELIVERED', []))->toBe(TrackingStatus::Delivered);
        expect($method->invoke($processor, 'POD', []))->toBe(TrackingStatus::Delivered);
        expect($method->invoke($processor, 'FAILED', []))->toBe(TrackingStatus::Exception);
        expect($method->invoke($processor, 'UNDELIVERED', []))->toBe(TrackingStatus::Exception);
        expect($method->invoke($processor, 'RETURNED', []))->toBe(TrackingStatus::Returned);
        expect($method->invoke($processor, 'RTS', []))->toBe(TrackingStatus::Returned);
        expect($method->invoke($processor, 'UNKNOWN', []))->toBeNull();
    });

    it('dispatches the canonical typed tracking event when shipment is not found', function (): void {
        Event::fake();
        config(['jnt.logging.channel' => 'stack']);

        $webhookCall = Mockery::mock(WebhookCall::class)->makePartial();
        $webhookCall->payload = [
            'bizContent' => json_encode([
                'billCode' => 'UNKNOWN123',
                'details' => [],
            ]),
        ];

        $processor = new ProcessJntWebhook($webhookCall);

        $reflection = new ReflectionClass($processor);
        $method = $reflection->getMethod('processEvent');

        $method->invoke($processor, 'TRANSIT', $webhookCall->payload);

        Event::assertDispatched(TrackingUpdatedEvent::class, function (TrackingUpdatedEvent $event): bool {
            return $event->tracking instanceof TrackingData
                && $event->getTrackingNumber() === 'UNKNOWN123';
        });
    });

    it('syncs canonical order fields and tracking events from webhook details', function (): void {
        config()->set('jnt.owner.enabled', true);
        config()->set('jnt.owner.include_global', false);
        config()->set('jnt.owner.auto_assign_on_create', true);

        $owner = User::query()->create([
            'name' => 'Webhook Owner',
            'email' => 'webhook-owner@example.test',
            'password' => 'secret',
        ]);

        $shipment = OwnerContext::withOwner($owner, fn () => JntOrder::query()->create([
            'order_id' => 'ORDER-WEBHOOK-1',
            'tracking_number' => 'JNTMY123456',
            'customer_code' => 'CUST',
            'status' => 'pending',
        ]));

        $webhookCall = Mockery::mock(WebhookCall::class)->makePartial();
        $webhookCall->id = 999;

        $processor = new ProcessJntWebhook($webhookCall);
        $reflection = new ReflectionClass($processor);
        $method = $reflection->getMethod('processEvent');

        $payload = [
            'bizContent' => json_encode([
                'billCode' => 'JNTMY123456',
                'txlogisticId' => 'ORDER-WEBHOOK-1',
                'details' => [
                    [
                        'scanTime' => '2024-01-15 09:00:00',
                        'desc' => 'Package collected',
                        'scanTypeCode' => '301',
                        'scanTypeName' => 'Collection',
                        'scanType' => 'PICKUP',
                        'scanNetworkName' => 'KL Hub',
                    ],
                    [
                        'scanTime' => '2024-01-16 12:34:56',
                        'desc' => 'Parcel signed by recipient',
                        'scanTypeCode' => '602',
                        'scanTypeName' => 'Delivered',
                        'scanType' => 'POD',
                        'scanNetworkName' => 'Penang Branch',
                    ],
                ],
            ]),
        ];

        $method->invoke($processor, 'POD', $payload);

        $shipment->refresh();

        expect($shipment->status)->toBe(TrackingStatus::Delivered->value)
            ->and($shipment->last_status_code)->toBe('602')
            ->and($shipment->last_status)->toBe('Parcel signed by recipient')
            ->and($shipment->delivered_at?->format('Y-m-d H:i:s'))->toBe('2024-01-16 12:34:56')
            ->and($shipment->last_tracked_at)->not()->toBeNull();

        $events = JntTrackingEvent::query()
            ->withoutOwnerScope()
            ->where('order_id', $shipment->id)
            ->orderBy('scan_time')
            ->get();

        expect($events)->toHaveCount(2)
            ->and($events->pluck('scan_type_code')->all())->toBe(['301', '602'])
            ->and($events->pluck('owner_id')->unique()->all())->toBe([(string) $owner->getKey()])
            ->and($events->every(static fn (JntTrackingEvent $event): bool => Str::isUuid($event->id, 7)))->toBeTrue();
    });

    it('rejects a mismatched order reference without updating the shipment', function (): void {
        config(['jnt.owner.enabled' => false]);

        $shipment = JntOrder::query()->create([
            'order_id' => 'ORDER-REFERENCE-CHECK',
            'tracking_number' => 'JNTREFCHECK001',
            'customer_code' => 'CUST',
            'status' => 'pending',
        ]);

        Event::fake([TrackingUpdatedEvent::class]);

        $webhookCall = Mockery::mock(WebhookCall::class)->makePartial();
        $processor = new ProcessJntWebhook($webhookCall);
        $method = new ReflectionMethod($processor, 'processEvent');

        $method->invoke($processor, 'POD', [
            'bizContent' => json_encode([
                'billCode' => 'JNTREFCHECK001',
                'txlogisticId' => 'OTHER-ORDER',
                'details' => [
                    ['scanTime' => '2024-01-16 12:34:56', 'scanTypeCode' => '602', 'desc' => 'Delivered'],
                ],
            ]),
        ]);

        expect($shipment->refresh()->status)->toBe('pending')
            ->and(JntTrackingEvent::query()->where('order_id', $shipment->id)->count())->toBe(0);

        Event::assertNotDispatched(TrackingUpdatedEvent::class);
    });

    it('derives a deterministic event id from bizContent payloads', function (): void {
        $webhookCall = Mockery::mock(WebhookCall::class)->makePartial();

        $processor = new ProcessJntWebhook($webhookCall);

        $reflection = new ReflectionClass($processor);
        $method = $reflection->getMethod('extractEventId');

        $payload = [
            'bizContent' => json_encode([
                'billCode' => 'JNTMY123456',
                'details' => [
                    [
                        'scanTime' => '2024-01-16 12:34:56',
                        'scanTypeCode' => '602',
                        'scanTypeName' => 'Delivered',
                        'scanType' => 'POD',
                        'desc' => 'Parcel signed by recipient',
                    ],
                ],
            ]),
        ];

        $eventId = $method->invoke($processor, $payload);

        expect($eventId)
            ->toBeString()
            ->toStartWith('jnt:')
            ->and(Str::length($eventId))->toBeGreaterThan(10)
            ->and($method->invoke($processor, $payload))->toBe($eventId);
    });

    it('enforces unique tracking event hashes for webhook idempotency', function (): void {
        config()->set('jnt.owner.enabled', true);
        config()->set('jnt.owner.include_global', false);
        config()->set('jnt.owner.auto_assign_on_create', true);

        $owner = User::query()->create([
            'name' => 'Idempotency Owner',
            'email' => 'idempotency-owner@example.test',
            'password' => 'secret',
        ]);

        $shipment = OwnerContext::withOwner($owner, fn () => JntOrder::query()->create([
            'order_id' => 'ORDER-UNIQUE-1',
            'tracking_number' => 'JNTMYUNIQUE001',
            'customer_code' => 'CUST',
            'status' => 'pending',
        ]));

        $attributes = [
            'event_hash' => hash('sha256', 'ORDER-UNIQUE-1:602:2024-02-01 10:00:00'),
            'order_id' => $shipment->id,
            'tracking_number' => $shipment->tracking_number,
            'order_reference' => $shipment->order_id,
            'scan_type_code' => '602',
            'scan_type_name' => 'Delivered',
            'scan_type' => 'POD',
            'scan_time' => '2024-02-01 10:00:00',
            'description' => 'Delivered',
            'payload' => ['scanTypeCode' => '602'],
            'owner_type' => $shipment->owner_type,
            'owner_id' => $shipment->owner_id,
        ];

        OwnerContext::withOwner($owner, function () use ($attributes): void {
            JntTrackingEvent::query()->create($attributes);
        });

        expect(fn () => OwnerContext::withOwner($owner, function () use ($attributes): void {
            JntTrackingEvent::query()->create($attributes);
        }))->toThrow(QueryException::class);
    });
});

it('persists sparse webhook details and marks the webhook processed', function (): void {
    config()->set('jnt.owner.enabled', false);

    Event::fake([TrackingUpdatedEvent::class]);

    $order = JntOrder::query()->create([
        'order_id' => 'ORDER-SPARSE-1',
        'tracking_number' => 'JNTSPARSE001',
        'customer_code' => 'CUST',
        'status' => 'pending',
    ]);

    $payload = [
        'bizContent' => json_encode([
            'billCode' => 'JNTSPARSE001',
            'details' => [
                [
                    'scanTime' => '2024-01-16 12:34:56',
                    'scanTypeCode' => '100',
                    'problemType' => '',
                ],
            ],
        ], JSON_THROW_ON_ERROR),
    ];
    $call = WebhookCall::query()->create([
        'name' => JntWebhookLog::WEBHOOK_NAME,
        'url' => '/webhooks/jnt/status',
        'payload' => $payload,
    ]);

    (new ProcessJntWebhook($call))->handle();

    $log = JntWebhookLog::query()->findOrFail($call->getKey());
    $order->refresh();
    $log->refresh();

    expect($order->status)->toBe(TrackingStatus::Delivered->value)
        ->and($order->delivered_at?->format('Y-m-d H:i:s'))->toBe('2024-01-16 12:34:56')
        ->and($order->problem_at)->toBeNull()
        ->and($log->processing_status)->toBe(JntWebhookLog::STATUS_PROCESSED)
        ->and($call->fresh()?->status)->toBe('processed')
        ->and($log->processed_at)->not->toBeNull()
        ->and(JntTrackingEvent::query()->where('order_id', $order->id)->count())->toBe(1);

    Event::assertDispatched(TrackingUpdatedEvent::class);
});

it('transitions into exception and resolves blank problem details', function (): void {
    config()->set('jnt.owner.enabled', false);

    $order = JntOrder::query()->create([
        'order_id' => 'ORDER-PROBLEM-1',
        'tracking_number' => 'JNTPROBLEM001',
        'customer_code' => 'CUST',
        'status' => 'pending',
    ]);

    $webhookCall = Mockery::mock(WebhookCall::class)->makePartial();
    $processor = new ProcessJntWebhook($webhookCall);
    $method = new ReflectionMethod($processor, 'processEvent');

    $method->invoke($processor, 'PROBLEM', [
        'bizContent' => json_encode([
            'billCode' => 'JNTPROBLEM001',
            'details' => [[
                'scanTime' => '2024-01-15 09:00:00',
                'desc' => 'Problematic scanning',
                'scanTypeCode' => '110',
                'problemType' => 'DAMAGED',
            ]],
        ]),
    ]);

    $order->refresh();

    expect($order->status)->toBe(TrackingStatus::Exception->value)
        ->and($order->problem_at)->not->toBeNull()
        ->and($order->exception_at)->not->toBeNull();

    $method->invoke($processor, 'POD', [
        'bizContent' => json_encode([
            'billCode' => 'JNTPROBLEM001',
            'details' => [[
                'scanTime' => '2024-01-16 09:00:00',
                'desc' => 'Parcel signed',
                'scanTypeCode' => '602',
                'problemType' => '',
            ]],
        ]),
    ]);

    $order->refresh();

    expect($order->status)->toBe(TrackingStatus::Delivered->value)
        ->and($order->problem_at)->toBeNull()
        ->and($order->resolved_at)->not->toBeNull();
});

it('does not let stale J&T workers overwrite delivery metadata after losing a claim', function (): void {
    config(['jnt.owner.enabled' => false]);
    $call = WebhookCall::query()->create([
        'name' => JntWebhookLog::WEBHOOK_NAME,
        'url' => '/webhooks/jnt/status',
        'payload' => [
            'bizContent' => json_encode([
                'billCode' => 'JNT-ZOMBIE-TRACKING',
                'details' => [],
            ], JSON_THROW_ON_ERROR),
        ],
    ]);

    Event::listen(TrackingUpdatedEvent::class, function () use ($call): void {
        DB::table('webhook_calls')->where('id', $call->getKey())->update([
            'status' => 'superseded',
            'claim_token' => null,
            'processing_status' => JntWebhookLog::STATUS_FAILED,
            'processing_error' => 'Newer worker outcome',
        ]);
    });

    (new ProcessJntWebhook($call))->handle();

    $row = $call->fresh();
    expect($row?->status)->toBe('superseded')
        ->and($row?->getAttribute('processing_status'))->toBe(JntWebhookLog::STATUS_FAILED)
        ->and($row?->getAttribute('processing_error'))->toBe('Newer worker outcome')
        ->and($row?->processed_at)->toBeNull()
        ->and($row?->getAttribute('tracking_number'))->toBeNull();
});

it('rejects unencodable tracking detail payloads in webhooks without persisting false', function (): void {
    config()->set('jnt.owner.enabled', false);

    $order = JntOrder::query()->create([
        'order_id' => 'ORDER-BAD-UTF8-1',
        'tracking_number' => 'JNTBADUTF8001',
        'customer_code' => 'CUST',
        'status' => 'pending',
    ]);

    $webhookCall = Mockery::mock(WebhookCall::class)->makePartial();
    $webhookCall->id = 1001;

    $processor = new ProcessTrackingWebhook($webhookCall);

    expect(fn (): array => $processor->execute('POD', [], [
        'billCode' => 'JNTBADUTF8001',
        'txlogisticId' => 'ORDER-BAD-UTF8-1',
        'details' => [[
            'scanTime' => '2024-01-16 12:34:56',
            'desc' => 'Delivered',
            'scanTypeCode' => '602',
            'scanTypeName' => 'Delivered',
            'scanType' => 'POD',
            'raw' => "\xB1\x31",
        ]],
    ], []))->toThrow(JsonException::class);

    expect(JntTrackingEvent::query()->where('order_id', $order->id)->count())->toBe(0)
        ->and($order->refresh()->status)->toBe('pending');
});
