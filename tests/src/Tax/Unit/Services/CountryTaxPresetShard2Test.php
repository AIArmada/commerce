<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Tax\CountryTaxPresetAssertions;

it('installs and calculates expanded consumption tax presets from canonical geography', function (string $code, string $currency, int $rate): void {
    CountryTaxPresetAssertions::verify($code, $currency, $rate);
})->with([
    ['LK', 'LKR', 1800],
    ['BY', 'BYN', 2000],
    ['AO', 'AOA', 1400],
    ['BW', 'BWP', 1400],
    ['CV', 'CVE', 1500],
    ['CM', 'XAF', 1925],
    ['CD', 'CDF', 1600],
    ['CI', 'XOF', 1800],
    ['MU', 'MUR', 1500],
    ['NA', 'NAD', 1500],
    ['SN', 'XOF', 1800],
    ['MZ', 'MZN', 1600],
    ['MG', 'MGA', 2000],
    ['MR', 'MRU', 1600],
    ['PG', 'PGK', 1000],
    ['JM', 'JMD', 1500],
    ['LB', 'LBP', 1100],
    ['TD', 'XAF', 1800],
    ['DO', 'DOP', 1800],
    ['EC', 'USD', 1500],
    ['EG', 'EGP', 1400],
    ['SV', 'USD', 1300],
    ['GQ', 'XAF', 1500],
    ['SZ', 'SZL', 1500],
    ['ET', 'ETB', 1500],
    ['GA', 'XAF', 1800],
    ['GT', 'GTQ', 1200],
    ['GY', 'GYD', 1400],
    ['HN', 'HNL', 1500],
    ['IM', 'GBP', 2000],
    ['JE', 'GBP', 500],
    ['JO', 'JOD', 1600],
    ['MM', 'MMK', 500],
    ['PA', 'PAB', 700],
    ['PS', 'ILS', 1600],
    ['LC', 'XCD', 1250],
]);
