<?php

declare(strict_types=1);

use AIArmada\Affiliates\Data\PayoutResult;

test('PayoutResult can be created with success and external reference', function (): void {
    $result = PayoutResult::success('TXN_12345', ['provider' => 'paypal']);

    expect($result->success)->toBeTrue();
    expect($result->externalReference)->toBe('TXN_12345');
    expect($result->failureReason)->toBeNull();
    expect($result->failureCode)->toBeNull();
    expect($result->metadata)->toBe(['provider' => 'paypal']);
    expect($result->isSuccess())->toBeTrue();
    expect($result->isPending())->toBeFalse();
    expect($result->getStatus())->toBe('completed');
});

test('PayoutResult can be created with failure', function (): void {
    $result = PayoutResult::failure('Insufficient funds', 'INSUFFICIENT_FUNDS');

    expect($result->success)->toBeFalse();
    expect($result->externalReference)->toBeNull();
    expect($result->failureReason)->toBe('Insufficient funds');
    expect($result->failureCode)->toBe('INSUFFICIENT_FUNDS');
    expect($result->metadata)->toBe([]);
    expect($result->isSuccess())->toBeFalse();
    expect($result->isPending())->toBeFalse();
    expect($result->getStatus())->toBe('failed');
});

test('PayoutResult can be created as pending', function (): void {
    $result = PayoutResult::pending('TXN_PENDING_123', ['estimated_arrival' => '2024-01-20']);

    expect($result->success)->toBeTrue();
    expect($result->externalReference)->toBe('TXN_PENDING_123');
    expect($result->metadata['status'])->toBe('pending');
    expect($result->metadata['estimated_arrival'])->toBe('2024-01-20');
    expect($result->isPending())->toBeTrue();
    expect($result->getStatus())->toBe('pending');
});

test('PayoutResult can be created via constructor directly', function (): void {
    $result = new PayoutResult(
        success: true,
        externalReference: 'DIRECT_123',
        failureReason: null,
        failureCode: null,
        metadata: ['source' => 'test']
    );

    expect($result->success)->toBeTrue();
    expect($result->externalReference)->toBe('DIRECT_123');
    expect($result->metadata)->toBe(['source' => 'test']);
});

test('PayoutResult failure without code works', function (): void {
    $result = PayoutResult::failure('Generic error');

    expect($result->success)->toBeFalse();
    expect($result->failureReason)->toBe('Generic error');
    expect($result->failureCode)->toBeNull();
});
