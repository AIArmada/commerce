<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Data\CommercialEventIdentity;

test('commercial event identity is bounded and scoped to merchant and event type', function (): void {
    $reference = str_repeat('order:', 20);
    $key = CommercialEventIdentity::key('merchant-a', $reference, 'purchase');

    expect($key)->toHaveLength(68)
        ->and(CommercialEventIdentity::key('merchant-a', $reference, 'purchase'))->toBe($key)
        ->and(CommercialEventIdentity::key('merchant-b', $reference, 'purchase'))->not->toBe($key)
        ->and(CommercialEventIdentity::key('merchant-a', $reference, 'signup'))->not->toBe($key);
});
