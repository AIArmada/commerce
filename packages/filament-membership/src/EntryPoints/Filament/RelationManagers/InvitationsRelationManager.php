<?php

declare(strict_types=1);

namespace AIArmada\FilamentMembership\EntryPoints\Filament\RelationManagers;

use AIArmada\Membership\Actions\InviteMemberAction;
use AIArmada\Membership\Actions\RevokeInvitationAction;
use AIArmada\Membership\Enums\InvitationStatus;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Models\MembershipInvitation;
use AIArmada\Membership\Support\InvitationChannelManager;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

abstract class InvitationsRelationManager extends MembershipRelationManager
{
    protected static string $relationship = 'invitations';

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('channel')->badge(),
                TextColumn::make('recipient')->searchable(),
                TextColumn::make('status')->badge(),
                TextColumn::make('role')->badge(),
                TextColumn::make('expires_at')->dateTime(),
                TextColumn::make('accepted_at')->dateTime()->placeholder('-'),
                TextColumn::make('revoked_at')->dateTime()->placeholder('-'),
            ])
            ->headerActions([
                Action::make('invite')
                    ->form([
                        Select::make('channel')
                            ->options(fn (): array => app(InvitationChannelManager::class)->options())
                            ->default(fn (): string => app(InvitationChannelManager::class)->defaultChannelName())
                            ->required(),
                        TextInput::make('recipient')->required()->maxLength(255),
                        Select::make('role')->options(static::assignableRoles())->default(MemberRole::Viewer->value)->required(),
                    ])
                    ->action(function (InvitationsRelationManager $livewire, array $data): void {
                        $subject = $livewire->authorizedSubject();
                        $actor = $livewire->actor();
                        app(InviteMemberAction::class)->handle(
                            $subject,
                            $data['recipient'],
                            static::assignableRole($data['role'] ?? null),
                            $actor,
                            null,
                            $data['channel'],
                        );
                    }),
            ])
            ->actions([
                Action::make('revoke')
                    ->label('Revoke')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (MembershipInvitation $record): bool => $record->status === InvitationStatus::Pending && ! $record->isExpired())
                    ->action(function (InvitationsRelationManager $livewire, MembershipInvitation $record): void {
                        $subject = $livewire->authorizedSubject();
                        static::assertSubject($subject, $record);
                        app(RevokeInvitationAction::class)->handle($record, $livewire->actor());
                    }),
            ]);
    }
}
