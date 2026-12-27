<?php

declare(strict_types=1);

use AIArmada\Jnt\Contracts\CarrierTransportFactory;
use AIArmada\Jnt\Data\AddressData;
use AIArmada\Jnt\Data\ItemData;
use AIArmada\Jnt\Data\PackageInfoData;
use AIArmada\Jnt\Data\TrackingData;
use AIArmada\Jnt\Data\TrackingDetailData;
use AIArmada\Jnt\Data\TrackingStatus;
use AIArmada\Jnt\Enums\CancellationReason;
use AIArmada\Jnt\Events\JntOrderStatusChanged;
use AIArmada\Jnt\Events\OrderCancelledEvent;
use AIArmada\Jnt\Events\OrderCreatedEvent;
use AIArmada\Jnt\Events\TrackingUpdatedEvent;
use AIArmada\Jnt\Events\WaybillPrintedEvent;
use AIArmada\Jnt\Features\Orders\Api\DashboardStats;
use AIArmada\Jnt\Features\Orders\Models\JntOrder;
use AIArmada\Jnt\Features\Tracking\EntryPoints\Jobs\ProcessJntWebhook;
use AIArmada\Jnt\Features\Tracking\EntryPoints\Webhooks\JntSpatieSignatureValidator;
use AIArmada\Jnt\Features\Tracking\Models\JntWebhookLog;
use AIArmada\Jnt\Features\Tracking\Support\JntStatusMapper;
use AIArmada\Jnt\Features\Tracking\Support\WebhookService;
use AIArmada\Jnt\Services\JntExpressService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Spatie\WebhookClient\Models\WebhookCall;
use Spatie\WebhookClient\WebhookConfig;

beforeEach(function (): void {
    config()->set('jnt.owner.enabled', false);
    config()->set('jnt.webhooks.enabled', true);
});

afterEach(function (): void {
    app()['env'] = 'testing';

    Mockery::close();
});

function jntAuditService(): JntExpressService
{
    return new JntExpressService(
        transportFactory: app(CarrierTransportFactory::class),
        customerCode: 'TEST123',
        password: 'password',
        config: [
            'environment' => 'testing',
            'base_urls' => ['testing' => 'https://demo.api.test'],
            'api_account' => '640826271705595946',
            'private_key' => '8e88c8477d4e4939859c560192fcafbc',
            'http' => [
                'retry_times' => 0,
                'timeout' => 30,
                'connect_timeout' => 10,
            ],
            'tracking' => [
                'polling_debounce_minutes' => 0,
            ],
        ],
    );
}

function jntAuditAddress(string $name): AddressData
{
    return new AddressData(
        name: $name,
        phone: '0123456789',
        address: '1 Audit Street',
        postCode: '50000',
        countryCode: 'MYS',
        state: 'Selangor',
        city: 'Shah Alam',
    );
}

function jntAuditItems(): array
{
    return [
        new ItemData(
            name: 'Audit Widget',
            quantity: 2,
            weight: 200,
            priceMinor: 5000,
        ),
    ];
}

function jntAuditPackage(): PackageInfoData
{
    return new PackageInfoData(
        quantity: 1,
        weight: 1.5,
        valueMinor: 10000,
        goodsType: 'ITN8',
    );
}

function jntAuditWebhookConfig(string $secret): WebhookConfig
{
    return new WebhookConfig([
        'name' => 'jnt.webhooks.status',
        'signing_secret' => $secret,
        'signature_header_name' => 'digest',
        'signature_validator' => JntSpatieSignatureValidator::class,
        'webhook_profile' => 'AIArmada\Jnt\Features\Tracking\EntryPoints\Webhooks\JntWebhookProfile',
        'webhook_response' => 'AIArmada\Jnt\Features\Tracking\EntryPoints\Webhooks\JntWebhookResponse',
        'webhook_model' => WebhookCall::class,
        'store_headers' => ['digest'],
        'process_webhook_job' => ProcessJntWebhook::class,
    ]);
}

