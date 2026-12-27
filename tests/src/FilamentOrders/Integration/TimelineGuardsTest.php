<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\FilamentOrders\FilamentOrdersPlugin;
use AIArmada\FilamentOrders\Pages\OrderTimelinePage;
use AIArmada\FilamentOrders\Resources\OrderResource;
use AIArmada\FilamentOrders\Widgets\OrderTimelineWidget;
use AIArmada\Orders\Models\Order;
use Filament\Panel;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

uses(FilamentTestCase::class);

afterEach(function (): void {
    Mockery::close();
});

it('keeps timeline pagination enabled', function (): void {
    $page = app(OrderTimelinePage::class);
    $livewire = Mockery::mock(HasTable::class);

    $table = $page->table(Table::make($livewire));

    expect($table->isPaginated())->toBeTrue();
});

it('rejects tampered or oversized note input server-side', function (): void {
    expect(OrderTimelineWidget::normalizeNoteInput([
        'content' => 'Packed and ready.',
        'visibility' => 'internal',
    ]))->toBe(['content' => 'Packed and ready.', 'visibility' => 'internal']);

    expect(OrderTimelineWidget::normalizeNoteInput([
        'content' => 'Visible to customer.',
        'visibility' => 'customer',
    ])['visibility'])->toBe('customer');

    expect(OrderTimelineWidget::normalizeNoteInput([
        'content' => 'Tampered.',
        'visibility' => 'admin-only',
    ]))->toBeNull();

    expect(OrderTimelineWidget::normalizeNoteInput([
        'content' => str_repeat('a', 2001),
        'visibility' => 'internal',
    ]))->toBeNull();

    expect(OrderTimelineWidget::normalizeNoteInput([
        'content' => '   ',
        'visibility' => 'internal',
    ]))->toBeNull();

    expect(OrderTimelineWidget::normalizeNoteInput([]))->toBeNull();
});

it('searches and displays orders associated with users without customer-specific columns', function (): void {
    config()->set('orders.owner.enabled', false);
    $user = User::factory()->create(['name' => 'Ravi Patel']);
    $order = Order::factory()->for($user, 'customer')->create();

    expect($order->customerDisplayName())->toBe('Ravi Patel')
        ->and(Order::query()->whereCustomerNameMatches('patel')->whereKey($order)->exists())->toBeTrue()
        ->and(Order::query()->whereCustomerNameMatches('Other')->whereKey($order)->exists())->toBeFalse();
});

it('registers optional order routes only for panels that enabled them', function (): void {
    $panel = Panel::make()->id('orders-test')->plugin(FilamentOrdersPlugin::make()->timelinePage());
    $pages = OrderResource::getPages();

    expect($pages['fulfillment']->registerRoute($panel))->toBeNull()
        ->and($pages['timeline']->registerRoute($panel)?->uri())->toBe('timeline');
});
