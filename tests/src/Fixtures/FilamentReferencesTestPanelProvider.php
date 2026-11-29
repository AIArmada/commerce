<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Fixtures;

use AIArmada\Commerce\Tests\TestPanelProvider;
use AIArmada\FilamentReferences\FilamentReferencesPlugin;
use Filament\Panel;

final class FilamentReferencesTestPanelProvider extends TestPanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return parent::panel($panel)->plugin(FilamentReferencesPlugin::make());
    }
}
