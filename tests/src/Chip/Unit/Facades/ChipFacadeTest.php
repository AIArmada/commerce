<?php

declare(strict_types=1);

use AIArmada\Chip\Facades\Chip;
use AIArmada\Chip\Services\ChipCollectService;

it('resolves the configured collect service through the facade', function (): void {
    config()->set('chip.collect.api_key', 'collect-key');
    config()->set('chip.collect.brand_id', 'brand-123');

    expect(Chip::getFacadeRoot())->toBe(app(ChipCollectService::class));
});
