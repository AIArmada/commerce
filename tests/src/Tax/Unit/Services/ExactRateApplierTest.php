<?php

declare(strict_types=1);

use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Services\RateApplier\GrossRateApplier;
use AIArmada\Tax\Services\RateApplier\StandardRateApplier;
use Illuminate\Database\Eloquent\Collection;

it('rounds exact half-minor-unit tax away from zero', function (int $amount, int $rate, int $expected): void {
    $rates = new Collection([new TaxRate([
        'name' => 'Tax',
        'rate' => $rate,
        'is_compound' => false,
    ])]);

    expect((new StandardRateApplier(true))->apply($amount, $rates, false)['total'])->toBe($expected)
        ->and((new StandardRateApplier(false))->apply($amount, $rates, false)['total'])->toBe($expected)
        ->and((new GrossRateApplier)->apply($amount, $rates, true)['total'])->toBe($expected);
})->with([
    [100, 1450, 15],
    [50, 2900, 15],
    [-100, 1450, -15],
    [-50, 2900, -15],
]);
