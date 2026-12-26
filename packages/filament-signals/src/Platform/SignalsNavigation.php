<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Platform;

use Filament\Navigation\NavigationItem;
use UnitEnum;

final class SignalsNavigation
{
    public const string OVERVIEW = 'Overview';

    public const string AUDIENCE = 'Audience';

    public const string BEHAVIOR = 'Behavior';

    public const string CONVERSION = 'Conversion';

    public const string OPERATIONS = 'Operations';

    public const string TRACKING = 'Tracking';

    /** @return list<NavigationItem> */
    public static function parentItems(): array
    {
        $group = config('filament-signals.navigation.group');
        $group = is_string($group) || $group instanceof UnitEnum ? $group : null;

        $items = [];

        $parents = [
            self::OVERVIEW => 'heroicon-o-squares-2x2',
            self::AUDIENCE => 'heroicon-o-users',
            self::BEHAVIOR => 'heroicon-o-eye',
            self::CONVERSION => 'heroicon-o-funnel',
            self::OPERATIONS => 'heroicon-o-cog-6-tooth',
            self::TRACKING => 'heroicon-o-signal',
        ];

        $sort = 0;

        foreach ($parents as $label => $icon) {
            $items[] = NavigationItem::make($label)
                ->key('signals-parent-' . mb_strtolower($label))
                ->group($group)
                ->icon($icon)
                ->sort($sort);
            $sort += 100;
        }

        return $items;
    }
}
