<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Tax\CountryTaxPresetAssertions;

it('installs and calculates expanded consumption tax presets from canonical geography', function (string $code, string $currency, int $rate): void {
    CountryTaxPresetAssertions::verify($code, $currency, $rate);
})->with([
    ['AL', 'ALL', 2000],
    ['BA', 'BAM', 1700],
    ['IS', 'ISK', 2400],
    ['LI', 'CHF', 810],
    ['MD', 'MDL', 2000],
    ['ME', 'EUR', 2100],
    ['MK', 'MKD', 1800],
    ['RS', 'RSD', 2000],
    ['TR', 'TRY', 2000],
    ['UA', 'UAH', 2000],
    ['XK', 'EUR', 1800],
    ['AM', 'AMD', 2000],
    ['AZ', 'AZN', 1800],
    ['GE', 'GEL', 1800],
    ['KZ', 'KZT', 1600],
    ['UZ', 'UZS', 1200],
    ['CN', 'CNY', 1300],
    ['BD', 'BDT', 1500],
    ['MN', 'MNT', 1000],
    ['KE', 'KES', 1600],
    ['NG', 'NGN', 750],
    ['RW', 'RWF', 1800],
    ['UG', 'UGX', 1800],
    ['ZM', 'ZMW', 1600],
    ['MA', 'MAD', 2000],
    ['TN', 'TND', 1900],
    ['CR', 'CRC', 1300],
    ['PY', 'PYG', 1000],
    ['NI', 'NIO', 1500],
    ['BS', 'BSD', 1000],
    ['BB', 'BBD', 1750],
    ['BN', 'BND', 0],
    ['HK', 'HKD', 0],
    ['QA', 'QAR', 0],
    ['AD', 'EUR', 450],
    ['NP', 'NPR', 1300],
]);
