<?php

declare(strict_types=1);

namespace AIArmada\Checkout\States;

use Spatie\ModelStates\State;
use Spatie\ModelStates\StateConfig;

abstract class CheckoutState extends State
{
    abstract public function color(): string;

    abstract public function icon(): string;

    abstract public function label(): string;

    final public static function config(): StateConfig
    {
        return parent::config()
            ->default(Pending::class)
            ->allowTransition(Pending::class, Processing::class)
            ->allowTransition(Pending::class, PaymentFailed::class)
            ->allowTransition(Pending::class, Cancelled::class)
            ->allowTransition(Pending::class, Expired::class)
            ->allowTransition(Processing::class, AwaitingPayment::class)
            ->allowTransition(Processing::class, PaymentProcessing::class)
            ->allowTransition(Processing::class, PaymentFailed::class)
            ->allowTransition(Processing::class, Completed::class)
            ->allowTransition(Processing::class, Cancelled::class)
            ->allowTransition(Processing::class, Expired::class)
            ->allowTransition(AwaitingPayment::class, Processing::class)
            ->allowTransition(AwaitingPayment::class, PaymentProcessing::class)
            ->allowTransition(AwaitingPayment::class, PaymentFailed::class)
            ->allowTransition(AwaitingPayment::class, Completed::class)
            ->allowTransition(AwaitingPayment::class, Cancelled::class)
            ->allowTransition(AwaitingPayment::class, Expired::class)
            ->allowTransition(PaymentProcessing::class, Processing::class)
            ->allowTransition(PaymentProcessing::class, AwaitingPayment::class)
            ->allowTransition(PaymentProcessing::class, Completed::class)
            ->allowTransition(PaymentProcessing::class, PaymentFailed::class)
            ->allowTransition(PaymentFailed::class, Processing::class)
            ->allowTransition(PaymentFailed::class, AwaitingPayment::class)
            ->allowTransition(PaymentFailed::class, PaymentProcessing::class)
            ->allowTransition(PaymentFailed::class, Cancelled::class);
    }

    public function canCancel(): bool
    {
        return false;
    }

    public function canModify(): bool
    {
        return false;
    }

    public function canRetryPayment(): bool
    {
        return false;
    }

    public function isTerminal(): bool
    {
        return false;
    }

    final public function name(): string
    {
        return $this->getValue();
    }

    /**
     * Determine whether the current state matches the given class.
     *
     * @param  class-string<CheckoutState>  $stateClass
     */
    final public function is(string $stateClass): bool
    {
        return $this instanceof $stateClass;
    }
}
