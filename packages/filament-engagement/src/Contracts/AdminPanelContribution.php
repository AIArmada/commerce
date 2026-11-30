<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Contracts;

use Filament\Widgets\Widget;

interface AdminPanelContribution
{
    /** @return array<int, class-string> */
    public function resources(): array;

    /** @return array<int, class-string<Widget>> */
    public function widgets(): array;
}
