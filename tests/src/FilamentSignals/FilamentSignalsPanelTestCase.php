<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\FilamentSignals;

use AIArmada\Commerce\Tests\FilamentSignals\Fixtures\SignalsTestPanelProvider;
use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
use Filament\Infolists\InfolistsServiceProvider;
use Filament\Notifications\NotificationsServiceProvider;
use Filament\Widgets\WidgetsServiceProvider;

abstract class FilamentSignalsPanelTestCase extends FilamentSignalsTestCase
{
    protected function getPackageProviders($app): array
    {
        return [
            ...parent::getPackageProviders($app),
            BladeIconsServiceProvider::class,
            BladeHeroiconsServiceProvider::class,
            InfolistsServiceProvider::class,
            NotificationsServiceProvider::class,
            WidgetsServiceProvider::class,
            SignalsTestPanelProvider::class,
        ];
    }
}
