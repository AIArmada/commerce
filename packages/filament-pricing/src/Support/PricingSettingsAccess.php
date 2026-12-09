<?php

declare(strict_types=1);

namespace AIArmada\FilamentPricing\Support;

use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class PricingSettingsAccess
{
    public static function allows(?Authorizable $user = null): bool
    {
        $ability = config('filament-pricing.authorization.settings_ability');

        if (! is_string($ability) || $ability === '') {
            return false;
        }

        $actor = $user ?? Filament::auth()->user();

        return $actor instanceof Authorizable && $actor->can($ability);
    }
}
