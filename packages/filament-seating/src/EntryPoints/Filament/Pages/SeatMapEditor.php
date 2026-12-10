<?php

declare(strict_types=1);

namespace AIArmada\FilamentSeating\EntryPoints\Filament\Pages;

use AIArmada\CommerceSupport\Support\Filament\OwnerScopedIds;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Seating\Features\Maps\Api\MapsApi;
use BackedEnum;
use Filament\Pages\Page;
use Livewire\Attributes\Locked;
use UnitEnum;

class SeatMapEditor extends Page
{
    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-pencil-square';

    protected string $view = 'filament-seating::pages.seat-map-editor';

    #[Locked]
    public ?string $seatMapId = null;

    public function mount(?string $seatMapId = null): void
    {
        if ($seatMapId === null || $seatMapId === '') {
            $this->seatMapId = null;

            return;
        }

        $allowed = OwnerScopedIds::allowedIds(ModelClassGuard::assertModelClass(app(MapsApi::class)->seatMapModelClass()), [$seatMapId]);

        abort_if($allowed === [], 404);

        $this->seatMapId = $allowed[0];
    }

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-seating.navigation.group');
    }

    public static function canAccess(): bool
    {
        return false;
    }
}
