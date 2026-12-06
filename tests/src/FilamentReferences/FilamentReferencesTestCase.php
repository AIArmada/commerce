<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\FilamentReferences;

use AIArmada\Commerce\Tests\Fixtures\FilamentReferencesTestPanelProvider;
use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\Commerce\Tests\TestPanelProvider;

class FilamentReferencesTestCase extends FilamentTestCase
{
    protected function getPackageProviders($app): array
    {
        return array_map(
            fn (string $provider): string => $provider === TestPanelProvider::class
                ? FilamentReferencesTestPanelProvider::class
                : $provider,
            parent::getPackageProviders($app),
        );
    }
}
