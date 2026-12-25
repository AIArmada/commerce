<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentSignals\FilamentSignalsTestCase;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\CommerceSupport\Authorization\PermissionCatalog;
use AIArmada\CommerceSupport\Authorization\PermissionKey;
use AIArmada\FilamentSignals\Features\Alerts\EntryPoints\Filament\Policies\SignalAlertLogPolicy;
use AIArmada\FilamentSignals\Features\Alerts\EntryPoints\Filament\Policies\SignalAlertRulePolicy;
use AIArmada\FilamentSignals\Features\Alerts\EntryPoints\Filament\Resources\SignalAlertLogResource\Tables\SignalAlertLogTable;
use AIArmada\FilamentSignals\Features\Alerts\EntryPoints\Filament\Widgets\PendingSignalAlertsWidget;
use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Policies\SignalGoalPolicy;
use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Policies\SignalInteractionRulePolicy;
use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Policies\SignalSegmentPolicy;
use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Policies\TrackedPropertyPolicy;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Policies\SavedSignalReportPolicy;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Features\Alerts\Models\SignalAlertLog;
use AIArmada\Signals\Features\Alerts\Models\SignalAlertRule;
use AIArmada\Signals\Features\Ingestion\Models\SignalInteractionRule;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use AIArmada\Signals\Features\Reporting\Models\SignalGoal;
use AIArmada\Signals\Features\Reporting\Models\SignalSegment;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Panel;
use Filament\PanelRegistry;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

uses(FilamentSignalsTestCase::class);

it('defines canonical signal permission values and labels', function (): void {
    expect(array_map(static fn (SignalPermission $case): string => $case->value, SignalPermission::cases()))->toBe([
        'signal-report.view',
        'signal-report.export',
        'signal-report.schedule',
        'signal-report.deliver.email',
        'signal-report.deliver.slack',
        'signal-report.deliver.webhook',
        'signal-subject.view',
        'signal-dashboard.manage',
        'signal-report.heatmap.capture',
    ]);

    foreach (SignalPermission::cases() as $case) {
        expect(PermissionKey::isValid($case->value))->toBeTrue()
            ->and($case->label())->not->toBe('');
    }
});

it('maps delivery channels to signal permissions', function (): void {
    expect(SignalPermission::forChannel('email'))->toBe(SignalPermission::DeliverEmail)
        ->and(SignalPermission::forChannel('slack'))->toBe(SignalPermission::DeliverSlack)
        ->and(SignalPermission::forChannel('webhook'))->toBe(SignalPermission::DeliverWebhook)
        ->and(SignalPermission::forChannel('sms'))->toBeNull()
        ->and(SignalPermission::forChannel(''))->toBeNull();
});

it('registers signal permissions in the permission catalog', function (): void {
    $catalog = app(PermissionCatalog::class);

    expect($catalog->capabilitiesByGroup())->toHaveKey('Signals');

    foreach (SignalPermission::cases() as $case) {
        expect($catalog->capabilities())->toHaveKey($case->value)
            ->and($catalog->capabilities()[$case->value])->toBe([
                'permission' => $case->value,
                'label' => $case->label(),
                'group' => 'Signals',
            ])
            ->and($catalog->allPermissionNames())->toContain($case->value);
    }
});

it('authorizes filament-signals models through canonical model permissions without a super admin', function (): void {
    $user = User::query()->create([
        'name' => 'Signal Operator',
        'email' => 'signal-operator@signals.test',
        'password' => 'secret',
    ]);

    $policies = [
        [new SignalAlertLogPolicy, SignalAlertLog::class, ['viewAny', 'view', 'update', 'delete']],
        [new SignalAlertRulePolicy, SignalAlertRule::class, ['viewAny', 'view', 'create', 'update', 'delete']],
        [new SignalGoalPolicy, SignalGoal::class, ['viewAny', 'view', 'create', 'update', 'delete']],
        [new SignalInteractionRulePolicy, SignalInteractionRule::class, ['viewAny', 'view', 'create', 'update', 'delete']],
        [new SignalSegmentPolicy, SignalSegment::class, ['viewAny', 'view', 'create', 'update', 'delete']],
        [new TrackedPropertyPolicy, TrackedProperty::class, ['viewAny', 'view', 'create', 'update', 'delete']],
        [new SavedSignalReportPolicy, SavedSignalReport::class, ['viewAny', 'view', 'create', 'update', 'delete']],
    ];

    foreach ($policies as [$policy, $modelClass, $actions]) {
        $model = new $modelClass;

        foreach ($actions as $action) {
            $needsModel = in_array($action, ['view', 'update', 'delete'], true);
            $result = $needsModel ? $policy->{$action}($user, $model) : $policy->{$action}($user);

            expect($result)->toBeFalse();

            Gate::define(PermissionKey::forModel($modelClass, $action), static fn (): bool => true);

            $result = $needsModel ? $policy->{$action}($user, $model) : $policy->{$action}($user);

            expect($result)->toBeTrue();
        }
    }
});

