<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentOrganizations\FilamentOrganizationsTestCase;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\FilamentMembership\EntryPoints\Filament\RelationManagers\ApplicationsRelationManager;
use AIArmada\FilamentMembership\EntryPoints\Filament\RelationManagers\InvitationsRelationManager;
use AIArmada\FilamentMembership\EntryPoints\Filament\RelationManagers\MembershipRelationManager;
use AIArmada\FilamentMembership\EntryPoints\Filament\RelationManagers\MembersRelationManager;
use AIArmada\FilamentOrganizations\Resources\OrganizationResource;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Models\MembershipApplication;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(FilamentOrganizationsTestCase::class);

it('rejects owner assignment and invalid roles on direct submission', function (): void {
    expect(MembershipRelationManager::assignableRoles())->not->toHaveKey('owner')
        ->and(MembershipRelationManager::assignableRole('editor'))->toBe(MemberRole::Editor);
    expect(fn () => MembershipRelationManager::assignableRole('owner'))->toThrow(HttpException::class)
        ->and(fn () => MembershipRelationManager::assignableRole('invalid'))->toThrow(HttpException::class);
});

it('checks both polymorphic subject keys', function (): void {
    $subject = new User;
    $subject->setAttribute('id', 'subject-1');
    $subject->exists = true;
    $application = new MembershipApplication([
        'subject_type' => $subject->getMorphClass(),
        'subject_id' => 'subject-1',
    ]);

    $application->setAttribute('id', 'request-1');
    $application->exists = true;
    $application->syncOriginal();

    MembershipRelationManager::assertSubject($subject, $application);
    $application->subject_id = 'subject-2';
    $application->syncOriginal();
    expect(fn () => MembershipRelationManager::assertSubject($subject, $application))->toThrow(HttpException::class);
    $application->subject_id = 'subject-1';
    $application->subject_type = 'other';
    $application->syncOriginal();
    expect(fn () => MembershipRelationManager::assertSubject($subject, $application))->toThrow(HttpException::class);
});

it('integrates all three reusable managers with organizations', function (): void {
    $relations = OrganizationResource::getRelations();

    foreach ([MembersRelationManager::class, InvitationsRelationManager::class, ApplicationsRelationManager::class] as $base) {
        expect(collect($relations)->contains(fn (string $class): bool => is_subclass_of($class, $base)))->toBeTrue();
    }
});

it('rejects unpersisted subject and request identities', function (): void {
    $subject = new User;
    $application = new MembershipApplication(['subject_type' => $subject->getMorphClass()]);

    expect(fn () => MembershipRelationManager::assertSubject($subject, $application))->toThrow(HttpException::class);
});

it('formats custom mapped role names', function (): void {
    config()->set('membership.role_mapping', ['owner' => 'team_owner', 'editor' => 'content_editor']);

    expect(MembershipRelationManager::roleLabels())->toHaveKey('team_owner', 'Owner')
        ->and(MembershipRelationManager::roleLabels())->toHaveKey('content_editor', 'Editor');
});

it('hides the tab for unauthenticated users and hosts denying with HTTP 403', function (): void {
    $subject = User::factory()->create();
    $allowed = new class extends InvitationsRelationManager
    {
        protected static function authorizeSubject(Model $subject): void {}
    };
    $denied = new class extends InvitationsRelationManager
    {
        protected static function authorizeSubject(Model $subject): void
        {
            abort(403);
        }
    };

    expect($allowed::canViewForRecord($subject, ''))->toBeFalse();

    $this->actingAs($subject);

    expect($allowed::canViewForRecord($subject, ''))->toBeTrue()
        ->and($denied::canViewForRecord($subject, ''))->toBeFalse();
});
