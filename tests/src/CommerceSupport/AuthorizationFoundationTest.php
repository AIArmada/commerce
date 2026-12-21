<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Authorization\Contracts\DescribesPermission;
use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\CommerceSupport\Authorization\PermissionCatalog;
use AIArmada\CommerceSupport\Authorization\PermissionKey;
use AIArmada\CommerceSupport\Authorization\ReportPermission;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use Filament\FilamentManager;
use Filament\Panel;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Support\Facades\Gate;

enum FoundationProbePermission: string implements DescribesPermission
{
    case ExportThing = 'signal-report.exportThing';

    public function label(): string
    {
        return 'Export thing';
    }
}

enum FoundationPlainPermission: string
{
    case ViewThing = 'signal-report.view';
}

class FoundationPolicyProbe
{
    use AuthorizesModelPermissions;

    public function check(mixed $user, string $modelClass, string $action): bool
    {
        return $this->hasModelPermission($user, $modelClass, $action);
    }
}

describe('PermissionKey', function (): void {
    it('builds canonical keys from varied subject and action shapes', function (string $subject, string $action, string $expected): void {
        expect(PermissionKey::for($subject, $action))->toBe($expected);
    })->with([
        'pascal subject' => ['SavedSignalReport', 'viewAny', 'saved-signal-report.viewAny'],
        'snake subject' => ['document_approval', 'view', 'document-approval.view'],
        'kebab subject' => ['signal-report', 'view', 'signal-report.view'],
        'acronym subject' => ['JntOrder', 'view', 'jnt-order.view'],
        'single word subject' => ['Order', 'viewAny', 'order.viewAny'],
        'kebab action' => ['Order', 'manage-members', 'order.manageMembers'],
        'snake action' => ['Order', 'add_note', 'order.addNote'],
        'pascal action' => ['page', 'SignalsDashboard', 'page.signalsDashboard'],
        'dotted sub-action' => ['signal-report', 'deliver.email', 'signal-report.deliver.email'],
        'wildcard sub-action' => ['signal-report', 'deliver.*', 'signal-report.deliver.*'],
        'dotted subject' => ['shipping.Shipments', 'print-label', 'shipping.shipments.printLabel'],
        'dotted snake subject' => ['shipping.ship_ments', 'print-label', 'shipping.ship-ments.printLabel'],
        'repeated hyphens' => ['foo--bar', 'view--any', 'foo-bar.viewAny'],
        'repeated spaces' => ['foo  bar', 'my  action', 'foo-bar.myAction'],
        'wildcard subject' => ['*', 'viewAny', '*.viewAny'],
        'wildcard action' => ['Order', '*', 'order.*'],
    ]);

    it('builds keys from model classes', function (): void {
        expect(PermissionKey::forModel('App\\Models\\SavedSignalReport', 'viewAny'))->toBe('saved-signal-report.viewAny')
            ->and(PermissionKey::forModel(User::class, 'viewAny'))->toBe('user.viewAny');
    });

    it('rejects empty subjects and actions', function (): void {
        expect(fn (): string => PermissionKey::normalizeSubject('   '))->toThrow(InvalidArgumentException::class)
            ->and(fn (): string => PermissionKey::normalizeSubject('---'))->toThrow(InvalidArgumentException::class)
            ->and(fn (): string => PermissionKey::normalizeSubject('.order'))->toThrow(InvalidArgumentException::class)
            ->and(fn (): string => PermissionKey::normalizeSubject('order.'))->toThrow(InvalidArgumentException::class)
            ->and(fn (): string => PermissionKey::normalizeSubject('foo..bar'))->toThrow(InvalidArgumentException::class)
            ->and(fn (): string => PermissionKey::normalizeSubject('foo. .bar'))->toThrow(InvalidArgumentException::class)
            ->and(fn (): string => PermissionKey::normalizeAction(''))->toThrow(InvalidArgumentException::class)
            ->and(fn (): string => PermissionKey::normalizeAction('view..any'))->toThrow(InvalidArgumentException::class)
            ->and(fn (): string => PermissionKey::normalizeAction('deliver. .email'))->toThrow(InvalidArgumentException::class)
            ->and(fn (): string => PermissionKey::normalizeAction('deliver.---'))->toThrow(InvalidArgumentException::class);
    });

    it('validates canonical permission keys', function (string $permission, bool $expected): void {
        expect(PermissionKey::isValid($permission))->toBe($expected);
    })->with([
        'simple' => ['order-item.viewAny', true],
        'report enum value' => ['commerce-support.updateReport', true],
        'dotted sub-action' => ['signal-report.deliver.email', true],
        'wildcard suffix' => ['orders.*', true],
        'wildcard prefix' => ['*.viewAny', true],
        'wildcard middle' => ['orders.*.own', true],
        'empty' => ['', false],
        'no separator' => ['order', false],
        'bare wildcard' => ['*', false],
        'underscore' => ['order.view_any', false],
        'uppercase subject' => ['Order.viewAny', false],
        'uppercase action start' => ['order.ViewAny', false],
        'hyphenated action segment' => ['order.view-any', false],
        'empty segment' => ['order..view', false],
        'leading dot' => ['.order.view', false],
        'trailing dot' => ['order.view.', false],
        'surrounding space' => [' order.view', false],
    ]);
});

