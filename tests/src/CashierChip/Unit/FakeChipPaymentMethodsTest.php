<?php

declare(strict_types=1);

use AIArmada\CashierChip\Testing\FakeChipClient;
use AIArmada\CashierChip\Testing\FakeChipCollectService;
use AIArmada\Commerce\Tests\CashierChip\CashierChipTestCase;

uses(CashierChipTestCase::class);

it('returns the CHIP payment methods response from both test doubles', function (): void {
    $client = new FakeChipClient;
    $service = new FakeChipCollectService($client);

    $expected = [
        'available_payment_methods' => ['fpx', 'visa', 'mastercard'],
        'names' => [
            'fpx' => 'FPX Online Banking',
            'visa' => 'Visa',
            'mastercard' => 'Mastercard',
        ],
    ];

    expect($client->getPaymentMethods())->toBe($expected)
        ->and($service->getPaymentMethods())->toBe($expected);
});
