<?php

declare(strict_types=1);

namespace AIArmada\Tax\Services;

use AIArmada\CommerceSupport\Support\MoneyNormalizer;
use AIArmada\Tax\Contracts\CountryTaxSystemInterface;
use AIArmada\Tax\Contracts\GrossTaxBasisInterface;
use AIArmada\Tax\Contracts\TaxCalculatorInterface;
use AIArmada\Tax\Contracts\TaxJurisdictionPolicyInterface;
use AIArmada\Tax\Data\CountryTaxRateData;
use AIArmada\Tax\Data\CountryTaxZoneData;
use AIArmada\Tax\Data\TaxJurisdictionData;
use AIArmada\Tax\Data\TaxResultData;
use AIArmada\Tax\Events\TaxCalculated;
use AIArmada\Tax\Events\TaxExemptionApplied;
use AIArmada\Tax\Events\TaxZoneResolved;
use AIArmada\Tax\Models\TaxExemption;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Queries\ResolveAdditiveTaxZones;
use AIArmada\Tax\Queries\ResolveTaxGeography;
use AIArmada\Tax\Queries\TaxOwnerScope;
use AIArmada\Tax\Services\RateApplier\GrossRateApplier;
use AIArmada\Tax\Services\RateApplier\TaxRateApplierInterface;
use AIArmada\Tax\Services\ZoneResolver\AddressZoneResolver;
use AIArmada\Tax\Services\ZoneResolver\CompositeZoneResolver;
use AIArmada\Tax\Services\ZoneResolver\TaxZoneResolverInterface;
use AIArmada\Tax\Settings\TaxSettings;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Throwable;

class TaxCalculator implements TaxCalculatorInterface
{
    public function __construct(
        private readonly TaxZoneResolverInterface $zoneResolver,
        private readonly TaxRateApplierInterface $rateApplier,
        private readonly ?TaxCountryRegistry $countryRegistry = null,
    ) {}

