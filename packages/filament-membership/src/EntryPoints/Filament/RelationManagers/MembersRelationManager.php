<?php

declare(strict_types=1);

namespace AIArmada\FilamentMembership\EntryPoints\Filament\RelationManagers;

use AIArmada\Membership\Actions\AddMemberAction;
use AIArmada\Membership\Actions\ChangeMemberRoleAction;
use AIArmada\Membership\Actions\RemoveMemberAction;
use AIArmada\Membership\Enums\MemberRole;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

abstract class MembersRelationManager extends MembershipRelationManager
{
    protected static string $relationship = 'members';

    public function table(Table $table): Table
    {
        $ownerRole = MemberRole::Owner->spatieRoleName();
        $labels = static::roleLabels();
        $actor = Filament::auth()->user();

        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('email')->searchable(),
                TextColumn::make('pivot.role')->badge()->label('Role')
                    ->formatStateUsing(static fn (string $state): string => $labels[$state] ?? $state),
                TextColumn::make('pivot.joined_at')->dateTime()->label('Joined'),
            ])
            ->headerActions($this->allowsDirectAddition() ? [
                Action::make('addMember')
                    ->authorize(fn (): bool => $this->canMutate())
                    ->form([
                        TextInput::make('email')->email()->required(),
                        Select::make('role')->options(static::assignableRoles())->default(MemberRole::Viewer->value)->required(),
                    ])
                    ->action(function (MembersRelationManager $livewire, array $data): void {
                        $subject = $livewire->authorizedSubject();
                        abort_unless($livewire->allowsDirectAddition(), 403);
                        $role = static::assignableRole($data['role'] ?? null);
                        $email = $data['email'] ?? null;
                        abort_unless(is_string($email), 422, 'Unable to add this member.');
                        $email = mb_strtolower(mb_trim($email));
                        abort_unless(mb_strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false, 422, 'Unable to add this member.');
                        $member = $livewire->findEligibleUserByEmail($subject, $email);
                        abort_unless($member instanceof Model, 422, 'Unable to add this member.');

                        $livewire->runMutation(
                            fn () => app(AddMemberAction::class)->handle($subject, $member, $role, requireNew: true),
                            'Unable to add this member.',
                        );
                    }),
            ] : [])
            ->actions([
                Action::make('changeRole')
                    ->authorize(fn (): bool => $this->canMutate())
                    ->form([
                        Select::make('role')->options(static::assignableRoles())->required(),
                    ])
                    ->fillForm(fn (Model $record): array => ['role' => MemberRole::fromSpatieRoleName((string) data_get($record->getRelationValue('pivot'), 'role'))?->value])
                    ->action(function (MembersRelationManager $livewire, Model $record, array $data): void {
                        $subject = $livewire->authorizedSubject();
                        $role = static::assignableRole($data['role'] ?? null);
                        abort_if($record->is($livewire->actor()), 403);
                        $livewire->runMutation(fn () => app(ChangeMemberRoleAction::class)->handle($subject, $record, $role, protectOwner: true));
                    })
                    ->visible(fn (Model $record): bool => (string) data_get($record->getRelationValue('pivot'), 'role') !== $ownerRole && $actor instanceof Model && ! $record->is($actor)),
                Action::make('remove')
                    ->authorize(fn (): bool => $this->canMutate())
                    ->requiresConfirmation()
                    ->action(function (MembersRelationManager $livewire, Model $record): void {
                        $subject = $livewire->authorizedSubject();
                        abort_if($record->is($livewire->actor()), 403);
                        $livewire->runMutation(fn () => app(RemoveMemberAction::class)->handle($subject, $record, protectOwner: true));
                    })
                    ->visible(fn (Model $record): bool => (string) data_get($record->getRelationValue('pivot'), 'role') !== $ownerRole && $actor instanceof Model && ! $record->is($actor)),
            ]);
    }

    protected function allowsDirectAddition(): bool
    {
        return false;
    }

    protected function findEligibleUserByEmail(Model $subject, string $normalizedEmail): ?Model
    {
        return null;
    }
}
