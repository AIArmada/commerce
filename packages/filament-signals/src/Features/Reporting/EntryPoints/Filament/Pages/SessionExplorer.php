<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

final class SessionExplorer extends SubjectExplorerPage
{
    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedClock;

    protected static ?string $navigationLabel = 'Session Explorer';

    protected static ?string $title = 'Session Explorer';

    protected static ?string $slug = 'signals/session-explorer';

    public static function kind(): string
    {
        return 'session';
    }
}