    public function calculateTax(
        int $amountInCents,
        string $taxClass = 'standard',
        ?string $zoneId = null,
        array $context = []
    ): TaxResultData {
        $memo = $context['_tax_memo'] ?? null;
        unset($context['_tax_memo']);

        $amountInCents = MoneyNormalizer::toCents($amountInCents);
        $context['zone_id'] = $zoneId;
        $context['owner'] = TaxOwnerScope::resolve($context);

        if (! $this->isTaxEnabled()) {
            return $this->createZeroResult($zoneId, $context);
        }

        $providedMemo = $memo instanceof TaxCalculationMemo;
        $memo = $providedMemo ? $memo : new TaxCalculationMemo;
        $addressPriority = $this->zoneResolver instanceof AddressZoneResolver || $this->zoneResolver instanceof CompositeZoneResolver
            ? $this->zoneResolver->getAddressPriority()
            : null;
        $zone = $this->zoneResolver->resolve($zoneId, $providedMemo || $addressPriority !== null ? [...$context, '_tax_memo' => $memo] : $context);
        $context['zone_id'] = $zone?->id;

        if ($zone !== null) {
            TaxZoneResolved::dispatch($zone, $zoneId, $context);
        }

        $additive = app(ResolveAdditiveTaxZones::class)->execute($zone, $zoneId, $context, $memo, $addressPriority);
        $context['calculated_at'] ??= $memo->effectiveAt();

        if ($zone === null) {
            $exemption = $this->checkExemption($context, $memo);

            if ($exemption !== null) {
                TaxExemptionApplied::dispatch($exemption, $amountInCents, null, $context);

                return $this->createExemptResult($exemption, null, $context);
            }

            return $this->createZeroResult(null, $context);
        }

        $candidates = [$zone, ...$additive];
        $jurisdictions = array_map(static fn (TaxZone $candidate): TaxJurisdictionData => new TaxJurisdictionData(
            $candidate->id,
            $candidate->code,
            $candidate->jurisdiction_level,
            $candidate->requires_jurisdiction_confirmation,
            $candidate->is_additive,
        ), $candidates);
        $selected = app(TaxJurisdictionPolicyInterface::class)->select($jurisdictions, $taxClass, $context);
        $knownIds = array_map(static fn (TaxZone $candidate): string => $candidate->id, $candidates);

        foreach ($selected as $id) {
            if (! in_array($id, $knownIds, true)) {
                throw new InvalidArgumentException('Tax jurisdiction policy selected an inaccessible or unmatched zone.');
            }
        }

        $selectedIds = array_fill_keys($selected, true);
        /** @var Collection<int, TaxRate> $rates */
        $rates = new Collection;
        $zoneById = [];
        $exemption = null;
        $exemptCount = 0;
        $selectedCount = 0;
        $pricesIncludeTax = null;
        $grossTaxBasis = null;

        foreach ($candidates as $candidate) {
            if (! isset($selectedIds[$candidate->id])) {
                continue;
            }

            $selectedCount++;
            $candidateContext = array_replace($context, ['zone_id' => $candidate->id]);
            $candidateExemption = $this->checkExemption($candidateContext, $memo);

            if ($candidateExemption !== null) {
                $exemption ??= $candidateExemption;
                $exemptCount++;
                TaxExemptionApplied::dispatch($candidateExemption, $amountInCents, $candidate->id, $candidateContext);

                continue;
            }

            $countrySystem = $this->resolveCountrySystem($candidate, $candidateContext, $memo, $addressPriority);

            if (($context['is_shipping'] ?? false) && ! $this->resolveFlag('shipping_taxable', $candidate, $candidateContext, $countrySystem)) {
                continue;
            }

            $candidateRates = $this->getRates($taxClass, $candidate, (bool) ($context['is_shipping'] ?? false), $candidateContext, $memo);
            if ($candidateRates->isEmpty()) {
                $registry = $this->countryRegistry ?? app(TaxCountryRegistry::class);
                $coverage = $registry->bundledReview($countrySystem->countryCode())['coverage'] ?? null;

                $requiresRate = in_array($coverage, ['manual-configuration', 'regional-sourcing-preset', 'state-baseline-preset', 'component-sourcing-preset', 'explicit-basis-preset'], true)
                    || ($coverage === 'regional-services-preset' && ! ($context['is_shipping'] ?? false));

                if ($requiresRate && ! $candidate->is_additive) {
                    throw new InvalidArgumentException('No configured tax rate for the selected supply class and jurisdiction.');
                }
            }

            $candidateRates = $this->filterCountryRates($candidateRates, $candidate, $countrySystem, [...$candidateContext, '_tax_memo' => $memo]);

            if ($candidateRates->isEmpty()) {
                continue;
            }

            $inclusive = $this->resolveFlag('prices_include_tax', $candidate, $candidateContext, $countrySystem);

            if ($pricesIncludeTax !== null && $pricesIncludeTax !== $inclusive) {
                throw new InvalidArgumentException('Stacked tax jurisdictions must agree on tax-inclusive pricing.');
            }

            $grossBasis = $countrySystem instanceof GrossTaxBasisInterface && $countrySystem->usesGrossTaxBasis($taxClass, $candidateContext);

            if ($grossTaxBasis !== null && $grossTaxBasis !== $grossBasis) {
                throw new InvalidArgumentException('Stacked tax jurisdictions must agree on the statutory tax base.');
            }

            $grossTaxBasis = $grossBasis;
            $pricesIncludeTax = $inclusive;
            $zoneById[$candidate->id] = $candidate;
            $rates = $rates->merge($candidateRates);
        }

        if ($rates->isEmpty()) {
            if ($exemption !== null && $exemptCount === $selectedCount) {
                $exemptZone = null;

                foreach ($candidates as $candidate) {
                    if (isset($selectedIds[$candidate->id])) {
                        $exemptZone = $candidate;

                        break;
                    }
                }

                return $this->createExemptResult($exemption, $exemptZone ?? $zone, $context);
            }

            return $this->createZeroResult($zone->id, $context, $zone);
        }

        $rates = $rates->sortBy([
            ['is_compound', 'asc'],
            ['priority', 'desc'],
            ['id', 'asc'],
        ])->values();
        $pricesIncludeTax = $pricesIncludeTax ?? false;
        $applier = $grossTaxBasis === true ? app(GrossRateApplier::class) : $this->rateApplier;
        $result = $applier->apply($amountInCents, $rates, $pricesIncludeTax);
        $primaryRate = $result['primary_rate'];

        if ($primaryRate === null) {
            return $this->createZeroResult($zone->id, $context, $zone);
        }

        $breakdown = $result['breakdown'];
        $ratePercentage = $primaryRate->requiredRate();

        if ($grossTaxBasis === true) {
            if (! isset($breakdown[0])) {
                throw new LogicException('Gross-base tax calculation must return a breakdown entry.');
            }

            $breakdown[0] = [...$breakdown[0], 'tax_base' => 'gross'];
        }

        if ($rates->count() > 1) {
            $multiplier = 1 + $rates->where('is_compound', false)->sum('rate') / 10000;

            foreach ($rates->where('is_compound', true) as $rate) {
                $multiplier *= 1 + $rate->getRateDecimal();
            }

            $ratePercentage = round(($multiplier - 1) * 10000, 6);
        }

        if ($additive !== []) {
            foreach ($rates as $index => $rate) {
                if (! isset($breakdown[$index])) {
                    throw new LogicException('Tax calculation must return a breakdown entry for each rate.');
                }

                $jurisdiction = $zoneById[$rate->zone_id];
                $breakdown[$index] = array_merge($breakdown[$index], [
                    'rate_id' => $rate->id,
                    'zone_id' => $jurisdiction->id,
                    'zone_code' => $jurisdiction->code,
                    'jurisdiction_level' => $jurisdiction->jurisdiction_level,
                ]);
            }
        }

        $primaryZone = $zoneById[$primaryRate->zone_id] ?? $zone;
        $taxResult = new TaxResultData(
            taxAmount: $result['total'],
            rateId: $primaryRate->id,
            rateName: $primaryRate->name,
            ratePercentage: $ratePercentage,
            zoneId: $primaryZone->id,
            zoneName: $primaryZone->name,
            includedInPrice: $pricesIncludeTax,
            breakdown: $breakdown,
            currency: $this->getCurrency($context),
        );

        TaxCalculated::dispatch($taxResult, $amountInCents, $taxClass, $zoneId, $context);

        return $taxResult;
    }

