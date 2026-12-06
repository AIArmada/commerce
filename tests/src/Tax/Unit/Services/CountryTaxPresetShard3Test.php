<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Tax\CountryTaxPresetAssertions;

it('installs and calculates expanded consumption tax presets from canonical geography', function (string $code, string $currency, int $rate): void {
    CountryTaxPresetAssertions::verify($code, $currency, $rate);
})->with([
    ['TT', 'TTD', 1250],
    ['VE', 'VES', 1600],
    ['NC', 'XPF', 1100],
    ['KW', 'KWD', 0],
    ['BM', 'BMD', 0],
    ['KY', 'KYD', 0],
    ['GI', 'GIP', 0],
    ['GL', 'DKK', 0],
    ['MO', 'MOP', 0],
    ['FJ', 'FJD', 1250],
    ['DZ', 'DZD', 1900],
    ['MV', 'MVR', 800],
    ['RU', 'RUB', 2200],
    ['AG', 'XCD', 1700],
    ['BZ', 'BZD', 1250],
    ['BJ', 'XOF', 1800],
    ['BF', 'XOF', 1800],
    ['BI', 'BIF', 1800],
    ['CG', 'XAF', 1890],
    ['CK', 'NZD', 1500],
    ['FO', 'DKK', 2500],
    ['GD', 'XCD', 1500],
    ['GG', 'GBP', 0],
    ['GH', 'GHS', 2000],
    ['KG', 'KGS', 1200],
    ['LY', 'LYD', 0],
    ['MW', 'MWK', 1750],
    ['ML', 'XOF', 1800],
    ['NE', 'XOF', 1900],
    ['PW', 'USD', 1000],
    ['PR', 'USD', 1150],
    ['SC', 'SCR', 1500],
    ['SL', 'SLE', 1500],
    ['SR', 'SRD', 1000],
    ['TG', 'XOF', 1800],
    ['TO', 'TOP', 1500],
]);
