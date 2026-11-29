<?php

declare(strict_types=1);

namespace AIArmada\FilamentTax\Resources\TaxZoneResource\Pages;

use AIArmada\FilamentTax\Resources\TaxZoneResource;
use AIArmada\FilamentTax\Support\FilamentTaxAuthz;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Queries\ReviewCountryTaxRates;
use AIArmada\Tax\Services\TaxCountryRegistry;
use Filament\Actions;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class ViewTaxZone extends ViewRecord
{
    protected static string $resource = TaxZoneResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('reviewCountryRates')
                ->label('Review preset rates')
                ->authorize(fn (): bool => FilamentTaxAuthz::can('viewAny', TaxRate::class)
                    && FilamentTaxAuthz::can('view', $this->getRecord()))
                ->visible(function (): bool {
                    $zone = $this->getRecord();

                    return $zone instanceof TaxZone
                        && count($zone->countries ?? []) === 1
                        && app(TaxCountryRegistry::class)->forCountry($zone->countries[0])->hasPreset();
                })
                ->modalHeading('Country preset rate review')
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Close')
                ->modalContent(function (): View {
                    $zone = $this->getRecord();
                    $gate = Gate::forUser(Filament::auth()->user());
                    $gate->authorize('view', $zone);
                    $gate->authorize('viewAny', TaxRate::class);

                    $country = $zone instanceof TaxZone && count($zone->countries ?? []) === 1 ? $zone->countries[0] : null;
                    $registry = app(TaxCountryRegistry::class);

                    return view('filament-tax::country-rate-review', [
                        'rows' => $country !== null && $registry->forCountry($country)->hasPreset() && $zone instanceof TaxZone
                            ? app(ReviewCountryTaxRates::class)->execute($country, $zone->code)
                            : [],
                        'review' => $country !== null ? $registry->bundledReview($country) : null,
                    ]);
                }),
            Actions\EditAction::make()
                ->record($this->getRecord())
                ->authorize(fn (?Model $record = null): bool => FilamentTaxAuthz::recordOrPermission('update', $record, 'tax.zones.update')),
        ];
    }
}
