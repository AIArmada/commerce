<?php

declare(strict_types=1);

namespace AIArmada\Orders\States;

use Spatie\ModelStates\State;
use Spatie\ModelStates\StateConfig;

abstract class OrderStatus extends State
{
    abstract public function color(): string;

    abstract public function icon(): string;

    abstract public function label(): string;

    final public static function config(): StateConfig
    {
        return parent::config()
            ->default(self::resolveDefaultStateClass())
            ->allowTransition(Created::class, PendingPayment::class)
            ->allowTransition(Created::class, Canceled::class)
            ->allowTransition(Created::class, Processing::class)
            ->allowTransition(PendingPayment::class, Processing::class)
            ->allowTransition(PendingPayment::class, Canceled::class)
            ->allowTransition(PendingPayment::class, PaymentFailed::class)
            ->allowTransition(Processing::class, OnHold::class)
            ->allowTransition(Processing::class, Fraud::class)
            ->allowTransition(Processing::class, Shipped::class)
            ->allowTransition(Processing::class, Completed::class)
            ->allowTransition(Processing::class, Canceled::class)
            ->allowTransition(Processing::class, Refunded::class)
            ->allowTransition(OnHold::class, Processing::class)
            ->allowTransition(OnHold::class, Canceled::class)
            ->allowTransition(Shipped::class, Delivered::class)
            ->allowTransition(Shipped::class, Returned::class)
            ->allowTransition(Shipped::class, Refunded::class)
            ->allowTransition(Delivered::class, Completed::class)
            ->allowTransition(Delivered::class, Returned::class)
            ->allowTransition(Delivered::class, Refunded::class)
            ->allowTransition(Completed::class, Refunded::class)
            ->allowTransition(Canceled::class, Refunded::class)
            ->allowTransition(Returned::class, Refunded::class);
    }

    public function canCancel(): bool
    {
        return false;
    }

    public function canRefund(): bool
    {
        return false;
    }

    public function canReceivePayment(): bool
    {
        return false;
    }

    public function canModify(): bool
    {
        return false;
    }

    public function isFinal(): bool
    {
        return false;
    }

    public function name(): string
    {
        return $this->getValue();
    }

    /**
     * @return class-string<OrderStatus>
     */
    private static function resolveDefaultStateClass(): string
    {
        return Created::class;
    }
}
