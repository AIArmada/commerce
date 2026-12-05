<?php

declare(strict_types=1);

use AIArmada\Chip\Enums\EWallet;

describe('EWallet Enum', function (): void {
    it('resolves wallet codes case-insensitively and rejects unknown codes', function (): void {
        expect(EWallet::fromCode('GrabPay'))->toBe(EWallet::GRABPAY)
            ->and(EWallet::fromCode('grabpay'))->toBe(EWallet::GRABPAY)
            ->and(EWallet::fromCode('GRABPAY'))->toBe(EWallet::GRABPAY)
            ->and(EWallet::fromCode('INVALID'))->toBeNull();
    });

    it('resolves preferred values case-insensitively and rejects unknown values', function (): void {
        expect(EWallet::fromPreferred('razer_grabpay'))->toBe(EWallet::GRABPAY)
            ->and(EWallet::fromPreferred('RAZER_GRABPAY'))->toBe(EWallet::GRABPAY)
            ->and(EWallet::fromPreferred('Shopee_Pay'))->toBe(EWallet::SHOPEEPAY)
            ->and(EWallet::fromPreferred('invalid_wallet'))->toBeNull();
    });

    it('builds razer URL params with a bank code', function (): void {
        expect(EWallet::GRABPAY->urlParams())->toBe([
            'preferred' => 'razer_grabpay',
            'razer_bank_code' => 'GrabPay',
        ])->and(EWallet::ATOME->urlParams())->toBe([
            'preferred' => 'razer_atome',
            'razer_bank_code' => 'Atome',
        ]);
    });

    it('builds ShopeePay URL params without a bank code', function (): void {
        expect(EWallet::SHOPEEPAY->urlParams())->toBe(['preferred' => 'shopee_pay']);
    });

    it('maps Atome through every accessor', function (): void {
        expect(EWallet::ATOME->preferred())->toBe('razer_atome')
            ->and(EWallet::ATOME->label())->toBe('Atome')
            ->and(EWallet::fromPreferred('razer_atome'))->toBe(EWallet::ATOME)
            ->and(EWallet::fromCode('Atome'))->toBe(EWallet::ATOME);
    });

    it('reports a null code for ShopeePay in the array form', function (): void {
        $wallets = EWallet::toArray();

        expect($wallets['SHOPEEPAY']['code'])->toBeNull()
            ->and($wallets['SHOPEEPAY']['preferred'])->toBe('shopee_pay')
            ->and($wallets['ATOME']['code'])->toBe('Atome');
    });

});