    public function calculateShippingTax(int $shippingAmountInCents, ?string $zoneId = null, array $context = []): TaxResultData
    {
        $context['is_shipping'] = true;
        $taxClass = array_key_exists('shipping_tax_class', $context) ? $context['shipping_tax_class'] : 'standard';

        if (! is_string($taxClass) || mb_trim($taxClass) === '') {
            throw new InvalidArgumentException('Shipping tax class must be a non-empty string.');
        }

        return $this->calculateTax($shippingAmountInCents, $taxClass, $zoneId, $context);
    }

    /**
     * @param  Collection<int, TaxRate>  $rates
     * @param  array<string, mixed>  $context
     * @return Collection<int, TaxRate>
     */
    private function filterCountryRates(Collection $rates, TaxZone $zone, CountryTaxSystemInterface $countrySystem, array $context): Collection
    {
        if ($rates->isEmpty()) {
            return $rates;
        }

        $filtered = $countrySystem->filterRates(
            array_values($rates->map(static fn (TaxRate $rate): CountryTaxRateData => new CountryTaxRateData(
                $rate->id,
                $rate->name,
                $rate->tax_class ?? 'standard',
                $rate->requiredRate(),
                $rate->is_compound,
                $rate->is_shipping,
                $rate->priority,
            ))->values()->all()),
            new CountryTaxZoneData(
                $zone->id,
                $zone->code,
                $zone->country?->iso2,
                $zone->state_id,
                array_values(array_map(static fn (mixed $id): string => (string) $id, $zone->areas->pluck('id')->all())),
            ),
            $context,
        );

        $allowedIds = array_fill_keys(array_map(static fn (CountryTaxRateData $rate): string => $rate->id, $filtered), true);

        return $rates->filter(static fn (TaxRate $rate): bool => isset($allowedIds[$rate->id]))->values();
    }

