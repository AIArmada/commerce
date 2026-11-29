<?php

declare(strict_types=1);

namespace AIArmada\Tax\Enums;

enum TaxSystemType: string
{
    case Vat = 'vat';
    case Gst = 'gst';
    case Sst = 'sst';
    case SalesTax = 'sales_tax';
    case ConsumptionTax = 'consumption_tax';
    case None = 'none';

    public function label(): string
    {
        return match ($this) {
            self::Vat => 'VAT',
            self::Gst => 'GST',
            self::Sst => 'SST',
            self::SalesTax => 'Sales Tax',
            self::ConsumptionTax => 'Consumption Tax',
            self::None => 'None',
        };
    }
}
