<?php

declare(strict_types=1);

namespace AIArmada\Tax\Countries\Systems;

use AIArmada\Tax\Countries\BaseCountryTaxSystem;
use AIArmada\Tax\Data\TaxSystemType;
use AIArmada\Tax\Settings\TaxSettings;
use Throwable;

final class GenericCountryTaxSystem extends BaseCountryTaxSystem
{
    public function countryCode(): string
    {
        return '*';
    }

    public function name(): string
    {
        return 'Generic';
    }

    public function type(): TaxSystemType
    {
        return TaxSystemType::Unspecified;
    }

    public function currency(): string
    {
        return (string) config('tax.defaults.currency', 'MYR');
    }

    public function taxIdLabel(): string
    {
        return $this->settings()?->taxIdLabel ?? (string) config('tax.defaults.tax_id_label', 'Tax ID');
    }

    public function pricesIncludeTax(): bool
    {
        return $this->settings()?->pricesIncludeTax ?? (bool) config('tax.defaults.prices_include_tax', false);
    }

    public function shippingTaxable(): bool
    {
        return $this->settings()?->shippingTaxable ?? (bool) config('tax.defaults.calculate_tax_on_shipping', true);
    }

    private function settings(): ?TaxSettings
    {
        try {
            return app(TaxSettings::class);
        } catch (Throwable) {
            return null;
        }
    }
}
