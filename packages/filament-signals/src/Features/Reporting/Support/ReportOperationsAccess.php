<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\Support;

use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\Signals\Authorization\SignalPermission;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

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

        return (bool) config('filament-signals.features.report_operations', true)
            && $user !== null
            && FilamentGate::allowsFor($user, SignalPermission::ReportView)
            && FilamentGate::allowsFor($user, SignalPermission::ReportExport);
    }

    public static function canSchedule(): bool
    {
        $user = self::requester();

        return self::canExport() && $user !== null && FilamentGate::allowsFor($user, SignalPermission::ReportSchedule);
    }

    public static function authorize(bool $schedule = false): Model
    {
        $user = self::requester();
        abort_unless($user !== null && ($schedule ? self::canSchedule() : self::canExport()), 403);

        return $user;
    }
}