    /**
     * @param  array<string, mixed>  $context
     * @return Collection<int, TaxRate>
     */
    protected function getRates(string $taxClass, TaxZone $zone, bool $isShipping, array $context, ?TaxCalculationMemo $memo = null): Collection
    {
        $at = $context['calculated_at'] ?? $memo?->effectiveAt();

        if ($at !== null && ! $at instanceof DateTimeInterface) {
            throw new InvalidArgumentException('Tax calculation time must implement DateTimeInterface.');
        }

        $query = TaxRate::query()
            ->where('zone_id', $zone->id)
            ->where('tax_class', $taxClass)
            ->active()
            ->effectiveAt($at)
            ->orderBy('is_compound', 'asc')
            ->orderBy('priority', 'desc')
            ->orderBy('id');

        if ($isShipping) {
            $query->where('is_shipping', true);
        }

        $resolve = static function () use ($context, $query): Collection {
            /** @var Collection<int, TaxRate> $rates */
            $rates = TaxOwnerScope::apply($query, $context)->get();

            return $rates;
        };

        if ($memo === null || $at === null) {
            return $resolve();
        }

        return $memo->rates(
            $this->memoOwnerKey($context, TaxRate::class) . '|' . (TaxOwnerScope::includesGlobal(TaxRate::class) ? 'with-global' : 'owned') . '|' . $zone->id . '|' . $taxClass . '|' . ($isShipping ? 'shipping' : 'items') . '|' . $at->format('U.u'),
            $resolve,
        );
    }

    /**
     * @param  array<string, mixed>  $context
     */
    protected function checkExemption(array $context, ?TaxCalculationMemo $memo = null): ?TaxExemption
    {
        if (! config('tax.features.exemptions.enabled', true)) {
            return null;
        }

        $exemptableId = $context['exemptable_id'] ?? $context['customer_id'] ?? null;
        $exemptableType = $context['exemptable_type'] ?? $context['customer_type'] ?? null;
        $exemptable = $context['exemptable'] ?? $context['customer'] ?? null;

        if ($exemptable instanceof Model) {
            if (($exemptableId !== null && (string) $exemptableId !== (string) $exemptable->getKey())
                || ($exemptableType !== null && ! $this->exemptableTypeMatches($exemptableType, $exemptable))) {
                throw new InvalidArgumentException('Tax exemption identity does not match the supplied model.');
            }

            $exemptableId = $exemptable->getKey();
            $exemptableType = $exemptable->getMorphClass();
        }

        if ($exemptableId === null || $exemptableId === '') {
            return null;
        }

        if (! is_string($exemptableType) || $exemptableType === '') {
            throw new InvalidArgumentException(
                'Tax exemption lookups require an explicit exemptable_type or customer_type.',
            );
        }

        $exemptableClass = Relation::getMorphedModel($exemptableType) ?? $exemptableType;

        if (is_a($exemptableClass, Model::class, true)) {
            $exemptableType = Relation::getMorphAlias($exemptableClass);
        }

        $zoneId = $context['zone_id'] ?? null;
        $at = $context['calculated_at'] ?? null;

        if ($at !== null && ! $at instanceof DateTimeInterface) {
            throw new InvalidArgumentException('Tax calculation time must implement DateTimeInterface.');
        }

        $resolve = static fn (): ?TaxExemption => TaxOwnerScope::apply(TaxExemption::query(), $context)
            ->where('exemptable_id', $exemptableId)
            ->where('exemptable_type', $exemptableType)
            ->active($at)
            ->forZone(is_string($zoneId) ? $zoneId : null)
            ->first();

        if ($memo === null) {
            return $resolve();
        }

        $instant = $at instanceof DateTimeInterface ? $at->format('U.u') : 'none';

        return $memo->exemption(
            $this->memoOwnerKey($context, TaxExemption::class) . '|' . (TaxOwnerScope::includesGlobal(TaxExemption::class) ? 'with-global' : 'owned') . '|' . $exemptableType . '|' . (string) $exemptableId . '|' . (is_string($zoneId) ? $zoneId : 'all') . '|' . $instant,
            $resolve,
        );
    }

