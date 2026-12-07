<?php

declare(strict_types=1);

use AIArmada\Events\Features\Commerce\Api\AdmissionCheckoutRequest;

it('binds checkout replay to the complete normalized intent', function (): void {
    $a = new AdmissionCheckoutRequest(1, [['name' => 'Test', 'email' => 'test@example.com']], ['accepted' => true], ' sale ', ' key ');
    $b = new AdmissionCheckoutRequest(1, [['email' => 'test@example.com', 'name' => 'Test']], ['accepted' => true], 'SALE', 'key');
    $changed = new AdmissionCheckoutRequest(1, [['name' => 'Other', 'email' => 'test@example.com']], ['accepted' => true], 'SALE', 'key');

    expect($a->discountCode)->toBe('SALE')
        ->and($a->idempotencyKey)->toBe('key')
        ->and($a->fingerprint('event', 'ticket', 'MYR'))->toBe($b->fingerprint('event', 'ticket', 'MYR'))
        ->and($a->fingerprint('event', 'ticket', 'MYR'))->not->toBe($changed->fingerprint('event', 'ticket', 'MYR'))
        ->and($a->fingerprint('event', 'ticket', 'MYR'))->not->toBe($a->fingerprint('event', 'ticket', 'USD'));
});

it('rejects quantity and idempotency key conflicts before changing a cart', function (): void {
    expect(fn () => new AdmissionCheckoutRequest(2, [['name' => 'Test']]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new AdmissionCheckoutRequest(1, [['name' => 'Test']], idempotencyKey: ' '))->toThrow(InvalidArgumentException::class);
});
