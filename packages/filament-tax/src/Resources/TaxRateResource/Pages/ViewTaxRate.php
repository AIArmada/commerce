<?php

declare(strict_types=1);

namespace AIArmada\FilamentTax\Resources\TaxRateResource\Pages;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\FilamentTax\Resources\TaxRateResource;
use AIArmada\FilamentTax\Support\FilamentTaxAuthz;
use AIArmada\Tax\Actions\DeleteTaxRatesAction;
use AIArmada\Tax\Actions\ScheduleCountryTaxRateAction;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Queries\ResolveCountryTaxTransition;
use AIArmada\Tax\Services\TaxCountryRegistry;
use Carbon\CarbonImmutable;
use Filament\Actions;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

class ViewTaxRate extends ViewRecord
{
    protected static string $resource = TaxRateResource::class;

    private ?TaxZone $cachedScheduleZone = null;

    private bool $scheduleZoneLoaded = false;

    /** @var array<string, string>|null */
    private ?array $cachedTransitionOptions = null;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('scheduleCountryRate')
                ->label('Schedule preset transition')
                ->record($this->getRecord())
                ->authorize(fn (): bool => $this->canScheduleCountryRate())
                ->visible(fn (): bool => $this->canScheduleCountryRate() && $this->presetTransitionOptions() !== [])
                ->modalHeading('Approve future country tax rate')
                ->modalDescription('The existing rate remains effective until the displayed UTC boundary. The selected successor is created atomically. Confirm eligibility and consult the country rate review before proceeding.')
                ->modalSubmitActionLabel('Schedule transition')
                ->schema([
                    Select::make('transition')
                        ->label('Reviewed preset transition')
                        ->options(fn (): array => $this->presetTransitionOptions())
                        ->required(),
                ])
                ->action(function (array $data): void {
                    $record = $this->getRecord();
                    $gate = Gate::forUser(Filament::auth()->user());

                    if (! $record instanceof TaxRate) {
                        throw new AuthorizationException;
                    }

                    $record = OwnerUiScope::apply(TaxRate::query(), includeGlobal: false)
                        ->whereKey($record->id)
                        ->firstOrFail();

                    $gate->authorize('view', $record);
                    $gate->authorize('update', $record);
                    $gate->authorize('create', TaxRate::class);

                    $zone = $this->scheduleZone($record, fresh: true);

                    if ($zone === null) {
                        throw new AuthorizationException('Tax zone is not accessible.');
                    }

                    $gate->authorize('view', $zone);

                    $country = $zone->country?->getAttribute('iso2');
                    $country = is_string($country) ? $country : null;

                    if ($country === null || $record->tax_class === null) {
                        throw ValidationException::withMessages(['transition' => 'A single-country zone is required.']);
                    }

                    $transition = $data['transition'] ?? null;

                    if (! is_string($transition) || ! array_key_exists($transition, $this->presetTransitionOptions($record, $zone))) {
                        throw ValidationException::withMessages(['transition' => 'The selected preset transition is no longer available. Review the current rates again.']);
                    }

                    [$previous, $next, $boundary] = explode('|', $transition);

                    try {
                        app(ScheduleCountryTaxRateAction::class)->execute(
                            $country,
                            $zone->code,
                            $record->tax_class,
                            $record->id,
                            (float) $previous,
                            (float) $next,
                            CarbonImmutable::parse($boundary, 'UTC'),
                        );
                    } catch (InvalidArgumentException $exception) {
                        throw ValidationException::withMessages(['transition' => $exception->getMessage()]);
                    } catch (RuntimeException $exception) {
                        report($exception);

                        throw ValidationException::withMessages(['transition' => 'Scheduling failed; no changes were committed.']);
                    }

                    Notification::make()->title('Country rate transition scheduled')->success()->send();
                    $this->redirect(TaxRateResource::getUrl('view', ['record' => $record->id]));
                }),
            Actions\EditAction::make()
                ->record($this->getRecord())
                ->authorize(fn (?Model $record = null): bool => FilamentTaxAuthz::recordOrPermission('update', $record, 'tax.rates.update')),
            Actions\DeleteAction::make()
                ->record($this->getRecord())
                ->authorize(fn (?Model $record = null): bool => FilamentTaxAuthz::recordOrPermission('delete', $record, 'tax.rates.delete'))
                ->using(function (Model $record): bool {
                    app(DeleteTaxRatesAction::class)->execute([$record->getKey()]);

                    return true;
                }),
        ];
    }

    private function canScheduleCountryRate(): bool
    {
        $record = $this->getRecord();

        if (! $record instanceof TaxRate
            || ! FilamentTaxAuthz::can('view', $record)
            || ! FilamentTaxAuthz::can('update', $record)
            || ! FilamentTaxAuthz::can('create', TaxRate::class)) {
            return false;
        }

        $zone = $this->scheduleZone($record);

        return $zone !== null && FilamentTaxAuthz::can('view', $zone);
    }

    private function scheduleZone(TaxRate $record, bool $fresh = false): ?TaxZone
    {
        if ($fresh) {
            return OwnerUiScope::apply(TaxZone::query(), includeGlobal: false)->whereKey($record->zone_id)->first();
        }

        if (! $this->scheduleZoneLoaded) {
            $this->cachedScheduleZone = OwnerUiScope::apply(TaxZone::query(), includeGlobal: false)->whereKey($record->zone_id)->first();
            $this->scheduleZoneLoaded = true;
        }

        return $this->cachedScheduleZone;
    }

    /** @return array<string, string> */
    private function presetTransitionOptions(?TaxRate $record = null, ?TaxZone $zone = null): array
    {
        if ($record === null && $zone === null) {
            return $this->cachedTransitionOptions ??= $this->resolvePresetOptions();
        }

        return $this->resolvePresetOptions($record, $zone);
    }

    /** @return array<string, string> */
    private function resolvePresetOptions(?TaxRate $record = null, ?TaxZone $zone = null): array
    {
        $pageRecord = $this->getRecord();
        $record ??= $pageRecord instanceof TaxRate ? $pageRecord : null;

        if (! $record instanceof TaxRate || ! $record->is_active || $record->is_compound
            || $record->effective_until !== null || $record->rate === null || $record->tax_class === null) {
            return [];
        }

        $zone ??= $this->scheduleZone($record);

        if ($zone === null || ! $zone->is_active) {
            return [];
        }

        $country = $zone->country?->getAttribute('iso2');
        $country = is_string($country) ? $country : null;

        if ($country === null) {
            return [];
        }

        $preset = app(TaxCountryRegistry::class)->forCountry($country)->preset();

        if ($preset === null) {
            return [];
        }

        $now = CarbonImmutable::now('UTC');

        if ($record->effective_from !== null && $record->effective_from->greaterThan($now)) {
            return [];
        }

        $rates = array_values(array_filter($preset->rates, static fn (array $rate): bool => $rate['zone_code'] === $zone->code
            && $rate['tax_class'] === $record->tax_class));
        $options = [];

        foreach ($rates as $successor) {
            if (! isset($successor['effective_from']) || isset($successor['effective_until']) || ($successor['is_compound'] ?? false)) {
                continue;
            }

            $boundary = CarbonImmutable::parse($successor['effective_from'], 'UTC')->utc();

            if ($boundary->lessThanOrEqualTo($now)) {
                continue;
            }

            foreach ($rates as $predecessor) {
                if (! isset($predecessor['effective_until'])
                    || ! CarbonImmutable::parse($predecessor['effective_until'], 'UTC')->equalTo($boundary)
                    || (float) $predecessor['rate'] !== (float) $record->requiredRate()
                    || ($predecessor['is_compound'] ?? false)
                    || $record->is_shipping !== ($predecessor['is_shipping'] ?? true)
                    || $record->priority !== ($predecessor['priority'] ?? 0)
                    || (isset($predecessor['effective_from']) && CarbonImmutable::parse($predecessor['effective_from'], 'UTC')->greaterThan($now))) {
                    continue;
                }

                $instant = $boundary->format('Y-m-d\TH:i:s\Z');
                $key = $predecessor['rate'] . '|' . $successor['rate'] . '|' . $instant;
                $options[$key] = sprintf('%s%% → %s%% on %s', $predecessor['rate'] / 100, $successor['rate'] / 100, $instant);
            }
        }

        if (count($options) !== 1) {
            return [];
        }

        [$previous, $next, $boundary] = explode('|', (string) array_key_first($options));

        try {
            app(ResolveCountryTaxTransition::class)->execute(
                $country,
                $zone->code,
                $record->tax_class,
                $record->id,
                (float) $previous,
                (float) $next,
                CarbonImmutable::parse($boundary, 'UTC'),
            );
        } catch (InvalidArgumentException) {
            return [];
        }

        return $options;
    }
}
