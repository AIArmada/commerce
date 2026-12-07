<?php

declare(strict_types=1);

use AIArmada\Addressing\Geography\Philippines\PhilippinesGeographyProvider;

it('persists the entire Philippine hierarchy and provider metadata in PostgreSQL', function (): void {
    expect($this->seedProviderConsistently(PhilippinesGeographyProvider::class, fullScale: true))->toBe([]);
})->group('geography-full-scale');