describe('PermissionCatalog', function (): void {
    it('normalizes and uniques model actions', function (): void {
        $catalog = new PermissionCatalog;
        $catalog->registerModelActions(User::class, ['viewAny', 'manage-members', 'viewAny']);
        $catalog->registerModelActions(User::class, ['add_note']);

        expect($catalog->modelActions(User::class))->toBe(['viewAny', 'manageMembers', 'addNote'])
            ->and($catalog->allModelActions())->toBe([User::class => ['viewAny', 'manageMembers', 'addNote']])
            ->and($catalog->allPermissionNames())->toContain('user.viewAny', 'user.manageMembers', 'user.addNote');
    });

    it('registers string and enum capabilities and rejects invalid keys', function (): void {
        $catalog = new PermissionCatalog;
        $catalog->registerCapability('signal-report.export', 'Export report', 'Signals');
        $catalog->registerCapability(FoundationProbePermission::ExportThing, 'Export thing', 'Signals');

        expect($catalog->capabilities())->toHaveKeys(['signal-report.export', 'signal-report.exportThing'])
            ->and($catalog->capabilitiesByGroup())->toBe([
                'Signals' => [
                    'signal-report.export' => 'Export report',
                    'signal-report.exportThing' => 'Export thing',
                ],
            ])
            ->and(fn () => $catalog->registerCapability('Order.view', 'Bad', 'Signals'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $catalog->registerCapability('bad_key.view', 'Bad', 'Signals'))->toThrow(InvalidArgumentException::class);
    });

    it('registers enums and asserts enum contracts', function (): void {
        $catalog = new PermissionCatalog;
        $catalog->registerEnum(ReportPermission::class, 'Commerce Support');

        expect(array_keys($catalog->capabilities()))->toBe([
            'commerce-support.updateReport',
            'commerce-support.transitionReport',
            'commerce-support.deleteReport',
        ])
            ->and($catalog->capabilities()['commerce-support.deleteReport']['group'])->toBe('Commerce Support')
            ->and(fn () => $catalog->registerEnum(FoundationPlainPermission::class, 'Plain'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $catalog->registerEnum(stdClass::class, 'Plain'))->toThrow(InvalidArgumentException::class);
    });

    it('flushes registered state', function (): void {
        $catalog = new PermissionCatalog;
        $catalog->registerModelActions(User::class, ['viewAny']);
        $catalog->flush();

        expect($catalog->modelActions(User::class))->toBe([])
            ->and($catalog->capabilities())->toBe([])
            ->and($catalog->allPermissionNames())->toBe([]);
    });

    it('registers report permissions through the service provider', function (): void {
        $catalog = app(PermissionCatalog::class);

        expect($catalog->capabilities())->toHaveKeys([
            'commerce-support.updateReport',
            'commerce-support.transitionReport',
            'commerce-support.deleteReport',
        ])
            ->and($catalog->capabilitiesByGroup())->toHaveKey('Commerce Support');
    });
});

describe('FilamentGate and model permission trait', function (): void {
    it('delegates to the gate for explicit users and enum abilities', function (): void {
        $user = User::factory()->create();
        Gate::define('commerce-support.updateReport', static fn (User $actor, mixed $target = null): bool => true);

        expect(FilamentGate::allowsFor($user, ReportPermission::UpdateReport))->toBeTrue()
            ->and(FilamentGate::allowsFor(null, 'commerce-support.updateReport'))->toBeFalse();
    });

    it('resolves the acting user and authorizes through the gate', function (): void {
        $user = User::factory()->create();
        $this->actingAs($user);
        Gate::define('foundation.allowed', static fn (User $actor): bool => true);
        Gate::define('foundation.denied', static fn (User $actor): bool => false);

        expect(FilamentGate::resolveUser())->toBe($user)
            ->and(FilamentGate::allows('foundation.allowed'))->toBeTrue()
            ->and(FilamentGate::allowsAny(['foundation.denied', 'foundation.allowed']))->toBeTrue()
            ->and(fn () => FilamentGate::authorize('foundation.denied'))->toThrow(AuthorizationException::class)
            ->and(FilamentGate::authorize('foundation.allowed')->allowed())->toBeTrue();
    });

    it('checks model permissions through the authorizable gate', function (): void {
        $user = User::factory()->create();
        Gate::define('user.viewAny', static fn (User $actor): bool => true);
        $policy = new FoundationPolicyProbe;

        expect($policy->check($user, User::class, 'viewAny'))->toBeTrue()
            ->and($policy->check($user, User::class, 'delete'))->toBeFalse()
            ->and($policy->check(new stdClass, User::class, 'viewAny'))->toBeFalse();
    });

    it('does not inherit default guard privileges in an unauthenticated panel', function (): void {
        $actor = User::factory()->create();
        $this->actingAs($actor);
        Gate::define('foundation.panelAbility', static fn (): bool => true);

        $guard = Mockery::mock(Guard::class);
        $guard->shouldReceive('user')->andReturn(null);

        $filament = Mockery::mock(FilamentManager::class);
        $filament->shouldReceive('getCurrentPanel')->andReturn(Panel::make()->id('isolated'));
        $filament->shouldReceive('auth')->andReturn($guard);
        app()->instance('filament', $filament);

        expect(FilamentGate::resolveUser())->toBeNull()
            ->and(FilamentGate::allows('foundation.panelAbility'))->toBeFalse();
    });
});
