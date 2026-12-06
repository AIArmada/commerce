<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Addressing\Geography\Postal\PostalCsvSamples;

it('imports sampled postcodes without failures (shard 16 of 16)', function (string $countryCode, string $codesPath, string $linksPath): void {
    $country = $this->seedCountry($countryCode);

    PostalCsvSamples::importSample($country, $countryCode, $codesPath, $linksPath);
})->with(PostalCsvSamples::datasetsForShard(15, 16));
