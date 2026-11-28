<?php

declare(strict_types=1);

use AIArmada\Cashier\CashierServiceProvider;
use AIArmada\Cashier\Support\InvoiceStatus;
use AIArmada\Cashier\Support\UnifiedInvoice;
use AIArmada\CashierChip\Billing\Cashier as CashierChip;
use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription as ChipSubscription;
use AIArmada\Chip\Features\Collect\Models\Purchase;
use AIArmada\Commerce\Tests\FilamentCashier\Fixtures\ChipBillableUser;
use AIArmada\FilamentCashier\FilamentCashierPlugin;
use AIArmada\FilamentCashier\Resources\UnifiedInvoiceResource;
use AIArmada\FilamentCashier\Resources\UnifiedInvoiceResource\Pages\ListInvoices;
use AIArmada\FilamentCashier\Resources\UnifiedInvoiceResource\UnifiedInvoiceRecord;
use Filament\Panel;
use Filament\PanelRegistry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Livewire\Livewire;

if (! function_exists('listInvoicesRuntimePanel')) {
    function listInvoicesRuntimePanel(): void
    {
        $panel = Panel::make()
            ->id('cashier-invoice-list')
            ->path('cashier-invoice-list');

        $panel->plugin(FilamentCashierPlugin::make());
        app(PanelRegistry::class)->register($panel);

        Route::name('filament.' . $panel->getId() . '.')
            ->prefix($panel->getPath())
            ->group(function () use ($panel): void {
                UnifiedInvoiceResource::registerRoutes($panel);
            });

        filament()->setCurrentPanel($panel);
    }
}

beforeEach(function (): void {
    app()->register(CashierServiceProvider::class);

    config()->set('cashier.gateways', [
        'stripe' => [
            'driver' => 'stripe',
            'label' => 'Stripe',
            'icon' => 'heroicon-o-credit-card',
            'color' => 'indigo',
            'dashboard_url' => 'https://dashboard.stripe.com',
        ],
        'chip' => [
            'driver' => 'chip',
            'label' => 'CHIP',
            'icon' => 'heroicon-o-cube',
            'color' => 'emerald',
            'dashboard_url' => 'https://gate.chip-in.asia',
        ],
    ]);
});