    private function exemptableTypeMatches(string $type, Model $model): bool
    {
        $resolved = Relation::getMorphedModel($type) ?? $type;

        return $type === $model->getMorphClass()
            || $resolved === $model::class
            || $resolved === $model->getMorphClass();
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  class-string<Model>  $modelClass
     */
    private function memoOwnerKey(array $context, string $modelClass): string
    {
        $owner = TaxOwnerScope::resolve($context, $modelClass);

        return $owner instanceof Model
            ? $owner->getMorphClass() . ':' . $owner->getKey()
            : 'global';
    }

    /**
     * Unknown zones intentionally produce a non-persisted no-tax result. The
     * nullable identifiers distinguish that result from a configured zone or rate.
     *
     * @param  array<string, mixed>  $context
     */
    protected function createExemptResult(TaxExemption $exemption, ?TaxZone $zone, array $context): TaxResultData
    {
        return new TaxResultData(
            taxAmount: 0,
            rateId: 'exempt',
            rateName: 'Tax Exempt',
            ratePercentage: 0,
            zoneId: $zone?->id,
            zoneName: $zone->name ?? 'Unknown Zone',
            includedInPrice: false,
            exemptionReason: $exemption->reason,
            currency: $this->getCurrency($context),
        );
    }

    /**
     * Unknown zones intentionally produce a documented no-tax default rather
     * than a fabricated TaxZone or TaxRate model.
     *
     * @param  array<string, mixed>  $context
     */
    protected function createZeroResult(?string $zoneId, array $context = [], ?TaxZone $zone = null): TaxResultData
    {
        $zone ??= $this->findZone($zoneId, $context);

        return new TaxResultData(
            taxAmount: 0,
            rateId: null,
            rateName: 'No Tax',
            ratePercentage: 0,
            zoneId: $zone?->id,
            zoneName: $zone->name ?? 'Unknown Zone',
            includedInPrice: false,
            currency: $this->getCurrency($context),
        );
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function findZone(?string $zoneId, array $context): ?TaxZone
    {
        if ($zoneId === null || ! Str::isUuid($zoneId)) {
            return null;
        }

        return TaxOwnerScope::apply(TaxZone::query(), $context)
            ->whereKey($zoneId)
            ->first();
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function getCurrency(array $context = []): string
    {
        $currency = $context['currency'] ?? null;

        if (is_string($currency) && preg_match('/^[A-Z]{3}$/', mb_strtoupper($currency)) === 1) {
            return mb_strtoupper($currency);
        }

        return (string) config('tax.defaults.currency', 'MYR');
    }

    private function isTaxEnabled(): bool
    {
        $settings = $this->getTaxSettings();
        if ($settings) {
            return $settings->enabled;
        }

        return (bool) config('tax.features.enabled', true);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function resolveCountrySystem(TaxZone $zone, array $context, TaxCalculationMemo $memo, ?string $priority): CountryTaxSystemInterface
    {
        $registry = $this->countryRegistry ?? app(TaxCountryRegistry::class);
        $country = $zone->country->iso2 ?? app(ResolveTaxGeography::class)->execute($context, $memo, $priority)?->countryCode;

        return $registry->forCountry($country);
    }

    /**
     * @param  'prices_include_tax'|'shipping_taxable'  $key
     * @param  array<string, mixed>  $context
     */
    private function resolveFlag(string $key, TaxZone $zone, array $context, CountryTaxSystemInterface $system): bool
    {
        if (isset($context[$key])) {
            if (! is_bool($context[$key])) {
                throw new InvalidArgumentException("Tax calculation flag {$key} must be a boolean.");
            }

            return $context[$key];
        }

        if ($zone->{$key} !== null) {
            return $zone->{$key};
        }

        if (! config('tax.countries.use_system_defaults', true)) {
            $system = ($this->countryRegistry ?? app(TaxCountryRegistry::class))->forCountry(null);
        }

        return $key === 'prices_include_tax' ? $system->pricesIncludeTax() : $system->shippingTaxable();
    }

    private function getTaxSettings(): ?TaxSettings
    {
        try {
            return app(TaxSettings::class);
        } catch (Throwable) {
            return null;
        }
    }
}
