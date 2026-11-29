<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\TestCase;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Docs\Enums\DocPaymentStatus;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\States\Cancelled;
use AIArmada\Docs\States\DocStatus;
use AIArmada\Docs\States\Draft;
use AIArmada\Docs\States\Overdue;
use AIArmada\Docs\States\Paid;
use AIArmada\Docs\States\Pending;
use AIArmada\FilamentDocs\Widgets\DocStatsWidget;
use AIArmada\FilamentDocs\Widgets\RecentDocumentsWidget;
use AIArmada\FilamentDocs\Widgets\RevenueChartWidget;
use AIArmada\FilamentDocs\Widgets\StatusBreakdownWidget;
use Filament\Support\RawJs;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

uses(TestCase::class);

function filamentDocs_invokeMethod(object $instance, string $methodName, array $arguments = []): mixed
{
    $method = new ReflectionMethod($instance, $methodName);

    return $method->invokeArgs($instance, $arguments);
}

it('builds DocStatsWidget stats and formatting', function (): void {
    Doc::factory()->count(2)->create(['status' => Draft::class]);
    Doc::factory()->create(['status' => Paid::class, 'total_minor' => 100, 'paid_at' => now()]);

    $widget = app(DocStatsWidget::class);

    $stats = filamentDocs_invokeMethod($widget, 'getStats');

    expect($stats)->toHaveCount(5);
    expect(filamentDocs_invokeMethod($widget, 'getColumns'))->toBe(5);
});

it('builds RecentDocumentsWidget table', function (): void {
    $widget = app(RecentDocumentsWidget::class);

    $table = $widget->table(Table::make($widget));

    expect($table->getColumns())->not()->toBeEmpty();
    expect($widget->getTableHeading())->toBe('Recent Documents');
});

it('builds RevenueChartWidget data, options, and type', function (): void {
    Doc::factory()->create([
        'status' => Paid::class,
        'paid_at' => now(),
        'total_minor' => 100,
    ]);

    $widget = app(RevenueChartWidget::class);
    $data = filamentDocs_invokeMethod($widget, 'getData');

    expect($data['labels'])->toHaveCount(30);
    expect($data['datasets'][0]['data'])->toHaveCount(30);
    expect(filamentDocs_invokeMethod($widget, 'getType'))->toBe('line');

    $options = filamentDocs_invokeMethod($widget, 'getOptions');

    expect($options)->toBeArray()
        ->and($options['scales']['y']['ticks']['callback'])->toBeInstanceOf(RawJs::class);
});

it('builds StatusBreakdownWidget data and color mapping', function (): void {
    Doc::factory()->create(['status' => Draft::class]);
    Doc::factory()->create(['status' => Paid::class]);

    $widget = app(StatusBreakdownWidget::class);
    $data = filamentDocs_invokeMethod($widget, 'getData');

    expect($data['labels'])->not()->toBeEmpty();
    expect(filamentDocs_invokeMethod($widget, 'getType'))->toBe('doughnut');
    expect(filamentDocs_invokeMethod($widget, 'getOptions'))->toBeArray();
    expect(filamentDocs_invokeMethod($widget, 'getColorHex', ['unknown']))->toBe('#6b7280');
});

