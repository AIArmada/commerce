<?php

declare(strict_types=1);

use AIArmada\Cashier\CashierServiceProvider;
use AIArmada\CashierChip\Billing\Cashier as CashierChip;
use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription as ChipSubscription;
use AIArmada\Commerce\Tests\FilamentCashier\Fixtures\ChipBillableUser;
use AIArmada\FilamentCashier\CustomerPortal\Pages\ManagePaymentMethods;
use AIArmada\FilamentCashier\CustomerPortal\Pages\ViewInvoices;
use AIArmada\FilamentCashier\CustomerPortal\Widgets\PaymentMethodsPreviewWidget;
use AIArmada\FilamentCashier\CustomerPortal\Widgets\RecentInvoicesWidget;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;

beforeEach(function (): void {
    app()->register(CashierServiceProvider::class);
    config()->set('cashier.gateways', [
        'chip' => [
            'driver' => 'chip',
            'label' => 'CHIP',
            'icon' => 'heroicon-o-cube',
            'color' => 'emerald',
            'dashboard_url' => 'https://gate.chip-in.asia',
        ],
    ]);
});

it('formats and returns customer portal invoices and payment methods when CHIP is available', function (): void {
    CashierChip::useSubscriptionModel(ChipSubscription::class);

    $user = ChipBillableUser::query()->create([
        'name' => 'Portal User',
        'email' => 'portal-invoices@example.com',
        'password' => bcrypt('secret'),
    ]);

    Auth::guard()->setUser($user);

    $page = app(ViewInvoices::class);
    $invoices = $page->getInvoices();
    expect($invoices)->toHaveCount(2);
    expect($invoices->first())->toHaveKeys(['id', 'gateway', 'number', 'amount', 'date', 'status', 'download_url']);

    $recentWidget = app(RecentInvoicesWidget::class);
    $recent = $recentWidget->getRecentInvoices();
    expect($recent)->toHaveCount(2);
    expect($recent->first())->toHaveKeys(['id', 'gateway', 'amount', 'date', 'status']);

    $previewWidget = app(PaymentMethodsPreviewWidget::class);
    expect($previewWidget->getPaymentMethods())->toHaveKey('chip');

    $paymentMethods = app(ManagePaymentMethods::class);
    expect($paymentMethods->getPaymentMethods())->toHaveKey('chip');
    $paymentMethods->setDefaultPaymentMethod('chip', 'chip_pm_2');
    $paymentMethods->deletePaymentMethod('chip', 'chip_pm_2');
});

it('handles customer portal payment method failures gracefully', function (): void {
    $failingUser = new class extends ChipBillableUser
    {
        public function updateDefaultChipPaymentMethod(string $paymentMethodId): void
        {
            throw new RuntimeException('Boom');
        }

        public function deleteChipPaymentMethod(string $paymentMethodId): void
        {
            throw new RuntimeException('Boom');
        }
    };

    $failingUser->forceFill(['id' => 999, 'name' => 'Failing', 'email' => 'failing@example.com', 'password' => bcrypt('secret')]);
    $failingUser->exists = true;

    Auth::guard()->setUser($failingUser);

    $page = app(ManagePaymentMethods::class);
    expect($page->getPaymentMethods())->toHaveKey('chip');
    $page->setDefaultPaymentMethod('chip', 'chip_pm_1');
    $page->deletePaymentMethod('chip', 'chip_pm_1');
});

it('fails closed for non-owned payment method ids in customer portal mutations', function (): void {
    $user = new class extends ChipBillableUser
    {
        public bool $setDefaultCalled = false;

        public bool $deleteCalled = false;

        public function chipPaymentMethods(): Collection
        {
            return collect([
                (object) ['id' => 'chip_pm_1', 'type' => 'card', 'last4' => '1111', 'is_default' => true],
            ]);
        }

        public function updateDefaultChipPaymentMethod(string $paymentMethodId): void
        {
            $this->setDefaultCalled = true;
        }

        public function deleteChipPaymentMethod(string $paymentMethodId): void
        {
            $this->deleteCalled = true;
        }
    };

    $user->forceFill(['id' => 1001, 'name' => 'Owned PM User', 'email' => 'owned-pm@example.com', 'password' => bcrypt('secret')]);
    $user->exists = true;

    Auth::guard()->setUser($user);

    $page = app(ManagePaymentMethods::class);
    $page->setDefaultPaymentMethod('chip', 'chip_pm_not_owned');
    $page->deletePaymentMethod('chip', 'chip_pm_not_owned');

    expect($user->setDefaultCalled)->toBeFalse()
        ->and($user->deleteCalled)->toBeFalse();
});

it('locks the invoice read limit and exposes a bounded load more control', function (): void {
    $page = app(ViewInvoices::class);

    expect($page->limit)->toBe(50);

    $page->loadMoreInvoices(10_000);
    expect($page->limit)->toBe(100);

    $page->loadMoreInvoices(10_000);
    $page->loadMoreInvoices(10_000);
    $page->loadMoreInvoices(10_000);

    expect($page->limit)->toBe(200);

    $limit = new ReflectionProperty($page, 'limit');
    expect($limit->getAttributes(Locked::class))->not->toBeEmpty()
        ->and(__('filament-cashier::portal.invoices.load_more'))->not->toBe('filament-cashier::portal.invoices.load_more');
});
