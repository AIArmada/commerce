<?php

declare(strict_types=1);

namespace AIArmada\FilamentTax\Support;

use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

final class FilamentTaxAuthz
{
    public static function check(string $ability, mixed ...$arguments): bool
    {
        return Gate::forUser(Filament::auth()->user())->allows($ability, $arguments);
    }

    public static function can(string $ability, mixed $subject): bool
    {
        return self::check($ability, $subject);
    }

    public static function recordOrPermission(string $ability, ?Model $record, string $permission): bool
    {
        return $record instanceof Model
            ? self::can($ability, $record)
            : self::check($permission);
    }

    public static function requirePermission(Action $action, string $permission): Action
    {
        return $action->authorize(fn (): bool => static::check($permission));
    }
}
