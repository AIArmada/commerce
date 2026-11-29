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
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['applicant', 'reviewer']))
            ->columns([
                TextColumn::make('applicant.name')->searchable(),
                TextColumn::make('status')->badge(),
                TextColumn::make('justification')->limit(100)->wrap(),
                TextColumn::make('granted_role')->badge(),
                TextColumn::make('reviewer.name'),
                TextColumn::make('created_at')->dateTime()->sortable(),
                TextColumn::make('reviewed_at')->dateTime(),
            ])
            ->filters([
                SelectFilter::make('status')->options(collect(ApplicationStatus::cases())->mapWithKeys(
                    static fn (ApplicationStatus $status): array => [$status->value => ucfirst($status->value)],
                )->all()),
            ])
            ->actions([
                Action::make('approve')
                    ->color('success')
                    ->visible(fn (MembershipApplication $record): bool => $record->status === ApplicationStatus::Pending)
                    ->form([
                        Select::make('role')->options(static::assignableRoles())->default(MemberRole::Viewer->value)->required(),
                        Textarea::make('note')->maxLength(5000),
                    ])
                    ->requiresConfirmation()
                    ->action(function (MembershipApplication $record, array $data): void {
                        static::assertSubject($this->authorizedSubject(), $record);
                        app(ApproveMembershipApplicationAction::class)->handle($record, $this->actor(), static::assignableRole($data['role'] ?? null), $data['note'] ?? null);
                    }),
                Action::make('reject')
                    ->color('danger')
                    ->visible(fn (MembershipApplication $record): bool => $record->status === ApplicationStatus::Pending)
                    ->form([Textarea::make('note')->maxLength(5000)])
                    ->requiresConfirmation()
                    ->action(function (MembershipApplication $record, array $data): void {
                        static::assertSubject($this->authorizedSubject(), $record);
                        app(RejectMembershipApplicationAction::class)->handle($record, $this->actor(), $data['note'] ?? null);
                    }),
                Action::make('cancel')
                    ->color('danger')
                    ->visible(fn (MembershipApplication $record): bool => $record->status === ApplicationStatus::Pending)
                    ->requiresConfirmation()
                    ->action(function (MembershipApplication $record): void {
                        static::assertSubject($this->authorizedSubject(), $record);
                        app(CancelMembershipApplicationAction::class)->handle($record, $this->actor());
                    }),
            ]);
    }
}
