<?php

declare(strict_types=1);

use AIArmada\Checkout\Contracts\DiscountProvider;
use AIArmada\Checkout\Data\DiscountCommitment;
use AIArmada\Checkout\Data\DiscountProposal;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Steps\ApplyDiscountsStep;

it('compensates only the session that owns the discount commitment', function (): void {
    $provider = new class implements DiscountProvider
    {
        public array $released = [];

        public function providerKey(): string
        {
            return 'test';
        }

        public function evaluate(CheckoutSession $session, array $discountData): array
        {
            return [new DiscountProposal('test', $session->id, 100)];
        }

        public function commit(CheckoutSession $session, array $accepted): array
        {
            return ['test:' . $session->id => new DiscountCommitment('test', $session->id, 100, $session->id)];
        }

        public function release(CheckoutSession $session, array $commitments): void
        {
            foreach ($commitments as $commitment) {
                $this->released[] = [$session->id, $commitment->reservationToken];
            }
        }
    };

    $first = CheckoutSession::forceCreate(['cart_id' => 'discount-isolation-first', 'subtotal' => 1000, 'grand_total' => 1000]);
    $second = CheckoutSession::forceCreate(['cart_id' => 'discount-isolation-second', 'subtotal' => 1000, 'grand_total' => 1000]);
    $step = new ApplyDiscountsStep(promotionsAdapter: $provider);

    $step->handle($first);
    $step->handle($second);
    $step->compensate($first);
    $step->compensate($second);

    expect($provider->released)->toBe([
        [$first->id, $first->id],
        [$second->id, $second->id],
    ]);
});
