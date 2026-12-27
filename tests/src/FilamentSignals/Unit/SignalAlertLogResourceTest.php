<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentSignals\FilamentSignalsTestCase;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Authorization\PermissionKey;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\FilamentSignals\Features\Alerts\EntryPoints\Filament\Policies\SignalAlertLogPolicy;
use AIArmada\FilamentSignals\Features\Alerts\EntryPoints\Filament\Resources\SignalAlertLogResource;
use AIArmada\FilamentSignals\Features\Alerts\EntryPoints\Filament\Resources\SignalAlertLogResource\Pages\ListSignalAlertLogs;
use AIArmada\FilamentSignals\Features\Alerts\EntryPoints\Filament\Resources\SignalAlertLogResource\Tables\SignalAlertLogTable;
use AIArmada\FilamentSignals\Features\Alerts\EntryPoints\Filament\Widgets\PendingSignalAlertsWidget;
use AIArmada\Signals\Features\Alerts\Api\AlertLogAdministration;
use AIArmada\Signals\Features\Alerts\Models\SignalAlertDelivery;
use AIArmada\Signals\Features\Alerts\Models\SignalAlertLog;
use AIArmada\Signals\Features\Alerts\Models\SignalAlertRule;
use Carbon\CarbonImmutable;
use Filament\Panel;
use Filament\PanelRegistry;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

uses(FilamentSignalsTestCase::class);

it('registers the alert log policy', function (): void {
    expect(Gate::getPolicyFor(SignalAlertLog::class))->toBeInstanceOf(SignalAlertLogPolicy::class);
});

it('requires alert log view permission to mount the pending alerts widget', function (): void {
    app(PanelRegistry::class)->register(Panel::make()->default()->id('admin')->path('admin'));
    $this->actingAs(User::factory()->create());

    expect(PendingSignalAlertsWidget::canView())->toBeFalse();

    Gate::define(PermissionKey::forModel(SignalAlertLog::class, 'viewAny'), fn (): bool => true);

    expect(PendingSignalAlertsWidget::canView())->toBeTrue();
});

