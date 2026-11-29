<?php

declare(strict_types=1);

namespace AIArmada\FilamentMembership\EntryPoints\Filament\RelationManagers;

use AIArmada\Membership\Actions\AddMemberAction;
use AIArmada\Membership\Actions\ChangeMemberRoleAction;
use AIArmada\Membership\Actions\RemoveMemberAction;
use AIArmada\Membership\Enums\MemberRole;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

abstract class MembersRelationManager extends MembershipRelationManager
{
    protected static string $relationship = 'members';

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('email')->searchable(),
                TextColumn::make('pivot.role')->badge()->label('Role'),
                TextColumn::make('pivot.joined_at')->dateTime()->label('Joined'),
            ])
            ->headerActions([
                Action::make('addMember')
                    ->form([
                        TextInput::make('email')->email()->required(),
                        Select::make('role')->options(static::assignableRoles())->default(MemberRole::Viewer->value)->required(),
                    ])
                    ->action(function (MembersRelationManager $livewire, array $data): void {
                        $subject = $livewire->authorizedSubject();

                        $email = mb_strtolower(mb_trim((string) ($data['email'] ?? '')));
                        abort_if($email === '', 422, 'Unable to add this member.');
                        $member = $livewire->eligibleUsers($subject)
                            ->whereRaw('LOWER(email) = ?', [$email])
                            ->limit(2)
                            ->get();

                        abort_unless($member->count() === 1, 422, 'Unable to add this member.');
                        $member = $member->first();
                        abort_unless($member instanceof Model, 422, 'Unable to add this member.');
                        app(AddMemberAction::class)->handle($subject, $member, static::assignableRole($data['role'] ?? null));
                    }),
            ])
            ->actions([
                Action::make('changeRole')
                    ->form([
                        Select::make('role')->options(static::assignableRoles())->required(),
                    ])
                    ->fillForm(fn (Model $record): array => ['role' => MemberRole::fromSpatieRoleName((string) data_get($record->getRelationValue('pivot'), 'role'))?->value])
                    ->action(function (MembersRelationManager $livewire, Model $record, array $data): void {
                        $subject = $livewire->authorizedSubject();
                        $record = $livewire->mutableMember($subject, $record);
                        app(ChangeMemberRoleAction::class)->handle($subject, $record, static::assignableRole($data['role'] ?? null));
                    })
                    ->visible(fn (Model $record): bool => (string) data_get($record->getRelationValue('pivot'), 'role') !== MemberRole::Owner->spatieRoleName()),
                Action::make('remove')
                    ->requiresConfirmation()
                    ->action(function (MembersRelationManager $livewire, Model $record): void {
                        $subject = $livewire->authorizedSubject();
                        $record = $livewire->mutableMember($subject, $record);
                        app(RemoveMemberAction::class)->handle($subject, $record);
                    })
                    ->visible(fn (Model $record): bool => (string) data_get($record->getRelationValue('pivot'), 'role') !== MemberRole::Owner->spatieRoleName()),
            ]);
    }

    /** @return Builder<Model> */
    abstract protected function eligibleUsers(Model $subject): Builder;

    /** @return BelongsToMany<Model, Model> */
    abstract protected function memberRelationship(Model $subject): BelongsToMany;

    private function mutableMember(Model $subject, Model $record): Model
    {
        $member = $this->memberRelationship($subject)->whereKey($record->getKey())->firstOrFail();
        $role = MemberRole::fromSpatieRoleName((string) data_get($member->getRelationValue('pivot'), 'role'));
        abort_unless($role !== null && $role !== MemberRole::Owner, 403);

        return $member;
    }
}