it('sends credentials and DTO payload fields for batch order creation', function (): void {
    Http::fake([
        '*/api/order/addOrder' => Http::response([
            'code' => '1',
            'msg' => 'success',
            'data' => ['txlogisticId' => 'ORDER-BATCH-1', 'billCode' => 'TN-BATCH-1'],
        ]),
    ]);

    $result = jntAuditService()->batchCreateOrders([
        [
            'orderId' => 'ORDER-BATCH-1',
            'sender' => jntAuditAddress('Sender'),
            'receiver' => jntAuditAddress('Receiver'),
            'items' => jntAuditItems(),
            'packageInfo' => jntAuditPackage(),
        ],
    ]);

    expect($result['successful'])->toHaveCount(1)
        ->and($result['failed'])->toHaveCount(0);

    Http::assertSent(function ($request): bool {
        $biz = json_decode((string) $request['bizContent'], true, 512, JSON_THROW_ON_ERROR);

        return ($biz['customerCode'] ?? null) === 'TEST123'
            && ($biz['password'] ?? null) === 'password'
            && ($biz['actionType'] ?? null) === 'add'
            && ($biz['serviceType'] ?? null) === '1'
            && ($biz['payType'] ?? null) === 'PP_PM'
            && ($biz['expressType'] ?? null) === 'EZ'
            && ($biz['txlogisticId'] ?? null) === 'ORDER-BATCH-1'
            && ($biz['sender']['prov'] ?? null) === 'Selangor'
            && ($biz['receiver']['prov'] ?? null) === 'Selangor'
            && ($biz['items'][0]['itemName'] ?? null) === 'Audit Widget'
            && ($biz['items'][0]['number'] ?? null) === '2'
            && ($biz['items'][0]['itemValue'] ?? null) === '50.00'
            && ($biz['packageInfo']['packageQuantity'] ?? null) === '1'
            && ($biz['packageInfo']['packageValue'] ?? null) === '100.00';
    });
});

it('dispatches order and waybill events after successful carrier responses', function (): void {
    Event::fake([OrderCreatedEvent::class, OrderCancelledEvent::class, WaybillPrintedEvent::class]);

    Http::fake([
        '*/api/order/addOrder' => Http::response([
            'code' => '1',
            'msg' => 'success',
            'data' => ['txlogisticId' => 'ORDER-EVT-1', 'billCode' => 'TN-EVT-1'],
        ]),
        '*/api/order/cancelOrder' => Http::response([
            'code' => '1',
            'msg' => 'success',
            'data' => ['status' => 'cancelled'],
        ]),
        '*/api/order/printOrder' => Http::response([
            'code' => '1',
            'msg' => 'success',
            'data' => [
                'txlogisticId' => 'ORDER-EVT-1',
                'billCode' => 'TN-EVT-1',
                'base64EncodeContent' => base64_encode('%PDF-1.7 audit'),
            ],
        ]),
    ]);

    $service = jntAuditService();

    $service->createOrder(
        jntAuditAddress('Sender'),
        jntAuditAddress('Receiver'),
        jntAuditItems(),
        jntAuditPackage(),
        'ORDER-EVT-1',
    );

    $service->cancelOrder('ORDER-EVT-1', CancellationReason::OUT_OF_STOCK, 'TN-EVT-1');

    $service->printOrder('ORDER-EVT-1', 'TN-EVT-1');

    Event::assertDispatched(OrderCreatedEvent::class, fn (OrderCreatedEvent $event): bool => $event->getOrderId() === 'ORDER-EVT-1'
        && $event->getTrackingNumber() === 'TN-EVT-1');

    Event::assertDispatched(OrderCancelledEvent::class, fn (OrderCancelledEvent $event): bool => $event->getOrderId() === 'ORDER-EVT-1'
        && $event->getReason() === CancellationReason::OUT_OF_STOCK
        && $event->getTrackingNumber() === 'TN-EVT-1');

    Event::assertDispatched(WaybillPrintedEvent::class, fn (WaybillPrintedEvent $event): bool => $event->getOrderId() === 'ORDER-EVT-1'
        && $event->getTrackingNumber() === 'TN-EVT-1'
        && $event->hasBase64Content());
});

