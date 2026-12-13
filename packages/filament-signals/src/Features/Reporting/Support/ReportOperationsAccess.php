<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\Support;

use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

final class ReportOperationsAccess
{
    public static function requester(): ?Model
    {
        $user = Filament::getCurrentPanel() !== null ? Filament::auth()->user() : Auth::user();

        return $user instanceof Model ? $user : null;
    }

    public static function canExport(): bool
    {
        $user = self::requester();

        return (bool) config('signals.http.exports_enabled', false)
            && $user !== null
            && Gate::forUser($user)->allows(['signal-report.view', 'signal-report.export']);
    }

    public static function canSchedule(): bool
    {
        $user = self::requester();

        return self::canExport() && $user !== null && Gate::forUser($user)->allows('signal-report.schedule');
    }

    public static function authorize(bool $schedule = false): Model
    {
        $user = self::requester();
        abort_unless($user !== null && ($schedule ? self::canSchedule() : self::canExport()), 403);

        return $user;
    }
}
