<?php

declare(strict_types=1);

namespace AIArmada\FilamentTax\Support;

use AIArmada\CommerceSupport\Authorization\FilamentGate;
use BackedEnum;
use Filament\Actions\Action;
use Illuminate\Database\Eloquent\Model;

final class FilamentTaxAuthz
{
    public static function check(BackedEnum | string $ability, mixed ...$arguments): bool
    {
        return FilamentGate::allows($ability, $arguments);
    }

    public static function can(string $ability, mixed $subject): bool
    {
        return FilamentGate::allows($ability, $subject);
    }

    public static function recordOrPermission(string $ability, ?Model $record, BackedEnum | string $permission): bool
    {
        return $record instanceof Model
            ? self::can($ability, $record)
            : self::check($permission);
    }

    public static function requirePermission(Action $action, BackedEnum | string $permission): Action
    {
        return $action->authorize(fn (): bool => static::check($permission));
    }
}
