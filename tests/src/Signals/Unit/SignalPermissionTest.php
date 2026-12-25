<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Authorization\PermissionCatalog;
use AIArmada\CommerceSupport\Authorization\PermissionKey;
use AIArmada\Signals\Authorization\SignalPermission;
use Illuminate\Support\Facades\Gate;

uses(SignalsTestCase::class);

it('exposes canonical signal permission cases', function (): void {
    expect(SignalPermission::cases())->toHaveCount(9);

    foreach (SignalPermission::cases() as $case) {
        expect(PermissionKey::isValid($case->value))->toBeTrue()
            ->and($case->label())->not->toBe('');
    }

    expect(SignalPermission::ReportView->value)->toBe('signal-report.view')
        ->and(SignalPermission::ReportExport->value)->toBe('signal-report.export')
        ->and(SignalPermission::ReportSchedule->value)->toBe('signal-report.schedule')
        ->and(SignalPermission::DeliverEmail->value)->toBe('signal-report.deliver.email')
        ->and(SignalPermission::DeliverSlack->value)->toBe('signal-report.deliver.slack')
        ->and(SignalPermission::DeliverWebhook->value)->toBe('signal-report.deliver.webhook')
        ->and(SignalPermission::SubjectView->value)->toBe('signal-subject.view')
        ->and(SignalPermission::DashboardManage->value)->toBe('signal-dashboard.manage')
        ->and(SignalPermission::HeatmapCapture->value)->toBe('signal-report.heatmap.capture');
});

it('maps delivery channels to permissions', function (): void {
    expect(SignalPermission::forChannel('email'))->toBe(SignalPermission::DeliverEmail)
        ->and(SignalPermission::forChannel('slack'))->toBe(SignalPermission::DeliverSlack)
        ->and(SignalPermission::forChannel('webhook'))->toBe(SignalPermission::DeliverWebhook)
        ->and(SignalPermission::forChannel('push'))->toBeNull();
});

it('registers signal permissions in the catalog under the Signals group', function (): void {
    $catalog = app(PermissionCatalog::class);

    foreach (SignalPermission::cases() as $case) {
        expect($catalog->capabilities()[$case->value]['group'] ?? null)->toBe('Signals')
            ->and($catalog->capabilities()[$case->value]['label'] ?? null)->toBe($case->label());
    }
});

it('allows a non-super-admin only when the report permission is granted', function (): void {
    $user = User::query()->create([
        'name' => 'Signal Viewer',
        'email' => 'signal-viewer@signals.test',
        'password' => 'secret',
    ]);

    expect(Gate::forUser($user)->allows(SignalPermission::ReportView))->toBeFalse();

    Gate::define(SignalPermission::ReportView, static fn (): bool => true);

    expect(Gate::forUser($user)->allows(SignalPermission::ReportView))->toBeTrue()
        ->and(Gate::forUser($user)->allows(SignalPermission::ReportExport))->toBeFalse();
});
