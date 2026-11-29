<?php

declare(strict_types=1);

namespace AIArmada\FilamentTax\Resources\TaxZoneResource\Pages;

use AIArmada\FilamentTax\Resources\TaxZoneResource;
use AIArmada\FilamentTax\Support\FilamentTaxAuthz;
use AIArmada\Tax\Actions\InstallCountryTaxAction;
use AIArmada\Tax\Models\TaxClass;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Services\TaxCountryRegistry;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Gate;

class ListTaxZones extends ListRecords
{
    protected static string $resource = TaxZoneResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('installCountry')
                ->label('Install country')
                ->authorize(fn (): bool => FilamentTaxAuthz::can('create', TaxZone::class)
                    && FilamentTaxAuthz::can('create', TaxClass::class)
                    && FilamentTaxAuthz::can('create', TaxRate::class))
                ->schema([
                    Select::make('country')
                        ->options(function (): array {
                            $options = [];

                            foreach (app(TaxCountryRegistry::class)->all() as $code => $system) {
                                if ($system->preset() !== null) {
                                    $options[$code] = $system->name();
                                }
                            }

                            return $options;
                        })
                        ->required()
                        ->searchable(),
                    Toggle::make('set_as_default')->label('Mark new primary zone as default'),
                ])
                ->action(function (array $data): void {
                    $gate = Gate::forUser(Filament::auth()->user());
                    $gate->authorize('create', TaxZone::class);
                    $gate->authorize('create', TaxClass::class);
                    $gate->authorize('create', TaxRate::class);

                    $result = app(InstallCountryTaxAction::class)->execute($data['country'], (bool) ($data['set_as_default'] ?? false));

                    Notification::make()
                        ->title('Country tax preset installed')
                        ->body(sprintf('Classes: %d created / %d skipped. Zones: %d created / %d skipped. Rates: %d created / %d skipped.', $result->classesCreated, $result->classesSkipped, $result->zonesCreated, $result->zonesSkipped, $result->ratesCreated, $result->ratesSkipped))
                        ->success()
                        ->send();
                }),
            CreateAction::make()
                ->authorize(fn (): bool => FilamentTaxAuthz::can('create', TaxZone::class)),
        ];
    }
}
