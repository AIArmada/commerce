<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\FilamentDocs\FilamentDocsPlugin;
use AIArmada\FilamentDocs\Pages\AgingReportPage;
use AIArmada\FilamentDocs\Pages\PendingApprovalsPage;
use AIArmada\FilamentDocs\Resources\DocEmailTemplateResource;
use AIArmada\FilamentDocs\Resources\DocResource;
use AIArmada\FilamentDocs\Resources\DocSequenceResource;
use AIArmada\FilamentDocs\Resources\DocTemplateResource;
use AIArmada\FilamentDocs\Widgets\DocStatsWidget;
use AIArmada\FilamentDocs\Widgets\QuickActionsWidget;
use AIArmada\FilamentDocs\Widgets\RecentDocumentsWidget;
use AIArmada\FilamentDocs\Widgets\RevenueChartWidget;
use AIArmada\FilamentDocs\Widgets\StatusBreakdownWidget;
use Filament\Panel;
use Filament\Resources\Resource;

uses(FilamentTestCase::class);

beforeEach(function (): void {
    app()->forgetInstance(FilamentDocsPlugin::class);
});

it('registers docs resources and widgets on the panel', function (): void {
    $panel = Panel::make();

    (new FilamentDocsPlugin)->register($panel);

    expect($panel->getResources())->toBe([
        DocResource::class,
        DocTemplateResource::class,
        DocSequenceResource::class,
        DocEmailTemplateResource::class,
    ]);
    expect($panel->getPages())->toBe([AgingReportPage::class, PendingApprovalsPage::class]);
    expect(array_values($panel->getWidgets()))->toEqualCanonicalizing([
        QuickActionsWidget::class,
        RecentDocumentsWidget::class,
        StatusBreakdownWidget::class,
        RevenueChartWidget::class,
        DocStatsWidget::class,
    ]);
});

it('can disable pages and widgets via fluent API', function (): void {
    $plugin = FilamentDocsPlugin::make()
        ->agingReportEnabled(false)
        ->pendingApprovalsEnabled(false)
        ->docStatsWidgetEnabled(false)
        ->quickActionsWidgetEnabled(false)
        ->recentDocumentsWidgetEnabled(false)
        ->revenueChartWidgetEnabled(false)
        ->statusBreakdownWidgetEnabled(false);

    $panel = Panel::make();

    $plugin->register($panel);

    expect($panel->getResources())->toBe([
        DocResource::class,
        DocTemplateResource::class,
        DocSequenceResource::class,
        DocEmailTemplateResource::class,
    ]);
    expect($panel->getPages())->toBe([]);
    expect(array_values($panel->getWidgets()))->toEqualCanonicalizing([]);
});

it('can use custom resource classes via fluent API', function (): void {
    $customDocResource = get_class(new class extends Resource {});

    $plugin = FilamentDocsPlugin::make()
        ->docResource($customDocResource);

    $panel = Panel::make();

    $plugin->register($panel);

    expect($panel->getResources())->toBe([
        $customDocResource,
        DocTemplateResource::class,
        DocSequenceResource::class,
        DocEmailTemplateResource::class,
    ]);
    expect($panel->getPages())->toBe([AgingReportPage::class, PendingApprovalsPage::class]);
    expect(array_values($panel->getWidgets()))->toEqualCanonicalizing([
        QuickActionsWidget::class,
        RecentDocumentsWidget::class,
        StatusBreakdownWidget::class,
        RevenueChartWidget::class,
        DocStatsWidget::class,
    ]);
});
