<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Signals;

use AIArmada\Commerce\Tests\PackageDatabaseTestCase;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;

abstract class SignalsEventDeliveryProducerTestCase extends PackageDatabaseTestCase
{
    protected const array PACKAGES = ['addressing', 'cart', 'cashier-chip', 'checkout', 'chip', 'communications', 'contacting', 'customers', 'docs', 'engagement', 'events', 'inventory', 'moderation', 'orders', 'pricing', 'products', 'promotions', 'references', 'seating', 'shipping', 'signals', 'tax', 'ticketing', 'vouchers'];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        foreach (['communications', 'events', 'ticketing'] as $package) {
            $app['config']->set('signals.integrations.' . $package . '.enabled', true);
        }

        $app['config']->set('signals.owner.auto_assign_on_create', true);
        $app['config']->set('ticketing.owner.include_global', false);
        $app['config']->set('ticketing.owner.auto_assign_on_create', true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        app()->instance(ConsentTokenResolver::class, new RequestConsentTokenResolver);
    }
}
