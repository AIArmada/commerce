<?php

declare(strict_types=1);

namespace AIArmada\Tax\Countries\Systems;

use AIArmada\Tax\Contracts\GrossTaxBasisInterface;
use AIArmada\Tax\Countries\DataCountryTaxSystem;
use AIArmada\Tax\Data\CountryTaxRateData;
use AIArmada\Tax\Data\CountryTaxZoneData;
use DateTimeInterface;
use InvalidArgumentException;

final class BoliviaTaxSystem extends DataCountryTaxSystem implements GrossTaxBasisInterface
{
    public function __construct()
    {
        parent::__construct('BO', [
            'name' => 'Bolivia VAT',
            'type' => 'vat',
            'currency' => 'BOB',
            'tax_id_label' => 'NIT',
            'prices_include_tax' => true,
            'shipping_taxable' => true,
            'rates' => ['standard' => 1300, 'zero' => 0, 'exempt' => 0],
        ]);
    }

    /**
     * Require an explicit verified regime. Law 1733 does not take effect
     * until the first day of the month after its implementing decree.
     *
     * @param  array<string, mixed>  $context
     */
    public function usesGrossTaxBasis(string $taxClass, array $context): bool
    {
        if (in_array($taxClass, ['zero', 'exempt'], true)) {
            return false;
        }

        $basis = $context['bolivia_vat_basis'] ?? null;

        if ($basis === 'gross') {
            return true;
        }

        if ($basis !== 'net') {
            throw new InvalidArgumentException('Bolivia VAT requires an explicitly verified gross or net tax basis.');
        }

        $effectiveFrom = $context['bolivia_net_vat_effective_from'] ?? null;
        $calculatedAt = $context['calculated_at'] ?? null;

        if (! $effectiveFrom instanceof DateTimeInterface || ! $calculatedAt instanceof DateTimeInterface || $calculatedAt < $effectiveFrom) {
            throw new InvalidArgumentException('Bolivia net VAT requires the verified effective date of the implementing decree.');
        }

        return false;
    }

    /**
     * @param  list<CountryTaxRateData>  $rates
     * @param  array<string, mixed>  $context
     * @return list<CountryTaxRateData>
     */
    public function filterRates(array $rates, CountryTaxZoneData $zone, array $context): array
    {
        if (count($rates) !== 1 || $rates[0]->isCompound) {
            throw new InvalidArgumentException('Bolivia VAT requires a single non-compound rate.');
        }

        if (in_array($rates[0]->taxClass, ['zero', 'exempt'], true) && (float) $rates[0]->rate !== 0.0) {
            throw new InvalidArgumentException('Bolivia zero or exempt tax classes must have a zero rate.');
        }

        return $rates;
    }
}