it('authorizes bulk model actions through SignalAlertLogPolicy without bypassing policy overrides', function (): void {
    $user = User::query()->create([
        'name' => 'Signal Bulk Operator',
        'email' => 'signal-bulk-operator@signals.test',
        'password' => 'secret',
    ]);
    $this->actingAs($user);
    app(PanelRegistry::class)->register(Panel::make()->default()->id('admin')->path('admin'));
    Route::get('/admin/signal-alert-logs', static fn (): string => 'ok')->name('filament.admin.resources.signal-alert-logs.index');
    app('router')->getRoutes()->refreshNameLookups();

    $alertLog = new SignalAlertLog;
    $policy = new SignalAlertLogPolicy;

    expect(FilamentGate::allows('updateAny', SignalAlertLog::class))->toBeFalse()
        ->and(FilamentGate::allows('deleteAny', SignalAlertLog::class))->toBeFalse();

    Gate::define(PermissionKey::forModel(SignalAlertLog::class, 'update'), static fn (): bool => true);
    Gate::define(PermissionKey::forModel(SignalAlertLog::class, 'delete'), static fn (): bool => true);

    expect($policy->updateAny($user))->toBeTrue()
        ->and($policy->deleteAny($user))->toBeTrue()
        ->and(FilamentGate::allows('updateAny', SignalAlertLog::class))->toBeTrue()
        ->and(FilamentGate::allows('deleteAny', SignalAlertLog::class))->toBeTrue();

    $livewire = Mockery::mock(HasTable::class);
    $resolveDeleteBulkAction = static function () use ($livewire): BulkAction {
        $table = SignalAlertLogTable::configure(Table::make($livewire));
        $bulkGroup = $table->getToolbarActions()[0];
        $actions = $bulkGroup instanceof BulkActionGroup ? array_values($bulkGroup->getActions()) : [$bulkGroup];

        foreach ($actions as $action) {
            if ($action instanceof BulkAction && $action->getName() === 'delete') {
                return $action;
            }
        }

        throw new RuntimeException('Expected delete bulk action on SignalAlertLogTable.');
    };
    $resolveMarkAllReadAction = static function () use ($livewire): BulkAction {
        $table = app(PendingSignalAlertsWidget::class)->table(Table::make($livewire));

        foreach ($table->getToolbarActions() as $action) {
            if ($action instanceof BulkAction && $action->getName() === 'markAllRead') {
                return $action;
            }
        }

        throw new RuntimeException('Expected markAllRead bulk action on PendingSignalAlertsWidget.');
    };

    $deleteBulkAction = $resolveDeleteBulkAction();
    $markAllReadAction = $resolveMarkAllReadAction();

    expect($deleteBulkAction->shouldAuthorizeIndividualRecords())->toBeTrue()
        ->and($deleteBulkAction->isAuthorized())->toBeTrue()
        ->and($markAllReadAction->shouldAuthorizeIndividualRecords())->toBeTrue()
        ->and($markAllReadAction->isAuthorized())->toBeTrue();

    $denyPolicy = new class
    {
        public function updateAny(User $user): bool
        {
            return false;
        }

        public function deleteAny(User $user): bool
        {
            return false;
        }

        public function update(User $user, mixed $model): bool
        {
            return false;
        }

        public function delete(User $user, mixed $model): bool
        {
            return false;
        }
    };

    Gate::policy(SignalAlertLog::class, $denyPolicy::class);

    $deniedDeleteBulkAction = $resolveDeleteBulkAction();
    $deniedMarkAllReadAction = $resolveMarkAllReadAction();

    expect(FilamentGate::allows('updateAny', SignalAlertLog::class))->toBeFalse()
        ->and(FilamentGate::allows('deleteAny', SignalAlertLog::class))->toBeFalse()
        ->and($deniedDeleteBulkAction->isAuthorized())->toBeFalse()
        ->and($deniedMarkAllReadAction->isAuthorized())->toBeFalse()
        ->and($deniedDeleteBulkAction->getIndividualRecordAuthorizationResponse($alertLog)->allowed())->toBeFalse()
        ->and($deniedMarkAllReadAction->getIndividualRecordAuthorizationResponse($alertLog)->allowed())->toBeFalse();
});

it('keeps signals packages free of legacy filament permission calls and raw permission literals', function (): void {
    $repoRoot = dirname(__DIR__, 4);

    foreach (['packages/signals/src', 'packages/filament-signals/src'] as $packageSrc) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repoRoot . '/' . $packageSrc));

        foreach ($iterator as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $pathname = $file->getPathname();
            $source = file_get_contents($pathname);

            expect($source)->toBeString()
                ->and($source)->not->toContain('FilamentPermission');

            if (! str_ends_with($pathname, 'Authorization/SignalPermission.php')) {
                expect(preg_match('/[\'"](?:signal-[a-z-]+|tracked-property|saved-signal-report)\.[a-zA-Z.*]+[\'"]/', $source))->toBe(0);
            }
        }
    }
});
