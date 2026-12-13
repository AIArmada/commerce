<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

final class VisitorExplorer extends SubjectExplorerPage
{
    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedUsers;

    protected static ?string $navigationLabel = 'Visitor Explorer';

    protected static ?string $title = 'Visitor Explorer';

    protected static ?string $slug = 'signals/visitor-explorer';

    public static function kind(): string
    {
        return 'visitor';
    }
}
