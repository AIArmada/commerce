<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\FilamentJnt\FilamentJntPlugin;
use AIArmada\FilamentJnt\Resources\JntOrderResource;
use AIArmada\FilamentJnt\Resources\JntTrackingEventResource;
use AIArmada\FilamentJnt\Resources\JntWebhookLogResource;
use AIArmada\FilamentJnt\Widgets\JntStatsWidget;
use Filament\Panel;

uses(FilamentTestCase::class);

it('registers JNT resources and widgets when all features enabled', function (): void {
    config()->set('filament-jnt.features', [
        'orders' => true,
        'tracking_events' => true,
        'webhook_logs' => true,
        'widgets' => true,
    ]);

    $panel = Panel::make();

    $plugin = FilamentJntPlugin::make();

    expect($plugin->getId())->toBe('filament-jnt');

    $plugin->register($panel);

    expect($panel->getResources())->toBe([
        JntOrderResource::class,
        JntTrackingEventResource::class,
        JntWebhookLogResource::class,
    ])
        ->and($panel->getWidgets())->toBe([JntStatsWidget::class]);
});

it('can disable individual resources via config', function (): void {
    config()->set('filament-jnt.features', [
        'orders' => true,
        'tracking_events' => false,
        'webhook_logs' => false,
        'widgets' => false,
    ]);

    $panel = Panel::make();

    FilamentJntPlugin::make()->register($panel);

    expect($panel->getResources())->toBe([JntOrderResource::class])
        ->and($panel->getWidgets())->toBe([]);
});

it('can disable features via fluent methods', function (): void {
    config()->set('filament-jnt.features', [
        'orders' => true,
        'tracking_events' => true,
        'webhook_logs' => true,
        'widgets' => true,
    ]);

    $panel = Panel::make();

    FilamentJntPlugin::make()
        ->trackingEvents(false)
        ->webhookLogs(false)
        ->widgets(false)
        ->register($panel);

    expect($panel->getResources())->toBe([JntOrderResource::class])
        ->and($panel->getWidgets())->toBe([]);
});
