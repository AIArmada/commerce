<?php

declare(strict_types=1);

namespace AIArmada\FilamentEvents\Pages;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Events\Contracts\EventApprovalWorkflow;
use AIArmada\Events\Features\Governance\Api\GovernanceApi;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use UnitEnum;

final class ApprovalQueue extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-check-badge';

    protected static ?string $title = 'Approval Queue';

    protected static ?string $slug = 'events/approvals';

    public function table(Table $table): Table
    {
        $governance = app(GovernanceApi::class);
        $submissionClass = $governance->submissionModelClass();
        $approvalClass = $governance->approvalRequestModelClass();

        return $table
            ->query(fn (): Builder => $approvalClass::query()
                ->whereHasMorph(
                    'approvable',
                    [$submissionClass],
                    fn (Builder $query): Builder => $query->whereHas('event', fn (Builder $eventQuery): Builder => OwnerUiScope::apply($eventQuery, includeGlobal: false)),
                )
                ->with(['approvable' => static function (Relation $relation) use ($submissionClass): void {
                    assert($relation instanceof MorphTo);
                    $relation->morphWith([$submissionClass => ['event.owner']]);
                }]))
            ->columns([
                TextColumn::make('approvable_type')->badge()->label('Type'),
                TextColumn::make('approvable_id')->label('Subject ID'),
                TextColumn::make('status')->badge()->colors([
                    'warning' => 'pending',
                    'success' => 'approved',
                    'danger' => 'rejected',
                ]),
                TextColumn::make('requested_by_type')->badge()->label('Requested By Type'),
                TextColumn::make('assigned_to_type')->badge()->label('Assigned To'),
                TextColumn::make('created_at')->dateTime()->sortable(),
                TextColumn::make('approved_at')->dateTime()->placeholder('—'),
                TextColumn::make('rejected_at')->dateTime()->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected']),
                SelectFilter::make('approvable_type')
                    ->options([$governance->submissionMorphClass() => 'Event Submission']),
            ])
            ->actions([
                Action::make('approve')
                    ->label('Approve')
                    ->icon('heroicon-o-check')
                    ->color('success')
                    ->form([
                        Textarea::make('notes')->label('Approval Notes'),
                    ])
                    ->authorize(fn (Model $record): bool => $this->canModerateSubmission($record))
                    ->action(function (array $data, Model $record): void {
                        try {
                            app(EventApprovalWorkflow::class)->approve((string) $record->getKey(), Filament::auth()->user(), $data['notes'] ?? null);
                        } catch (InvalidArgumentException | ModelNotFoundException) {
                            $this->notifyStaleApproval();
                        }
                    })
                    ->visible(fn (Model $record): bool => $record->getAttribute('status') === 'pending'),
                Action::make('reject')
                    ->label('Reject')
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->form([
                        Textarea::make('reason')->label('Rejection Reason')->required(),
                        Textarea::make('notes')->label('Internal Notes'),
                    ])
                    ->authorize(fn (Model $record): bool => $this->canModerateSubmission($record))
                    ->action(function (array $data, Model $record): void {
                        try {
                            app(EventApprovalWorkflow::class)->reject((string) $record->getKey(), Filament::auth()->user(), $data['reason'], $data['notes'] ?? null);
                        } catch (InvalidArgumentException | ModelNotFoundException) {
                            $this->notifyStaleApproval();
                        }
                    })
                    ->visible(fn (Model $record): bool => $record->getAttribute('status') === 'pending'),
                Action::make('assignToMe')
                    ->label('Assign to Me')
                    ->icon('heroicon-o-user')
                    ->color('info')
                    ->authorize(fn (Model $record): bool => $this->canModerateSubmission($record))
                    ->action(function (Model $record): void {
                        try {
                            app(EventApprovalWorkflow::class)->assignToActor((string) $record->getKey(), Filament::auth()->user());
                        } catch (InvalidArgumentException | ModelNotFoundException) {
                            $this->notifyStaleApproval();
                        }
                    })
                    ->visible(fn (Model $record): bool => $record->getAttribute('status') === 'pending'),
            ])
            ->defaultSort('created_at', 'asc');
    }

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-events.navigation.group');
    }

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user !== null
            && parent::canAccess()
            && Gate::forUser($user)->allows('viewAny', app(GovernanceApi::class)->submissionModelClass());
    }

    private function canModerateSubmission(Model $record): bool
    {
        $user = Filament::auth()->user();

        if ($user === null) {
            return false;
        }

        $submission = $record->getRelationValue('approvable');

        if (! $submission instanceof Model
            || $submission->getMorphClass() !== app(GovernanceApi::class)->submissionMorphClass()
            || $submission->getAttribute('event_id') === null) {
            return false;
        }

        return Gate::forUser($user)->allows('update', $submission);
    }

    private function notifyStaleApproval(): void
    {
        Notification::make()
            ->title('Approval request changed')
            ->body('This approval request is no longer pending.')
            ->warning()
            ->send();
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                EmbeddedTable::make(),
            ]);
    }
}
