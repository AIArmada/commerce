<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Signals;

use AIArmada\Commerce\Tests\PackageDatabaseTestCase;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;

abstract class SignalsCustomerProducerTestCase extends PackageDatabaseTestCase
{
    protected const array PACKAGES = ['addressing', 'cart', 'contacting', 'customers', 'orders', 'products', 'signals'];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('signals.integrations.customers.enabled', true);
        $app['config']->set('signals.owner.auto_assign_on_create', true);
        $app['config']->set('customers.owner.auto_assign_on_create', true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        app()->instance(ConsentTokenResolver::class, new RequestConsentTokenResolver);
    }
}
