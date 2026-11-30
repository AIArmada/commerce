<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Alerts\Api;

use Filament\Widgets\Widget;

interface AlertDashboardWidgets
{
    /** @return list<class-string<Widget>> */
    public function widgets(): array;
}
