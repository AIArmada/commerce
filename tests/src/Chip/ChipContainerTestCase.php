<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Chip;

use AIArmada\Chip\ChipServiceProvider;
use AIArmada\Commerce\Tests\ContainerTestCase;

abstract class ChipContainerTestCase extends ContainerTestCase
{
    protected function getPackageProviders($app): array
    {
        return [ChipServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('chip.collect.api_key', 'test_secret_key');
        $app['config']->set('chip.collect.brand_id', 'test_brand_id');
        $app['config']->set('chip.collect.public_key', 'test_public_key');
        $app['config']->set('chip.send.api_key', 'test_api_key');
        $app['config']->set('chip.send.api_secret', 'test_send_secret');
        $app['config']->set('chip.environment', 'sandbox');
        $app['config']->set('chip.owner.enabled', false);
        $app['config']->set('chip.owner.include_global', false);
        $app['config']->set('chip.owner.auto_assign_on_create', true);
    }
}
