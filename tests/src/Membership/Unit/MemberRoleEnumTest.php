<?php

declare(strict_types=1);

use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Tests\MembershipTestCase;

uses(MembershipTestCase::class);

it('maps admin role via spatieRoleName', function (): void {
    config()->set('membership.role_mapping', [
        'admin' => 'admin',
        'editor' => 'editor',
        'viewer' => 'viewer',
    ]);

    expect(MemberRole::Admin->spatieRoleName())->toBe('admin');
});

it('maps editor role via spatieRoleName', function (): void {
    expect(MemberRole::Editor->spatieRoleName())->toBe('editor');
});

it('maps viewer role via spatieRoleName', function (): void {
    expect(MemberRole::Viewer->spatieRoleName())->toBe('viewer');
});

it('maps back from spatie role name', function (): void {
    expect(MemberRole::fromSpatieRoleName('admin'))->toBe(MemberRole::Admin);
    expect(MemberRole::fromSpatieRoleName('editor'))->toBe(MemberRole::Editor);
    expect(MemberRole::fromSpatieRoleName('viewer'))->toBe(MemberRole::Viewer);
});

it('returns null for unknown spatie role name', function (): void {
    expect(MemberRole::fromSpatieRoleName('super_admin'))->toBeNull();
});

it('supports custom role mapping', function (): void {
    config()->set('membership.role_mapping', [
        'admin' => 'super_admin',
        'editor' => 'content_editor',
        'viewer' => 'read_only',
    ]);

    expect(MemberRole::Admin->spatieRoleName())->toBe('super_admin');
    expect(MemberRole::Editor->spatieRoleName())->toBe('content_editor');
    expect(MemberRole::Viewer->spatieRoleName())->toBe('read_only');
});

it('maps back from custom spatie role name', function (): void {
    config()->set('membership.role_mapping', [
        'admin' => 'super_admin',
        'editor' => 'content_editor',
        'viewer' => 'read_only',
    ]);

    expect(MemberRole::fromSpatieRoleName('super_admin'))->toBe(MemberRole::Admin);
    expect(MemberRole::fromSpatieRoleName('content_editor'))->toBe(MemberRole::Editor);
    expect(MemberRole::fromSpatieRoleName('read_only'))->toBe(MemberRole::Viewer);
});

it('round trips omitted role mappings using their default names', function (): void {
    config()->set('membership.role_mapping', ['admin' => 'team_admin']);

    foreach (MemberRole::cases() as $role) {
        expect(MemberRole::fromSpatieRoleName($role->spatieRoleName()))->toBe($role);
    }
});

it('rejects ambiguous configured role names rather than choosing a role', function (): void {
    config()->set('membership.role_mapping', ['admin' => 'owner']);

    expect(fn () => MemberRole::fromSpatieRoleName('owner'))
        ->toThrow(LogicException::class, 'Membership role mapping must be unique.');
});

it('rejects ambiguous mappings before resolving any forward role name', function (): void {
    config()->set('membership.role_mapping', ['viewer' => 'OWNER']);

    expect(fn () => MemberRole::Viewer->spatieRoleName())
        ->toThrow(LogicException::class, 'Membership role mapping must be unique.')
        ->and(fn () => MemberRole::Editor->spatieRoleName())
        ->toThrow(LogicException::class, 'Membership role mapping must be unique.');
});

it('rejects malformed configured role names', function (mixed $name): void {
    config()->set('membership.role_mapping', ['viewer' => $name]);

    expect(fn () => MemberRole::Admin->spatieRoleName())->toThrow(LogicException::class);
})->with(['', '   ', ' viewer ', 123, false]);
