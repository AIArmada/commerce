<?php

declare(strict_types=1);

use AIArmada\Promotions\Enums\PromotionType;

it('formats percentage and fixed discount values', function (): void {
    expect(PromotionType::Percentage->formatValue(20))->toBe('20%')
        ->and(PromotionType::Percentage->formatValue(10))->toBe('10%')
        ->and(PromotionType::Percentage->formatValue(0))->toBe('0%')
        ->and(PromotionType::Fixed->formatValue(1000))->toBe('$10.00')
        ->and(PromotionType::Fixed->formatValue(2500))->toBe('$25.00')
        ->and(PromotionType::Fixed->formatValue(99))->toBe('$0.99');
});
