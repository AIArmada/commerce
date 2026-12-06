<?php

declare(strict_types=1);

use AIArmada\Jnt\Facades\JntExpress;
use AIArmada\Jnt\Services\JntExpressService;

it('resolves the registered J&T service through the facade', function (): void {
    expect(JntExpress::getFacadeRoot())->toBeInstanceOf(JntExpressService::class)
        ->and(app()->getAlias('jnt-express'))->toBe(JntExpressService::class);
});
