<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\FilamentSignals;

use AIArmada\Commerce\Tests\FilamentSignals\Fixtures\SignalsDomainTenantTestPanelProvider;
use AIArmada\Commerce\Tests\FilamentSignals\Fixtures\SignalsTenantTestPanelProvider;

abstract class FilamentSignalsTenantPanelTestCase extends FilamentSignalsPanelTestCase
{
    protected function getPackageProviders($app): array
    {
        return [
            ...parent::getPackageProviders($app),
            SignalsTenantTestPanelProvider::class,
            SignalsDomainTenantTestPanelProvider::class,
        ];
    }
}
