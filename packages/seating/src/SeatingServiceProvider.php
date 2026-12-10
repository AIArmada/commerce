<?php

declare(strict_types=1);

namespace AIArmada\Seating;

use AIArmada\Seating\EntryPoints\Livewire\SeatMap;
use AIArmada\Seating\Features\Maps\Models\Seat;
use AIArmada\Seating\Features\Maps\Models\SeatMap as SeatMapModel;
use AIArmada\Seating\Features\Maps\Models\SeatSection;
use AIArmada\Seating\Features\Reservations\EntryPoints\Console\ReleaseExpiredHoldsCommand;
use AIArmada\Seating\Features\Reservations\Models\SeatAllocation;
use AIArmada\Seating\Features\Reservations\Models\SeatHold;
use Livewire\Livewire;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class SeatingServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('seating')
            ->hasConfigFile()
            ->hasViews()
            ->runsMigrations()
            ->discoversMigrations()
            ->hasCommand(ReleaseExpiredHoldsCommand::class);
    }

    public function registeringPackage(): void
    {
        $modelDefaults = [
            'seating.models.seat_map' => SeatMapModel::class,
            'seating.models.seat_section' => SeatSection::class,
            'seating.models.seat' => Seat::class,
            'seating.models.seat_hold' => SeatHold::class,
            'seating.models.seat_allocation' => SeatAllocation::class,
        ];

        foreach ($modelDefaults as $key => $model) {
            if (! $this->app->make('config')->get($key)) {
                $this->app->make('config')->set($key, $model);
            }
        }

        $this->app->register(Features\Maps\FeatureServiceProvider::class);
        $this->app->register(Features\Reservations\FeatureServiceProvider::class);
    }

    public function bootingPackage(): void
    {
        Livewire::component('seating.seat-map', SeatMap::class);

    }
}
