<?php

declare(strict_types=1);

namespace Tests\Unit\Vouchers;

use AIArmada\Vouchers\Stacking\StackingDecision;

describe('StackingDecision', function (): void {
    it('can create an allowed decision', function (): void {
        $decision = StackingDecision::allow();

        expect($decision->allowed)->toBeTrue();
        expect($decision->isAllowed())->toBeTrue();
        expect($decision->isDenied())->toBeFalse();
        expect($decision->reason)->toBeNull();
        expect($decision->conflictsWith)->toBeNull();
    });

    it('denies stacking and serializes the reason', function (): void {
        $decision = StackingDecision::deny('Maximum vouchers exceeded');

        expect($decision->allowed)->toBeFalse()
            ->and($decision->isAllowed())->toBeFalse()
            ->and($decision->isDenied())->toBeTrue()
            ->and($decision->reason)->toBe('Maximum vouchers exceeded')
            ->and($decision->getReason())->toBe('Maximum vouchers exceeded');

        $array = $decision->toArray();

        expect($array['allowed'])->toBeFalse()
            ->and($array['reason'])->toBe('Maximum vouchers exceeded')
            ->and($array['conflicts_with'])->toBeNull()
            ->and($array['suggested_replacement'])->toBeNull();
    });
});
