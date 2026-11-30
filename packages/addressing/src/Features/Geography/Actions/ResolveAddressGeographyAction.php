<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\Geography\Actions;

use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Data\ResolvedAddressGeographyData;
use AIArmada\Addressing\Features\Geography\Api\AddressGeographyResolver;
use AIArmada\Addressing\Features\Geography\Api\AreaAssignmentValidator;
use AIArmada\Addressing\Features\Geography\Api\AreaReferenceReader;
use AIArmada\Addressing\Features\Geography\Api\AreaStateLookup;
use AIArmada\Addressing\Features\Geography\Models\AddressArea;
use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\Addressing\Features\Geography\Models\State;
use AIArmada\Addressing\Support\ModelResolver;
use AIArmada\Addressing\Support\SpatialLocation;
use Illuminate\Validation\ValidationException;

final readonly class ResolveAddressGeographyAction implements AddressGeographyResolver
{
    private const int MAX_CONTAINMENT_DEPTH = 16;

    public function __construct(
        private AreaAssignmentValidator $validator,
        private AreaStateLookup $stateLookup,
        private AreaReferenceReader $references,
    ) {}

    public function resolve(AddressData $address): ResolvedAddressGeographyData
    {
        $code = $address->countryCode ?? $address->country;
        $code = $code === null ? null : mb_strtoupper(mb_trim($code));

        $countryQuery = ModelResolver::countryClass()::query();

        if ($address->countryId !== null) {
            $countryQuery->whereKey($address->countryId);
        } elseif ($code !== null && preg_match('/^[A-Z]{2}$/D', $code) === 1) {
            $countryQuery->where('iso2', $code);
        } else {
            throw ValidationException::withMessages(['country' => 'A canonical country ID or ISO2 country code is required.']);
        }

        $country = $countryQuery->first();

        if (! $country instanceof AddressCountry || ($address->countryCode !== null && $country->iso2 !== $code)
            || ($code !== null && preg_match('/^[A-Z]{2}$/D', $code) === 1 && $country->iso2 !== $code)) {
            throw ValidationException::withMessages(['country' => 'The address country identity could not be resolved.']);
        }

        $state = $this->resolveState($address, $country);
        $validated = $this->validator->validate($country->iso2, $state?->id, $address->areaAssignments);
        $areaIds = array_values($validated);
        $stateAreaId = $this->stateLookup->areaIdForState($state?->id);

        if ($stateAreaId !== null) {
            $areaIds[] = $stateAreaId;
        }

        if ($address->latitude !== null && $address->longitude !== null && config('addressing.features.spatial.postgis') === true) {
            SpatialLocation::validateCoordinates($address->latitude, $address->longitude);
            $covered = ModelResolver::areaClass()::query()
                ->where('country_id', $country->id)
                ->where('is_active', true)
                ->coveringPoint($address->latitude, $address->longitude)
                ->get(['id'])
                ->map(static fn (AddressArea $area): string => $area->id)
                ->all();
            $areaIds = array_merge($areaIds, $covered);
        }

        // Postcodes are deliberately not promoted to confirmed areas: one
        // postcode may serve more than one locality or administrative area.
        $visited = [];
        $pending = array_values(array_unique($areaIds));

        $depth = 0;

        while ($pending !== []) {
            if ($depth++ >= self::MAX_CONTAINMENT_DEPTH) {
                throw ValidationException::withMessages(['address_areas' => 'Address area containment exceeds the supported depth.']);
            }

            $frontier = ModelResolver::areaClass()::query()
                ->whereIn('id', $pending)
                ->where('country_id', $country->id)
                ->where('is_active', true)
                ->get(['id'])
                ->map(static fn (AddressArea $area): string => $area->id)
                ->all();

            if (count($frontier) !== count($pending)) {
                throw ValidationException::withMessages(['address_areas' => 'An address area or ancestor is outside the resolved country or inactive.']);
            }

            foreach ($frontier as $id) {
                $visited[$id] = true;
            }

            $pending = [];

            foreach ($this->references->activeContainmentParents(array_values($frontier)) as $parent) {
                if (! isset($visited[$parent['parent_id']])) {
                    $pending[$parent['parent_id']] = $parent['parent_id'];
                }
            }

            $pending = array_values($pending);
        }

        $ids = array_keys($visited);
        sort($ids);

        return new ResolvedAddressGeographyData($country->id, $country->iso2, $state?->id, $ids, $state?->code);
    }

    private function resolveState(AddressData $address, AddressCountry $country): ?State
    {
        $query = ModelResolver::stateClass()::query()->where('country_id', $country->id);

        if ($address->stateId !== null) {
            $query->whereKey($address->stateId);
        } elseif ($address->state !== null && mb_trim($address->state) !== '') {
            $value = mb_strtolower(mb_trim($address->state));
            $countryPrefix = mb_strtolower($country->iso2) . '-';
            $stateCode = str_starts_with($value, $countryPrefix) ? mb_substr($value, mb_strlen($countryPrefix)) : $value;
            $query->where(static fn ($query) => $query->whereRaw('LOWER(code) = ?', [$stateCode])->orWhereRaw('LOWER(name) = ?', [$value]));
        } else {
            return null;
        }

        $states = $query->limit(2)->get();

        if ($states->count() !== 1) {
            throw ValidationException::withMessages(['state' => 'The address state is missing, ambiguous or outside the resolved country.']);
        }

        $state = $states->first();

        if (! $state instanceof State) {
            throw ValidationException::withMessages(['state' => 'The address state is missing.']);
        }

        if ($address->stateId !== null && $address->state !== null && mb_trim($address->state) !== ''
            && ! in_array(mb_strtolower(mb_trim($address->state)), [mb_strtolower($state->name), mb_strtolower($state->code ?? ''), mb_strtolower($country->iso2 . '-' . $state->code)], true)) {
            throw ValidationException::withMessages(['state' => 'The address state name does not match its canonical identity.']);
        }

        return $state;
    }
}
