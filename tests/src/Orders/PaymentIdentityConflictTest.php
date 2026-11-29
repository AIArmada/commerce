<?php

declare(strict_types=1);

use AIArmada\Orders\Exceptions\PaymentIdentityConflict;
use AIArmada\Orders\Models\OrderPayment;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;

it('converts a raced identity write into a domain exception', function (): void {
    $payment = new OrderPayment([
        'gateway' => 'stripe',
        'transaction_id' => 'txn_race',
    ]);

    $convert = new ReflectionMethod(OrderPayment::class, 'convertIdentityConflict');

    $duplicate = new UniqueConstraintViolationException('testing', 'insert into order_payments', [], new Exception('duplicate', 23000));

    expect(fn () => $convert->invoke($payment, $duplicate))
        ->toThrow(PaymentIdentityConflict::class, 'already exists');

    $other = new QueryException('testing', 'insert into order_payments', [], new Exception('foreign key violation', 23000));

    expect(fn () => $convert->invoke($payment, $other))
        ->toThrow(QueryException::class);
});
