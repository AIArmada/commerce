<?php

declare(strict_types=1);

namespace AIArmada\FilamentCommerceSupport\Settings;

use Spatie\LaravelSettings\Settings;

class CommerceNavigationSettings extends Settings
{
    /** @phpstan-var array<string, array<string, mixed>> */
    public array $groups = [];

    /** @phpstan-var array<string, array<string, mixed>> */
    public array $overrides = [];

    public static function group(): string
    {
        return 'commerce-navigation';
    }
}