it('lists CHIP purchases as unified invoices and applies tabs and filters', function (): void {
    listInvoicesRuntimePanel();

    config()->set('cashier.models.billable', ChipBillableUser::class);

    CashierChip::useSubscriptionModel(ChipSubscription::class);

    $user = ChipBillableUser::query()->create([
        'name' => 'Invoice User',
        'email' => 'invoice-user@example.com',
        'password' => bcrypt('secret'),
    ]);

    Auth::guard()->setUser($user);

    $purchaseA = new Purchase;
    $purchaseA->forceFill([
        'id' => (string) Str::uuid(),
        'type' => 'purchase',
        'created_on' => Carbon::parse('2025-01-01 00:00:00')->timestamp,
        'updated_on' => Carbon::parse('2025-01-01 00:00:00')->timestamp,
        'client' => ['email' => $user->email],
        'purchase' => ['amount' => 1000, 'currency' => 'MYR', 'total' => 1000],
        'brand_id' => (string) Str::uuid(),
        'company_id' => null,
        'user_id' => null,
        'billing_template_id' => null,
        'client_id' => null,
        'payment' => null,
        'issuer_details' => [],
        'transaction_data' => [],
        'status_history' => [],
        'status' => 'paid',
        'viewed_on' => null,
        'send_receipt' => false,
        'is_test' => true,
        'is_recurring_token' => false,
        'recurring_token' => null,
        'skip_capture' => false,
        'force_recurring' => false,
        'reference' => 'INV-0001',
        'reference_generated' => null,
        'notes' => null,
        'issued' => null,
        'due' => null,
        'refund_availability' => 'all',
        'refundable_amount' => 0,
        'currency_conversion' => null,
        'payment_method_whitelist' => null,
        'success_redirect' => null,
        'failure_redirect' => null,
        'cancel_redirect' => null,
        'success_callback' => null,
        'invoice_url' => null,
        'checkout_url' => null,
        'direct_post_url' => null,
        'creator_agent' => null,
        'platform' => 'api',
        'product' => 'purchases',
        'created_from_ip' => null,
        'marked_as_paid' => true,
        'order_id' => null,
        'metadata' => [
            'billable_type' => $user->getMorphClass(),
            'billable_id' => (string) $user->getKey(),
        ],
        'created_at' => Carbon::parse('2025-01-01 00:00:00'),
        'updated_at' => Carbon::parse('2025-01-01 00:00:00'),
    ]);
    $purchaseA->save();

    $purchaseB = new Purchase;
    $purchaseB->forceFill([
        'id' => (string) Str::uuid(),
        'type' => 'purchase',
        'created_on' => Carbon::parse('2025-01-02 00:00:00')->timestamp,
        'updated_on' => Carbon::parse('2025-01-02 00:00:00')->timestamp,
        'client' => ['email' => $user->email],
        'purchase' => ['amount' => 2000, 'currency' => 'MYR', 'total' => 2000],
        'brand_id' => (string) Str::uuid(),
        'company_id' => null,
        'user_id' => null,
        'billing_template_id' => null,
        'client_id' => null,
        'payment' => null,
        'issuer_details' => [],
        'transaction_data' => [],
        'status_history' => [],
        'status' => 'open',
        'viewed_on' => null,
        'send_receipt' => false,
        'is_test' => true,
        'is_recurring_token' => false,
        'recurring_token' => null,
        'skip_capture' => false,
        'force_recurring' => false,
        'reference' => 'INV-0002',
        'reference_generated' => null,
        'notes' => null,
        'issued' => null,
        'due' => null,
        'refund_availability' => 'all',
        'refundable_amount' => 0,
        'currency_conversion' => null,
        'payment_method_whitelist' => null,
        'success_redirect' => null,
        'failure_redirect' => null,
        'cancel_redirect' => null,
        'success_callback' => null,
        'invoice_url' => null,
        'checkout_url' => null,
        'direct_post_url' => null,
        'creator_agent' => null,
        'platform' => 'api',
        'product' => 'purchases',
        'created_from_ip' => null,
        'marked_as_paid' => false,
        'order_id' => null,
        'metadata' => [
            'billable_type' => $user->getMorphClass(),
            'billable_id' => (string) $user->getKey(),
        ],
        'created_at' => Carbon::parse('2025-01-02 00:00:00'),
        'updated_at' => Carbon::parse('2025-01-02 00:00:00'),
    ]);
    $purchaseB->save();

    $component = Livewire::test(ListInvoices::class)->assertOk();
    $page = $component->instance();

    $tabs = $page->getTabs();
    expect($tabs)->toHaveKeys(['all', 'chip']);

    $records = $page->getTableRecords();
    expect($records)->toHaveCount(2);
    expect($page->getTableRecordKey($records->first()))->toContain('chip-');

    $component->set('activeTab', 'chip');
    $component->instance()->flushCachedTableRecords();
    expect($component->instance()->getTableRecords())->toHaveCount(2);

    $component->set('activeTab', 'all');
    $component->filterTable('status', 'paid');

    $filtered = $component->instance()->getTableRecords();
    expect($filtered)->toHaveCount(1);
    expect($filtered->first()['id'])->toBe('chip_inv_2');

    $component->resetTableFilters();
    $component->filterTable('gateway', 'chip');

    $gatewayFiltered = $component->instance()->getTableRecords();
    expect($gatewayFiltered)->toHaveCount(2);
    expect($gatewayFiltered->pluck('id')->all())->toContain('chip_inv_1', 'chip_inv_2');
});

it('returns no invoices when the configured billable model does not exist', function (): void {
    listInvoicesRuntimePanel();

    config()->set('cashier.models.billable', 'App\\Models\\User');

    expect(Livewire::test(ListInvoices::class)->instance()->getTableRecords())->toHaveCount(0);
});

it('returns a stable key for unified invoice DTO records', function (): void {
    $invoice = new UnifiedInvoice(
        id: 'inv_123',
        gateway: 'stripe',
        userId: 'user_1',
        number: 'INV-123',
        amount: 1200,
        currency: 'USD',
        status: InvoiceStatus::Paid,
        date: Carbon::parse('2026-01-01 00:00:00')->toImmutable(),
        dueDate: null,
        paidAt: Carbon::parse('2026-01-01 00:00:00')->toImmutable(),
        pdfUrl: null,
        original: (object) ['id' => 'inv_123'],
    );

    $record = UnifiedInvoiceRecord::fromUnified($invoice);

    expect($record->getKey())->toBe('stripe-inv_123');
});