it('maps real J&T scan codes in tracking predicates and return descriptions', function (): void {
    $detail = static fn (string $code, string $description, string $scanType): TrackingDetailData => new TrackingDetailData(
        scanTime: '2024-01-16 12:00:00',
        description: $description,
        scanTypeCode: $code,
        scanTypeName: $description,
        scanType: $scanType,
    );

    $delivered = $detail('100', 'Parcel signed', 'POD');
    $inTransit = $detail('20', 'Outbound scan', 'dispatch');
    $collected = $detail('10', 'Parcel pickup', 'PICKUP');
    $problem = $detail('110', 'Problematic scan', 'problem');
    $returned = $detail('173', 'Return Sign', 'return');

    expect($delivered->isDelivered())->toBeTrue()
        ->and(TrackingData::make('TN-1', [$delivered])->isDelivered())->toBeTrue()
        ->and(new TrackingUpdatedEvent(TrackingData::make('TN-1', [$delivered]))->isDelivered())->toBeTrue()
        ->and($inTransit->isInTransit())->toBeTrue()
        ->and(new TrackingUpdatedEvent(TrackingData::make('TN-2', [$inTransit]))->isInTransit())->toBeTrue()
        ->and(new TrackingUpdatedEvent(TrackingData::make('TN-3', [$collected]))->isCollected())->toBeTrue()
        ->and(new TrackingUpdatedEvent(TrackingData::make('TN-4', [$problem]))->hasProblems())->toBeTrue()
        ->and(new TrackingUpdatedEvent(TrackingData::make('TN-5', [$returned]))->hasProblems())->toBeTrue();

    $mapper = app(JntStatusMapper::class);

    expect($mapper->fromString('Return Sign'))->toBe(TrackingStatus::Returned)
        ->and($mapper->fromString('Return Signed'))->toBe(TrackingStatus::Returned)
        ->and($mapper->fromString('Return Scan'))->toBe(TrackingStatus::ReturnInitiated);
});

it('rejects disabled signature verification outside local and testing environments', function (): void {
    config()->set('jnt.webhooks.verify_signature', false);
    config()->set('jnt.private_key', 'secret');

    $request = Request::create('/webhooks/jnt/status', 'POST', ['bizContent' => '{"billCode":"JNT1"}']);
    $request->headers->set('digest', 'ignored');
    $config = jntAuditWebhookConfig('secret');
    $validator = new JntSpatieSignatureValidator;

    app()['env'] = 'testing';
    expect($validator->isValid($request, $config))->toBeTrue();

    app()['env'] = 'local';
    expect($validator->isValid($request, $config))->toBeTrue();

    foreach (['staging', 'uat', 'production'] as $environment) {
        app()['env'] = $environment;

        expect($validator->isValid($request, $config))->toBeFalse();
    }
});

it('adds webhook columns when webhooks are disabled and remains idempotent', function (): void {
    config()->set('jnt.webhooks.enabled', false);

    Schema::table('webhook_calls', function (Blueprint $table): void {
        $table->dropColumn([
            'order_id',
            'tracking_number',
            'order_reference',
            'digest',
            'processing_status',
            'processing_error',
        ]);
    });

    $migration = require dirname(__DIR__, 4) . '/packages/jnt/database/migrations/2001_04_01_000005_add_jnt_webhook_columns_to_webhook_calls_table.php';
    $migration->up();

    expect(Schema::hasColumn('webhook_calls', 'order_id'))->toBeTrue()
        ->and(Schema::hasColumn('webhook_calls', 'tracking_number'))->toBeTrue()
        ->and(Schema::hasColumn('webhook_calls', 'processing_status'))->toBeTrue()
        ->and(Schema::hasIndex('webhook_calls', 'jnt_webhook_calls_pending_idx'))->toBeTrue();

    $migration->up();

    expect(Schema::hasColumn('webhook_calls', 'order_id'))->toBeTrue()
        ->and(Schema::hasIndex('webhook_calls', 'jnt_webhook_calls_pending_idx'))->toBeTrue();
});

