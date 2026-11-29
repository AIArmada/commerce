<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentOrganizations\FilamentOrganizationsTestCase;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\FilamentOrganizations\Resources\OrganizationResource\RelationManagers\ApplicationsRelationManager;
use AIArmada\Membership\Actions\AddMemberAction;
use AIArmada\Membership\Actions\ApplyForMembershipAction;
use AIArmada\Membership\Enums\ApplicationStatus;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Organizations\Actions\CreateOrganizationAction;
use Filament\Tables\Table;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(FilamentOrganizationsTestCase::class);

it('reviews membership applications through the organization adapter', function (string $operation, ApplicationStatus $status): void {
    $owner = User::factory()->create();
    $applicant = User::factory()->create();
    $org = CreateOrganizationAction::make()->handle($owner, ['name' => 'Application review']);
    $application = app(ApplyForMembershipAction::class)->handle($org, $applicant, 'Join the team');

    $this->actingAs($owner);
    $manager = new ApplicationsRelationManager;
    $manager->ownerRecord = $org;
    $table = $manager->table(Table::make($manager));
    $action = collect($table->getActions())->firstWhere(fn ($candidate): bool => $candidate->getName() === $operation);
    expect($action)->not->toBeNull();

    $data = $operation === 'approve' ? ['role' => MemberRole::Viewer->value, 'note' => 'Approved'] : ['note' => 'Reviewed'];
    $action->livewire($manager)->record($application)->call(['data' => $data]);

    expect($application->fresh()->status)->toBe($status)
        ->and($org->members()->whereKey($applicant->getKey())->exists())->toBe($operation === 'approve');
})->with([
    ['approve', ApplicationStatus::Approved],
    ['reject', ApplicationStatus::Rejected],
    ['cancel', ApplicationStatus::Cancelled],
]);

it('rejects a foreign application before invoking the approval action', function (): void {
    $owner = User::factory()->create();
    $otherOwner = User::factory()->create();
    $applicant = User::factory()->create();
    $org = CreateOrganizationAction::make()->handle($owner, ['name' => 'Home organization']);
    $foreignOrg = CreateOrganizationAction::make()->handle($otherOwner, ['name' => 'Foreign organization']);
    $application = app(ApplyForMembershipAction::class)->handle($foreignOrg, $applicant, 'Join the team');

    $this->actingAs($owner);
    $manager = new ApplicationsRelationManager;
    $manager->ownerRecord = $org;
    $action = collect($manager->table(Table::make($manager))->getActions())->firstWhere(fn ($candidate): bool => $candidate->getName() === 'approve');
    expect($action)->not->toBeNull();
    expect(fn () => $action->livewire($manager)->record($application)->call(['data' => ['role' => MemberRole::Viewer->value]]))->toThrow(HttpException::class);
    expect($application->fresh()->status)->toBe(ApplicationStatus::Pending);
});

it('does not change an existing member role by approving a stale application', function (): void {
    $owner = User::factory()->create();
    $applicant = User::factory()->create();
    $org = CreateOrganizationAction::make()->handle($owner, ['name' => 'Application review']);
    $application = app(ApplyForMembershipAction::class)->handle($org, $applicant, 'Join the team');
    app(AddMemberAction::class)->handle($org, $applicant, MemberRole::Editor);

    $this->actingAs($owner);
    $manager = new ApplicationsRelationManager;
    $manager->ownerRecord = $org;
    $action = collect($manager->table(Table::make($manager))->getActions())->firstWhere(fn ($candidate): bool => $candidate->getName() === 'approve');

    expect(fn () => $action->livewire($manager)->record($application)->call(['data' => ['role' => MemberRole::Viewer->value]]))->toThrow(HttpException::class)
        ->and($application->fresh()->status)->toBe(ApplicationStatus::Pending)
        ->and($org->members()->whereKey($applicant->getKey())->firstOrFail()->getRelationValue('pivot')->role)->toBe(MemberRole::Editor->spatieRoleName());
});