it('prevents cross-tenant metric leakage in Filament Docs widgets', function (): void {
    config()->set('docs.owner.enabled', true);
    config()->set('docs.owner.include_global', false);

    $ownerA = User::create([
        'name' => 'Owner A',
        'email' => 'owner-a@example.com',
        'password' => 'secret',
    ]);

    $ownerB = User::create([
        'name' => 'Owner B',
        'email' => 'owner-b@example.com',
        'password' => 'secret',
    ]);

    $createDocForOwner = static function (Model $owner, array $overrides = []): Doc {
        return OwnerContext::withOwner($owner, static fn (): Doc => Doc::factory()->create($overrides));
    };

    // Owner A data
    $createDocForOwner($ownerA, ['status' => Draft::class]);
    $createDocForOwner($ownerA, ['status' => Draft::class]);
    $createDocForOwner($ownerA, ['status' => Paid::class, 'paid_at' => now(), 'total_minor' => 100]);
    $createDocForOwner($ownerA, ['status' => Overdue::class, 'total_minor' => 50]);

    // Owner B data (must never be included when scoped to Owner A)
    $createDocForOwner($ownerB, ['status' => Draft::class]);
    $createDocForOwner($ownerB, ['status' => Paid::class, 'paid_at' => now(), 'total_minor' => 999]);
    $createDocForOwner($ownerB, ['status' => Cancelled::class]);

    OwnerContext::withOwner($ownerA, function (): void {
        $statsWidget = app(DocStatsWidget::class);
        $stats = filamentDocs_invokeMethod($statsWidget, 'getStats');

        expect($stats)->toHaveCount(5);
        expect($stats[0]->getValue())->toBe(4);
        expect($stats[1]->getValue())->toBe(2);
        expect($stats[2]->getValue())->toBe(0);
        expect($stats[3]->getValue())->toBe(1);
        expect($stats[4]->getValue())->toBe(1);

        // Revenue must be owner-scoped (paid total = 100; overdue outstanding = 50)
        expect($stats[3]->getDescription())->toBe('RM1.00');
        expect($stats[4]->getDescription())->toBe('RM0.50 outstanding');

        $statusWidget = app(StatusBreakdownWidget::class);
        $statusData = filamentDocs_invokeMethod($statusWidget, 'getData');

        expect($statusData['labels'])->toContain(DocStatus::labelFor(Draft::class));
        expect($statusData['labels'])->toContain(DocStatus::labelFor(Paid::class));
        expect($statusData['labels'])->toContain(DocStatus::labelFor(Overdue::class));
        expect($statusData['labels'])->not()->toContain(DocStatus::labelFor(Cancelled::class));

        $revenueWidget = app(RevenueChartWidget::class);
        $revenueData = filamentDocs_invokeMethod($revenueWidget, 'getData');

        expect($revenueData['labels'])->toHaveCount(30);
        expect($revenueData['datasets'][0]['data'])->toHaveCount(30);
        expect((float) end($revenueData['datasets'][0]['data']))->toBe(1.0);
    });
});

it('reports only the configured currency and returns numeric chart data', function (): void {
    config()->set('docs.defaults.currency', 'MYR');

    Doc::factory()->create(['status' => Paid::class, 'currency' => 'MYR', 'paid_at' => now(), 'total_minor' => 123456]);
    Doc::factory()->create(['status' => Paid::class, 'currency' => 'JPY', 'paid_at' => now(), 'total_minor' => 50000]);
    $overdue = Doc::factory()->create(['status' => Overdue::class, 'currency' => 'MYR', 'total_minor' => 500]);
    $overdue->payments()->create([
        'status' => DocPaymentStatus::Paid,
        'amount_minor' => 200,
        'currency' => 'MYR',
        'payment_method' => 'cash',
        'paid_at' => now(),
    ]);
    Doc::factory()->create(['status' => Overdue::class, 'currency' => 'JPY', 'total_minor' => 900]);
    Doc::factory()->create(['status' => Pending::class, 'currency' => 'MYR', 'total_minor' => 700]);

    $stats = filamentDocs_invokeMethod(app(DocStatsWidget::class), 'getStats');
    expect($stats[3]->getDescription())->toBe('RM1,234.56')
        ->and($stats[4]->getDescription())->toBe('RM3.00 outstanding');

    $chart = filamentDocs_invokeMethod(app(RevenueChartWidget::class), 'getData');
    expect($chart['datasets'][0]['label'])->toBe('Revenue (MYR)')
        ->and(end($chart['datasets'][0]['data']))->toBe(1234.56);
});
