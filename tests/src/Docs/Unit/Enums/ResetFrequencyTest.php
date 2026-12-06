<?php

declare(strict_types=1);

use AIArmada\Docs\Enums\ResetFrequency;
use Carbon\CarbonImmutable;

test('reset frequencies return the correct period keys', function (): void {
    CarbonImmutable::setTestNow('2024-06-15 10:30:00');

    try {
        expect(ResetFrequency::Daily->getCurrentPeriodKey())->toBe('2024-06-15')
            ->and(ResetFrequency::Monthly->getCurrentPeriodKey())->toBe('2024-06')
            ->and(ResetFrequency::Yearly->getCurrentPeriodKey())->toBe('2024');
    } finally {
        CarbonImmutable::setTestNow();
    }
});
