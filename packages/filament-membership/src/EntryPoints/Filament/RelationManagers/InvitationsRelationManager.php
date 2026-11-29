<?php

declare(strict_types=1);

namespace AIArmada\FilamentMembership\EntryPoints\Filament\RelationManagers;

use AIArmada\Membership\Actions\InviteMemberAction;
use AIArmada\Membership\Actions\RevokeInvitationAction;
use AIArmada\Membership\Enums\InvitationStatus;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Models\MembershipInvitation;
use AIArmada\Membership\Support\InvitationChannelManager;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

abstract class InvitationsRelationManager extends MembershipRelationManager
{
    protected static string $relationship = 'invitations';

    public function table(Table $table): Table
    {
        $labels = static::roleLabels();
        $channels = app(InvitationChannelManager::class);

        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('channel')->badge()
                    ->formatStateUsing(static fn (string $state): string => $channels->hasChannel($state) ? $channels->channel($state)->label() : $state),
                TextColumn::make('recipient')->searchable(),
                TextColumn::make('status')->badge()
                    ->getStateUsing(static fn (MembershipInvitation $record): string => static::effectiveStatus($record)->label())
                    ->color(static fn (string $state): string => match ($state) {
                        'Accepted' => 'success',
                        'Revoked' => 'danger',
                        'Expired' => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('role')->badge()
                    ->formatStateUsing(static fn (string $state): string => $labels[$state] ?? $state),
                TextColumn::make('expires_at')->dateTime(),
                TextColumn::make('accepted_at')->dateTime()->placeholder('-'),
                TextColumn::make('revoked_at')->dateTime()->placeholder('-'),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(collect(InvitationStatus::cases())->mapWithKeys(static fn (InvitationStatus $status): array => [$status->value => $status->label()])->all())
                    ->query(static function (Builder $query, array $data): Builder {
                        $status = InvitationStatus::tryFrom((string) ($data['value'] ?? ''));

                        return match ($status) {
                            InvitationStatus::Expired => $query->where(fn (Builder $nested): Builder => $nested->where('status', InvitationStatus::Expired)->orWhere(fn (Builder $pending): Builder => $pending->where('status', InvitationStatus::Pending)->where('expires_at', '<=', CarbonImmutable::now()))),
                            InvitationStatus::Pending => $query->where('status', InvitationStatus::Pending)->where(fn (Builder $nested): Builder => $nested->whereNull('expires_at')->orWhere('expires_at', '>', CarbonImmutable::now())),
                            null => $query,
                            default => $query->where('status', $status),
                        };
                    }),
            ])
            ->headerActions([
                Action::make('invite')
                    ->authorize(fn (): bool => $this->canMutate())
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
                        $channel = $data['channel'] ?? null;
                        abort_unless(is_string($channel) && app(InvitationChannelManager::class)->hasChannel($channel), 422, 'Invalid invitation channel.');
                        $recipient = $data['recipient'] ?? null;
                        abort_unless(is_string($recipient), 422, 'Invalid invitation recipient.');
                        $role = static::assignableRole($data['role'] ?? null);
                        $livewire->runMutation(fn () => app(InviteMemberAction::class)->handle(
                            $subject,
                            $recipient,
                            $role,
                            $actor,
                            null,
                            $channel,
                        ), 'Unable to send this invitation. Check the recipient and channel.');
                    }),
            ])
            ->actions([
                Action::make('revoke')
                    ->authorize(fn (): bool => $this->canMutate())
                    ->label('Revoke')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (MembershipInvitation $record): bool => $record->status === InvitationStatus::Pending && ! $record->isExpired())
                    ->action(function (InvitationsRelationManager $livewire, MembershipInvitation $record): void {
                        $subject = $livewire->authorizedSubject();
                        static::assertSubject($subject, $record);
                        abort_unless($record->isValid(), 422, 'This invitation is no longer pending.');
                        $livewire->runMutation(fn () => app(RevokeInvitationAction::class)->handle($record, $livewire->actor()));
                    }),
            ]);
    }

    public static function effectiveStatus(MembershipInvitation $record): InvitationStatus
    {
        return $record->isExpired() ? InvitationStatus::Expired : $record->status;
    }
}
