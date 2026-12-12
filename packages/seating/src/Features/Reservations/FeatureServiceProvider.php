<?php

declare(strict_types=1);

namespace AIArmada\Seating\Features\Reservations;

use AIArmada\Seating\Contracts\SeatAllocatorInterface;
use AIArmada\Seating\Features\Reservations\Api\ReservationsApi;
use AIArmada\Seating\Features\Reservations\EntryPoints\Console\ReleaseExpiredHoldsCommand;
use AIArmada\Seating\Features\Reservations\Queries\EloquentReservationsApi;
use AIArmada\Seating\Services\DefaultSeatAllocator;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(SeatAllocatorInterface::class, DefaultSeatAllocator::class);
        $this->app->bind(ReservationsApi::class, EloquentReservationsApi::class);
    }

    public function boot(): void
    {
        if (! config('seating.scheduling.release_expired_holds', true)) {
            return;
        }

        $this->app->booted(function (): void {
            $this->app->make(Schedule::class)->command(ReleaseExpiredHoldsCommand::class)->everyFiveMinutes();
        });
    }
}
