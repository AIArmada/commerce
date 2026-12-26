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

        foreach ([self::OVERVIEW, self::AUDIENCE, self::BEHAVIOR, self::CONVERSION, self::OPERATIONS, self::TRACKING] as $index => $label) {
            $items[] = NavigationItem::make($label)
                ->key('signals-parent-' . mb_strtolower($label))
                ->group($group)
                ->sort($index * 100);
        }

        return $items;
    }
}
