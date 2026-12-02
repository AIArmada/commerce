<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentOrganizations\FilamentOrganizationsTestCase;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\FilamentMembership\EntryPoints\Filament\RelationManagers\MembersRelationManager;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Organizations\Actions\CreateOrganizationAction;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(FilamentOrganizationsTestCase::class);

it('permits explicit host-scoped additions but never changes an existing role through add', function (): void {
    $owner = User::factory()->create();
    $eligible = User::factory()->create(['email' => 'eligible@example.com']);
    $ineligible = User::factory()->create(['email' => 'ineligible@example.com']);
    $subject = CreateOrganizationAction::make()->handle($owner, ['name' => 'Scoped membership']);

    $this->actingAs($owner);

    $manager = new class extends MembersRelationManager
    {
        public Model $eligibleUser;

        public string $eligibleSubject;

        protected static function authorizeSubject(Model $subject): void {}

        protected function allowsDirectAddition(): bool
        {
            return true;
        }

        protected function findEligibleUserByEmail(Model $subject, string $normalizedEmail): ?Model
        {
            if ((string) $subject->getKey() !== $this->eligibleSubject || $normalizedEmail !== $this->eligibleUser->getAttribute('email')) {
                return null;
            }

            return $this->eligibleUser;
        }
    };

    $manager->ownerRecord = $subject;
    $manager->eligibleUser = $eligible;
    $manager->eligibleSubject = (string) $subject->getKey();

    $action = collect($manager->table(Table::make($manager))->getHeaderActions())
        ->firstWhere(fn ($candidate): bool => $candidate->getName() === 'addMember');
    expect($action)->not->toBeNull();

    try {
        $action->livewire($manager)->call([
            'data' => ['email' => ['eligible@example.com'], 'role' => MemberRole::Editor->value],
        ]);

        $this->fail('Non-string email payloads must be rejected.');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(422);
    }

    expect($subject->members()->whereKey($eligible->getKey())->exists())->toBeFalse();

    expect(fn () => $action->livewire($manager)->call([
        'data' => ['email' => 'not-an-email', 'role' => MemberRole::Editor->value],
    ]))->toThrow(HttpException::class, 'Unable to add this member.');

    $action->livewire($manager)->call([
        'data' => ['email' => '  ELIGIBLE@example.com  ', 'role' => MemberRole::Editor->value],
    ]);

    expect($subject->members()->whereKey($eligible->getKey())->exists())->toBeTrue();

    expect(fn () => $action->livewire($manager)->call([
        'data' => ['email' => $eligible->email, 'role' => MemberRole::Viewer->value],
    ]))->toThrow(HttpException::class, 'Unable to add this member.')
        ->and($subject->members()->whereKey($eligible->getKey())->firstOrFail()->getRelationValue('pivot')->role)->toBe(MemberRole::Editor->spatieRoleName());

    expect(fn () => $action->livewire($manager)->call([
        'data' => ['email' => $ineligible->email, 'role' => MemberRole::Viewer->value],
    ]))->toThrow(HttpException::class, 'Unable to add this member.')
        ->and($subject->members()->whereKey($ineligible->getKey())->exists())->toBeFalse();
});
