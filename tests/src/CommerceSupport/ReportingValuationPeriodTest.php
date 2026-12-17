<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\ReportingValuationPeriod;
use Carbon\CarbonImmutable;

test('reporting separates the observation cutoff from the historical valuation date across month boundaries', function (): void {
    $now = CarbonImmutable::parse('2026-04-01 00:05:00', 'Asia/Kuala_Lumpur');
    $this->travelTo($now);
    $closed = $now->subDay()->endOfDay();
    $historical = ReportingValuationPeriod::endingAt($closed);
    $current = ReportingValuationPeriod::endingAt($now->endOfMonth());
    $partial = ReportingValuationPeriod::endingAt($now->subMinute());

    expect($historical->observedUntil->equalTo($closed))->toBeTrue()
        ->and($historical->valuationDate?->equalTo($closed))->toBeTrue()
        ->and($current->observedUntil->equalTo($now))->toBeTrue()
        ->and($current->valuationDate)->toBeNull()
        ->and($partial->observedUntil->equalTo($now->subMinute()))->toBeTrue()
        ->and($partial->valuationDate)->toBeNull();
});
