<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Attribution\Api\AttributionDecision;
use Carbon\CarbonImmutable;

test('canonical attribution resolves competing touches and abstains when neither exists', function (): void {
    $first = CarbonImmutable::parse('2026-10-17T00:00:00+00:00');
    $second = $first->addMinute();

    expect(AttributionDecision::resolve($first, $second, true)->winner)->toBe('network')
        ->and(AttributionDecision::resolve($second, $first, true)->winner)->toBe('engine')
        ->and(AttributionDecision::resolve($first, $first, true)->winner)->toBe('engine')
        ->and(AttributionDecision::resolve(null, $first, true)->winner)->toBe('network')
        ->and(AttributionDecision::resolve($first, null, false)->reason)->toBe('engine_alone')
        ->and(AttributionDecision::resolve(null, null, true)->winner)->toBeNull();
});
