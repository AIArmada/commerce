<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Alerts\Api;

interface AlertDashboardWidgets
{
    /** @return list<class-string<\Filament\Widgets\Widget>> */
    public function widgets(): array;
}
