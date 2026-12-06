<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Tax\CountryTaxPresetAssertions;

it('installs and calculates expanded consumption tax presets from canonical geography', function (string $code, string $currency, int $rate): void {
    CountryTaxPresetAssertions::verify($code, $currency, $rate);
})->with([
    ['VC', 'XCD', 1600],
    ['VU', 'VUV', 1500],
    ['WS', 'WST', 1500],
    ['ZW', 'ZWG', 1550],
    ['BT', 'BTN', 500],
    ['AI', 'XCD', 1300],
    ['CF', 'XAF', 1900],
    ['DJ', 'DJF', 1000],
    ['DM', 'XCD', 1500],
    ['GM', 'GMD', 1500],
    ['GN', 'GNF', 1800],
    ['GW', 'XOF', 1900],
    ['GP', 'EUR', 850],
    ['MQ', 'EUR', 850],
    ['RE', 'EUR', 850],
    ['PF', 'XPF', 1600],
    ['KI', 'AUD', 1250],
    ['NU', 'NZD', 1250],
    ['NR', 'AUD', 0],
    ['KN', 'XCD', 1700],
    ['MC', 'EUR', 2000],
    ['CW', 'XCG', 600],
    ['AX', 'EUR', 2550],
    ['AW', 'AWG', 700],
    ['HT', 'HTG', 1000],
    ['LS', 'LSL', 1500],
    ['ST', 'STN', 1500],
    ['SX', 'XCG', 500],
    ['FK', 'FKP', 0],
    ['SD', 'SDG', 1700],
    ['TM', 'TMT', 1500],
    ['TV', 'AUD', 700],
    ['VG', 'USD', 0],
    ['YE', 'YER', 500],
    ['KM', 'KMF', 1000],
    ['MF', 'EUR', 400],
]);
