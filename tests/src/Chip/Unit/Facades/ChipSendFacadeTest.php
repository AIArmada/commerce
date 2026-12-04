<?php

declare(strict_types=1);

use AIArmada\Chip\Facades\ChipSend;
use AIArmada\Chip\Services\ChipSendService;

it('resolves the configured send service through the facade', function (): void {
    config()->set('chip.send.api_key', 'test-key');
    config()->set('chip.send.api_secret', 'test-secret');
    config()->set('chip.send.environment', 'sandbox');

    expect(ChipSend::getFacadeRoot())->toBe(app(ChipSendService::class));
});
