<?php

declare(strict_types=1);

namespace AIArmada\FilamentMembership\EntryPoints\Filament\RelationManagers;

use AIArmada\Membership\Actions\ApproveMembershipApplicationAction;
use AIArmada\Membership\Actions\CancelMembershipApplicationAction;
use AIArmada\Membership\Actions\RejectMembershipApplicationAction;
use AIArmada\Membership\Enums\ApplicationStatus;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Models\MembershipApplication;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

abstract class ApplicationsRelationManager extends MembershipRelationManager
{
    protected static string $relationship = 'applications';

    public function table(Table $table): Table
    {
        $labels = static::roleLabels();

        return $table
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['applicant', 'reviewer']))
            ->columns([
                TextColumn::make('applicant.name')->searchable(),
                TextColumn::make('applicant.email')->searchable(),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(static fn (ApplicationStatus $state): string => $state->label())
                    ->color(static fn (ApplicationStatus $state): string => match ($state) {
                        ApplicationStatus::Pending => 'warning',
                        ApplicationStatus::Approved => 'success',
                        ApplicationStatus::Rejected => 'danger',
                        ApplicationStatus::Cancelled => 'gray',
                    }),
                TextColumn::make('justification')->limit(100)->wrap(),
                TextColumn::make('granted_role')->badge()->placeholder('-')
                    ->formatStateUsing(static fn (string $state): string => $labels[$state] ?? $state),
                TextColumn::make('reviewer.name'),
                TextColumn::make('created_at')->dateTime()->sortable(),
                TextColumn::make('reviewed_at')->dateTime(),
            ])
            ->filters([
                SelectFilter::make('status')->options(collect(ApplicationStatus::cases())->mapWithKeys(
                    static fn (ApplicationStatus $status): array => [$status->value => $status->label()],
                )->all()),
            ])
            ->actions([
                Action::make('approve')
                    ->authorize(fn (): bool => $this->canMutate())
                    ->color('success')
                    ->visible(fn (MembershipApplication $record): bool => $record->status === ApplicationStatus::Pending)
                    ->form([
                        Select::make('role')->options(static::assignableRoles())->default(MemberRole::Viewer->value)->required(),
                        Textarea::make('note')->maxLength(5000),
                    ])
                    ->requiresConfirmation()
                    ->action(function (ApplicationsRelationManager $livewire, MembershipApplication $record, array $data): void {
                        static::assertSubject($livewire->authorizedSubject(), $record);
                        $role = static::assignableRole($data['role'] ?? null);
                        $note = $data['note'] ?? null;
                        abort_unless($note === null || is_string($note), 422);
                        $livewire->runMutation(fn () => app(ApproveMembershipApplicationAction::class)->handle($record, $livewire->actor(), $role, $note));
                    }),
                Action::make('reject')
                    ->authorize(fn (): bool => $this->canMutate())
                    ->color('danger')
                    ->visible(fn (MembershipApplication $record): bool => $record->status === ApplicationStatus::Pending)
                    ->form([Textarea::make('note')->maxLength(5000)])
                    ->requiresConfirmation()
                    ->action(function (ApplicationsRelationManager $livewire, MembershipApplication $record, array $data): void {
                        static::assertSubject($livewire->authorizedSubject(), $record);
                        $note = $data['note'] ?? null;
                        abort_unless($note === null || is_string($note), 422);
                        $livewire->runMutation(fn () => app(RejectMembershipApplicationAction::class)->handle($record, $livewire->actor(), $note));
                    }),
                Action::make('cancel')
                    ->authorize(fn (): bool => $this->canMutate())
                    ->color('danger')
                    ->visible(fn (MembershipApplication $record): bool => $record->status === ApplicationStatus::Pending)
                    ->requiresConfirmation()
                    ->action(function (ApplicationsRelationManager $livewire, MembershipApplication $record): void {
                        static::assertSubject($livewire->authorizedSubject(), $record);
                        $livewire->runMutation(fn () => app(CancelMembershipApplicationAction::class)->handle($record, $livewire->actor()));
                    }),
            ]);
    }
}
