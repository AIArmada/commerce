<?php

declare(strict_types=1);

namespace AIArmada\FilamentTax\Resources\TaxZoneResource\Pages;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\FilamentTax\Resources\TaxZoneResource;
use AIArmada\FilamentTax\Support\FilamentTaxAuthz;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Queries\ReviewCountryTaxRates;
use AIArmada\Tax\Services\TaxCountryRegistry;
use Filament\Actions;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class ViewTaxZone extends ViewRecord
{
    protected static string $resource = TaxZoneResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $record = $this->getRecord();

        if ($record instanceof TaxZone) {
            $data['area_ids'] = $record->areas()->pluck('address_area_id')->all();
        }

        return $data;
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('reviewCountryRates')
                ->label('Review preset rates')
                ->authorize(fn (): bool => FilamentTaxAuthz::can('viewAny', TaxRate::class)
                    && $this->getRecord() instanceof TaxZone
                    && OwnerUiScope::canAccessRecord($this->getRecord(), includeGlobal: false)
                    && FilamentTaxAuthz::can('view', $this->getRecord()))
                ->visible(function (): bool {
                    $zone = $this->getRecord();

                    $countryIso2 = $zone instanceof TaxZone ? $zone->country?->getAttribute('iso2') : null;
                    $country = is_string($countryIso2) ? $countryIso2 : null;

                    return $zone instanceof TaxZone
                        && OwnerUiScope::canAccessRecord($zone, includeGlobal: false)
                        && $country !== null
                        && app(TaxCountryRegistry::class)->forCountry($country)->hasPreset();
                })
                ->modalHeading('Country preset rate review')
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Close')
                ->modalContent(function (): View {
                    $zone = $this->getRecord();
                    if (! $zone instanceof TaxZone) {
                        throw new AuthorizationException;
                    }

                    $zone = OwnerUiScope::apply(TaxZone::query(), includeGlobal: false)->whereKey($zone->id)->firstOrFail();
                    $gate = Gate::forUser(Filament::auth()->user());
                    $gate->authorize('view', $zone);
                    $gate->authorize('viewAny', TaxRate::class);

                    $country = $zone->country?->getAttribute('iso2');
                    $country = is_string($country) ? $country : null;
                    $registry = app(TaxCountryRegistry::class);

                    return view('filament-tax::country-rate-review', [
                        'rows' => $country !== null && $registry->forCountry($country)->hasPreset()
                            ? app(ReviewCountryTaxRates::class)->execute($country, $zone->code, $zone->id)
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