it('excludes cancelled and returned orders from in-transit stats', function (): void {
    JntOrder::query()->create([
        'order_id' => 'STATS-IN-TRANSIT',
        'tracking_number' => 'TN-STATS-1',
        'customer_code' => 'CUST',
        'status' => 'in_transit',
    ]);

    JntOrder::query()->create([
        'order_id' => 'STATS-CANCELLED',
        'tracking_number' => 'TN-STATS-2',
        'customer_code' => 'CUST',
        'status' => 'cancelled',
        'cancelled_at' => now(),
    ]);

    JntOrder::query()->create([
        'order_id' => 'STATS-RETURNED',
        'tracking_number' => 'TN-STATS-3',
        'customer_code' => 'CUST',
        'status' => 'returned',
        'returned_at' => now(),
    ]);

    JntOrder::query()->create([
        'order_id' => 'STATS-STATUS-ONLY-CANCELLED',
        'tracking_number' => 'TN-STATS-4',
        'customer_code' => 'CUST',
        'status' => 'cancelled',
    ]);

    $stats = app(DashboardStats::class)->calculateOrderStats();

    expect($stats['total'])->toBe(4)
        ->and($stats['in_transit'])->toBe(1);
});

it('does not evaluate the webhook route when a test URL option is provided', function (): void {
    Http::fake(['*' => Http::response('OK', 200)]);

    $webhookService = Mockery::mock(WebhookService::class);
    $webhookService->shouldReceive('generateSignature')->andReturn('dummy_signature');
    $this->instance(WebhookService::class, $webhookService);

    $router = app('router');
    $originalRoutes = $router->getRoutes();

    $router->setRoutes(new RouteCollection);

    try {
        config(['jnt.webhooks.enabled' => false, 'jnt.webhook.url' => null]);

        $this->artisan('jnt:webhook:test', ['--url' => 'http://test.com/webhook'])
            ->expectsOutputToContain('Status: 200')
            ->assertExitCode(0);

        $this->artisan('jnt:webhook:test')
            ->expectsOutputToContain('No J&T webhook URL is configured.')
            ->assertExitCode(1);
    } finally {
        $router->setRoutes($originalRoutes);
    }
});

it('dispatches JntOrderStatusChanged when a webhook persists a status change', function (): void {
    Event::fake([JntOrderStatusChanged::class, TrackingUpdatedEvent::class]);

    $shipment = JntOrder::query()->create([
        'order_id' => 'ORDER-WEBHOOK-EVENT-1',
        'tracking_number' => 'JNTWEBHOOKEVENT1',
        'customer_code' => 'CUST',
        'status' => 'pending',
    ]);

    $call = WebhookCall::query()->create([
        'name' => JntWebhookLog::WEBHOOK_NAME,
        'url' => '/webhooks/jnt/status',
        'payload' => [
            'bizContent' => json_encode([
                'billCode' => 'JNTWEBHOOKEVENT1',
                'txlogisticId' => 'ORDER-WEBHOOK-EVENT-1',
                'details' => [[
                    'scanTime' => '2024-01-16 12:34:56',
                    'desc' => 'Parcel signed by recipient',
                    'scanTypeCode' => '602',
                    'scanTypeName' => 'Delivered',
                    'scanType' => 'POD',
                ]],
            ], JSON_THROW_ON_ERROR),
        ],
    ]);

    (new ProcessJntWebhook($call))->handle();

    expect($shipment->refresh()->last_status_code)->toBe('602');

    DB::commit();

    Event::assertDispatched(JntOrderStatusChanged::class, function (JntOrderStatusChanged $event) use ($shipment): bool {
        return $event->orderKey === (string) $shipment->getKey()
            && $event->orderReference === 'ORDER-WEBHOOK-EVENT-1'
            && $event->trackingNumber === 'JNTWEBHOOKEVENT1'
            && $event->currentStatus === TrackingStatus::Delivered
            && $event->previousStatusCode === null;
    });
});
