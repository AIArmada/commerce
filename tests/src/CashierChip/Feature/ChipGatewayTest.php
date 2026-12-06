<?php

declare(strict_types=1);

use AIArmada\Cashier\Contracts\BillableContract;
use AIArmada\Cashier\Drivers\ChipGateway;
use AIArmada\Commerce\Tests\CashierChip\CashierChipTestCase;

uses(CashierChipTestCase::class);

beforeEach(function (): void {
    $this->gateway = new ChipGateway;

    $this->billable = Mockery::mock(BillableContract::class);
});

describe('customerPortalUrl', function (): void {
    it('rejects external URLs and preserves relative and same-host URLs', function (): void {
        $appUrl = (string) config('app.url');

        expect($this->gateway->customerPortalUrl($this->billable, 'https://example.com/dashboard'))->toBe(url('/'))
            ->and($this->gateway->customerPortalUrl($this->billable, '/dashboard'))->toBe('/dashboard')
            ->and($this->gateway->customerPortalUrl($this->billable, $appUrl . '/dashboard'))->toBe($appUrl . '/dashboard');
    });

    it('returns billing panel route when it exists', function (): void {
        $router = app('router');
        $router->get('/billing', fn () => 'billing')
            ->name('filament.billing.pages.dashboard');

        $router->getRoutes()->refreshNameLookups();

        $returnUrl = 'https://example.com/dashboard';

        $url = $this->gateway->customerPortalUrl($this->billable, $returnUrl);

        expect($url)->toContain('billing');
    });

    it('uses custom panels only when allow-listed', function (): void {
        $router = app('router');
        $router->get('/customer-portal', fn () => 'portal')
            ->name('filament.customer.pages.dashboard');

        $router->getRoutes()->refreshNameLookups();

        expect($this->gateway->customerPortalUrl($this->billable, '/dashboard', [
            'panel' => 'customer',
        ]))->toBe('/dashboard');

        config()->set('cashier.portal.allowed_panels', ['billing', 'customer']);

        expect($this->gateway->customerPortalUrl($this->billable, '/dashboard', [
            'panel' => 'customer',
        ]))->toContain('customer-portal');
    });
});
