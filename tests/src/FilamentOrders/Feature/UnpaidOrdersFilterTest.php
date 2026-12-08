<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\FilamentOrders\Resources\OrderResource;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\States\PendingPayment;
use AIArmada\Orders\States\Processing;
use Carbon\CarbonImmutable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

uses(FilamentTestCase::class);

function makeUnpaidFilterTable(): Table
{
    /** @var HasTable $livewire */
    $livewire = Mockery::mock(HasTable::class);

    return Table::make($livewire);
}

function makeUnpaidFilterOrder(string $number, int $grandTotal, ?CarbonImmutable $paidAt): Order
{
    return Order::create([
        'order_number' => $number,
        'status' => $paidAt === null && $grandTotal === 0 ? Processing::class : PendingPayment::class,
        'currency' => 'USD',
        'subtotal' => $grandTotal,
        'grand_total' => $grandTotal,
        'paid_at' => $paidAt,
    ]);
}

it('excludes free processing orders from the unpaid filter', function (): void {
    $paid = makeUnpaidFilterOrder('ORD-FILTER-PAID', 10000, CarbonImmutable::now());
    $unpaid = makeUnpaidFilterOrder('ORD-FILTER-UNPAID', 10000, null);
    $free = makeUnpaidFilterOrder('ORD-FILTER-FREE', 0, null);

    $filter = OrderResource::table(makeUnpaidFilterTable())->getFilter('unpaid');

    $ids = $filter->apply(Order::query()->whereKey([$paid->getKey(), $unpaid->getKey(), $free->getKey()]))->pluck('orders.id')->all();

    expect($ids)->toBe([(string) $unpaid->getKey()]);
});

it('applies independent inclusive start and exclusive next-day end date bounds', function (): void {
    $filter = OrderResource::table(makeUnpaidFilterTable())->getFilter('created_at');

    $query = Order::query()->where('currency', 'USD');
    $from = '2026-01-01';
    $until = '2026-01-03';
    $start = CarbonImmutable::parse($from)->startOfDay();
    $end = CarbonImmutable::parse($until)->addDay()->startOfDay();

    expect($filter->apply(clone $query, ['from' => $from, 'until' => $until])->getQuery()->getBindings())
        ->toEqual(['USD', $start, $end])
        ->and($filter->apply(clone $query, ['from' => $from, 'until' => null])->getQuery()->getBindings())
        ->toEqual(['USD', $start])
        ->and($filter->apply(clone $query, ['from' => null, 'until' => $until])->getQuery()->getBindings())
        ->toEqual(['USD', $end])
        ->and($filter->apply(clone $query, ['from' => null, 'until' => null])->getQuery()->getBindings())
        ->toBe(['USD']);
});
