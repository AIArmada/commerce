<?php

declare(strict_types=1);

use AIArmada\Jnt\Contracts\CarrierTransportFactory;
use AIArmada\Jnt\Features\Tracking\Actions\TrackParcel;
use AIArmada\Jnt\Services\JntExpressService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

function makeJntPollingTestService(): JntExpressService
{
    return new JntExpressService(
        transportFactory: app(CarrierTransportFactory::class),
        customerCode: 'TESTCUST',
        password: 'test-password',
        config: [
            'environment' => 'testing',
            'api_account' => 'test-account',
            'private_key' => 'test-private-key',
            'base_urls' => [
                'testing' => 'https://jtjms-api.jtexpress.my',
                'production' => 'https://jtjms-api.jtexpress.my',
            ],
            'http' => [
                'timeout' => 30,
                'connect_timeout' => 10,
            ],
            'tracking' => [
                'polling_debounce_minutes' => 10,
            ],
            'logging' => [
                'enabled' => false,
            ],
        ],
    );
}

function fakeJntTrackingResponse(string $trackingNumber = 'TRK-POLLING'): array
{
    return [
        'code' => '1',
        'msg' => 'Success',
        'data' => [
            'billCode' => $trackingNumber,
            'txlogisticId' => 'ORDER-POLLING',
            'details' => [],
        ],
    ];
}

it('debounces polling within the configured window and polls again after expiry', function (): void {
    Http::fake([
        '*/api/logistics/trace' => Http::response(fakeJntTrackingResponse()),
    ]);

    $now = CarbonImmutable::parse('2026-09-12 00:00:00');
    CarbonImmutable::setTestNow($now);

    try {
        $action = new TrackParcel(makeJntPollingTestService());

        $first = $action->handle(trackingNumber: 'TRK-POLLING');
        $second = $action->handle(trackingNumber: 'TRK-POLLING');

        expect($first->trackingNumber)->toBe('TRK-POLLING')
            ->and($second->trackingNumber)->toBe($first->trackingNumber);
        Http::assertSentCount(1);

        CarbonImmutable::setTestNow($now->addMinutes(11));
        $action->handle(trackingNumber: 'TRK-POLLING');

        Http::assertSentCount(2);
    } finally {
        CarbonImmutable::setTestNow();
    }
});
