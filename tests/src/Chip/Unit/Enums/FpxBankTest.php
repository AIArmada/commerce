<?php

declare(strict_types=1);

use AIArmada\Chip\Enums\FpxBank;

it('resolves FPX bank codes case-insensitively and rejects unknown codes', function (): void {
    expect(FpxBank::fromCode('MB2U0227'))->toBe(FpxBank::MAYBANK2U)
        ->and(FpxBank::fromCode('mb2u0227'))->toBe(FpxBank::MAYBANK2U)
        ->and(FpxBank::fromCode('Mb2U0227'))->toBe(FpxBank::MAYBANK2U)
        ->and(FpxBank::fromCode('INVALID'))->toBeNull();
});