it('scopes signal alert logs to the current owner', function (): void {
    /** @var User $ownerA */
    $ownerA = User::query()->create([
        'name' => 'Alert Log Resource Owner A',
        'email' => 'alert-log-resource-owner-a@signals.test',
        'password' => 'secret',
    ]);

    /** @var User $ownerB */
    $ownerB = User::query()->create([
        'name' => 'Alert Log Resource Owner B',
        'email' => 'alert-log-resource-owner-b@signals.test',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $ruleA = SignalAlertRule::query()->create([
        'name' => 'Owner A Rule',
        'slug' => 'owner-a-rule',
        'metric_key' => 'events',
        'operator' => '>=',
        'threshold' => 1,
    ]);
    $ruleA->assignOwner($ownerA)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

    $ruleB = SignalAlertRule::query()->create([
        'name' => 'Owner B Rule',
        'slug' => 'owner-b-rule',
        'metric_key' => 'events',
        'operator' => '>=',
        'threshold' => 1,
    ]);
    $ruleB->assignOwner($ownerB)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $logA = SignalAlertLog::query()->create([
        'signal_alert_rule_id' => $ruleA->id,
        'metric_key' => 'events',
        'operator' => '>=',
        'metric_value' => 5,
        'threshold_value' => 1,
        'severity' => 'warning',
        'title' => 'Owner A Alert',
        'channels_notified' => ['database'],
    ]);
    $logA->assignOwner($ownerA)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

    $logB = SignalAlertLog::query()->create([
        'signal_alert_rule_id' => $ruleB->id,
        'metric_key' => 'events',
        'operator' => '>=',
        'metric_value' => 5,
        'threshold_value' => 1,
        'severity' => 'warning',
        'title' => 'Owner B Alert',
        'channels_notified' => ['database'],
    ]);
    $logB->assignOwner($ownerB)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $query = SignalAlertLogResource::getEloquentQuery();

    expect($query->count())->toBe(1)
        ->and($query->first()?->id)->toBe($logA->id);
});

it('isolates pending alerts and deletes logs through the alerts boundary', function (): void {
    $ownerA = User::query()->create([
        'name' => 'Alert Log Boundary Owner A',
        'email' => 'alert-log-boundary-a@signals.test',
        'password' => 'secret',
    ]);
    $ownerB = User::query()->create([
        'name' => 'Alert Log Boundary Owner B',
        'email' => 'alert-log-boundary-b@signals.test',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $ruleA = OwnerContext::withOwner($ownerA, fn (): SignalAlertRule => SignalAlertRule::query()->create([
        'name' => 'Boundary Rule A',
        'slug' => 'boundary-rule-a',
        'metric_key' => 'events',
        'operator' => '>=',
        'threshold' => 1,
    ]));
    $logA = OwnerContext::withOwner($ownerA, fn (): SignalAlertLog => SignalAlertLog::query()->create([
        'signal_alert_rule_id' => $ruleA->id,
        'metric_key' => 'events',
        'operator' => '>=',
        'metric_value' => 2,
        'threshold_value' => 1,
        'severity' => 'warning',
        'title' => 'Boundary Alert A',
    ]));
    $deliveryA = OwnerContext::withOwner($ownerA, fn (): SignalAlertDelivery => SignalAlertDelivery::query()->create([
        'signal_alert_log_id' => $logA->id,
        'channel' => 'webhook',
        'destination_key' => 'boundary',
        'destination' => ['url' => 'https://alerts.example.test/boundary'],
    ]));

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

    $ruleB = OwnerContext::withOwner($ownerB, fn (): SignalAlertRule => SignalAlertRule::query()->create([
        'name' => 'Boundary Rule B',
        'slug' => 'boundary-rule-b',
        'metric_key' => 'events',
        'operator' => '>=',
        'threshold' => 1,
    ]));
    $logB = OwnerContext::withOwner($ownerB, fn (): SignalAlertLog => SignalAlertLog::query()->create([
        'signal_alert_rule_id' => $ruleB->id,
        'metric_key' => 'events',
        'operator' => '>=',
        'metric_value' => 2,
        'threshold_value' => 1,
        'severity' => 'warning',
        'title' => 'Boundary Alert B',
    ]));

    [, $globalLog] = OwnerContext::withOwner(null, fn (): array => [
        $rule = SignalAlertRule::query()->create([
            'name' => 'Boundary Rule Global',
            'slug' => 'boundary-rule-global',
            'metric_key' => 'events',
            'operator' => '>=',
            'threshold' => 1,
        ]),
        SignalAlertLog::query()->create([
            'signal_alert_rule_id' => $rule->id,
            'metric_key' => 'events',
            'operator' => '>=',
            'metric_value' => 2,
            'threshold_value' => 1,
            'severity' => 'warning',
            'title' => 'Boundary Alert Global',
        ]),
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $pendingQuery = new ReflectionMethod(PendingSignalAlertsWidget::class, 'getPendingAlertsQuery');
    $query = $pendingQuery->invoke(app(PendingSignalAlertsWidget::class));

    expect($query)->toBeInstanceOf(Builder::class)
        ->and($query->pluck('id')->all())->toBe([$logA->id]);

    $globalQuery = OwnerContext::withOwner(null, fn () => $pendingQuery->invoke(app(PendingSignalAlertsWidget::class)));

    expect($globalQuery->pluck('id')->all())->toBe([$globalLog->id]);

    $deletedForeign = OwnerContext::withOwner(null, fn (): bool => app(AlertLogAdministration::class)->delete((string) $logA->id));

    expect($deletedForeign)->toBeFalse()
        ->and(app(AlertLogAdministration::class)->delete((string) $logA->id))->toBeTrue()
        ->and(SignalAlertDelivery::query()->withoutOwnerScope()->whereKey($deliveryA->id)->exists())->toBeFalse()
        ->and(SignalAlertLog::query()->withoutOwnerScope()->whereKey($logA->id)->exists())->toBeFalse()
        ->and(SignalAlertLog::query()->withoutOwnerScope()->whereKey($logB->id)->exists())->toBeTrue()
        ->and(SignalAlertLog::query()->withoutOwnerScope()->whereKey($globalLog->id)->exists())->toBeTrue()
        ->and(OwnerContext::withOwner(null, fn (): bool => app(AlertLogAdministration::class)->delete((string) $globalLog->id)))->toBeTrue();
});

it('filters read_at timestamps, nulls, and blank values within the current owner scope', function (): void {
    $seedOwnerLogs = static function (string $key): array {
        $slug = mb_strtolower($key);
        $owner = User::query()->create([
            'name' => "Alert Log Filter Owner {$key}",
            'email' => "alert-log-filter-{$slug}@signals.test",
            'password' => 'secret',
        ]);

        app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

        return OwnerContext::withOwner($owner, static function () use ($owner, $key, $slug): array {
            $rule = SignalAlertRule::query()->create([
                'name' => "Filter Rule {$key}",
                'slug' => "filter-rule-{$slug}",
                'metric_key' => 'events',
                'operator' => '>=',
                'threshold' => 1,
            ]);

            $createLog = static fn (string $label, ?CarbonImmutable $readAt): SignalAlertLog => SignalAlertLog::query()->create([
                'signal_alert_rule_id' => $rule->id,
                'metric_key' => 'events',
                'operator' => '>=',
                'metric_value' => 3,
                'threshold_value' => 1,
                'severity' => $readAt === null ? 'warning' : 'info',
                'title' => "Owner {$key} {$label} Alert",
                'read_at' => $readAt,
            ]);

            return [
                $owner,
                $createLog('Read', CarbonImmutable::now()),
                $createLog('Unread', null),
            ];
        });
    };

    [$ownerA, $readLogA, $unreadLogA] = $seedOwnerLogs('A');
    $seedOwnerLogs('B');

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $table = SignalAlertLogTable::configure(Table::make(app(ListSignalAlertLogs::class)));
    $filter = $table->getFilter('read_at');

    expect($filter)->toBeInstanceOf(TernaryFilter::class);

    $filteredIds = static fn (?string $value): array => $filter
        ->apply(SignalAlertLogResource::getEloquentQuery(), ['value' => $value])
        ->pluck('id')
        ->all();

    expect($filteredIds('1'))->toBe([$readLogA->id])
        ->and($filteredIds('0'))->toBe([$unreadLogA->id])
        ->and($filteredIds(null))->toEqualCanonicalizing([$readLogA->id, $unreadLogA->id])
        ->and($filteredIds(''))->toEqualCanonicalizing([$readLogA->id, $unreadLogA->id]);
});

it('pairs delivery channels with their status in the alert log table', function (): void {
    $log = new SignalAlertLog;
    $log->delivery_results = [
        'database' => ['status' => 'created'],
        'email' => ['status' => 'retrying', 'total' => 2, 'sent' => 1, 'failed' => 1],
    ];

    $table = SignalAlertLogTable::configure(Table::make(app(ListSignalAlertLogs::class)));

    expect($table->getColumn('delivery_results')?->record($log)->getState())->toBe('database: created, email: retrying');
});
