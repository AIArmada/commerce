<?php

declare(strict_types=1);

namespace AIArmada\FilamentDocs\Pages;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\Docs\Enums\DocApprovalStatus;
use AIArmada\Docs\Features\Approvals\Api\ApprovalsApi;
use AIArmada\Docs\Models\Doc;
use Carbon\CarbonImmutable;
use AIArmada\FilamentDocs\Resources\DocResource;
use AIArmada\FilamentDocs\Support\DocPermissions;
use AIArmada\FilamentDocs\Support\DocsOwnerScope;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

final class PendingApprovalsPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-clipboard-document-check';

    /** @var view-string */
    protected string $view = 'filament-docs::pages.pending-approvals';

    public static function getNavigationLabel(): string
    {
        return __('Pending Approvals');
    }

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-docs.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return config('filament-docs.resources.navigation_sort.pending_approvals', 15);
    }

    public static function getNavigationBadge(): ?string
    {
        $count = static::getPendingApprovalsCount();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'warning';
    }

    public static function canAccess(): bool
    {
        return DocPermissions::allows(DocPermissions::DOCUMENT_APPROVAL, 'viewAny');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public static function getPendingApprovalsCount(): int
    {
        $userId = Auth::id();

        if (! $userId) {
            return 0;
        }

        return (int) OwnerCache::remember(
            OwnerUiScope::resolveOwner(ModelClassGuard::assertModelClass(app(ApprovalsApi::class)->approvalModelClass())),
            'filament-docs.pending-approvals.count.' . str_replace(':', '-', (string) $userId),
            30,
            static fn (): int => app(ApprovalsApi::class)->pendingCountForAssignee((string) $userId),
        );
    }

    public function getTitle(): string
    {
        return __('My Pending Approvals');
    }

    public function table(Table $table): Table
    {
        return $table
            ->query($this->getTableQuery())
            ->columns([
                TextColumn::make('doc.doc_number')
                    ->label(__('Document'))
                    ->searchable()
                    ->sortable()
                    ->url(fn (Model $record): string => DocResource::getUrl('view', ['record' => $record->getAttribute('doc_id')])),

                TextColumn::make('doc.doc_type')
                    ->label(__('Type'))
                    ->badge()
                    ->sortable(),

                TextColumn::make('doc.customer_data.name')
                    ->label(__('Recipient'))
                    ->searchable(),

                TextColumn::make('doc.total_minor')
                    ->label(__('Total'))
                    ->formatStateUsing(fn (int | string $state, Model $record): string => MoneyFormatter::formatMinor((int) $state, self::docCurrency($record)))
                    ->sortable(),

                TextColumn::make('requestedBy.name')
                    ->label(__('Requested By'))
                    ->searchable(),

                TextColumn::make('created_at')
                    ->label(__('Requested At'))
                    ->dateTime()
                    ->sortable(),

                TextColumn::make('expires_at')
                    ->label(__('Expires'))
                    ->dateTime()
                    ->sortable()
                    ->color(static function (Model $record): string {
                        $expiresAt = $record->getAttribute('expires_at');

                        return $expiresAt instanceof CarbonImmutable && $expiresAt->isPast() ? 'danger' : 'gray';
                    }),
            ])
            ->filters([
                SelectFilter::make('doc_type')
                    ->label(__('Document Type'))
                    ->options(fn (): array => OwnerUiScope::apply(Doc::query(), includeGlobal: false)
                        ->distinct()
                        ->pluck('doc_type', 'doc_type')
                        ->toArray())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->whereHas('doc', fn (Builder $docQuery): Builder => $docQuery->where('doc_type', $data['value']))
                        : $query),
            ])
            ->actions([
                Action::make('approve')
                    ->label(__('Approve'))
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->requiresConfirmation()
                    ->form([
                        Textarea::make('comments')
                            ->label(__('Comments'))
                            ->rows(3),
                    ])
                    ->action(function (Model $record, array $data): void {
                        self::approveApproval($record, is_string($data['comments'] ?? null) ? $data['comments'] : null);

                        Notification::make()
                            ->title(__('Document Approved'))
                            ->success()
                            ->send();
                    }),

                Action::make('reject')
                    ->label(__('Reject'))
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->form([
                        Textarea::make('comments')
                            ->label(__('Reason for Rejection'))
                            ->required()
                            ->rows(3),
                    ])
                    ->action(function (Model $record, array $data): void {
                        self::rejectApproval($record, (string) ($data['comments'] ?? ''));

                        Notification::make()
                            ->title(__('Document Rejected'))
                            ->warning()
                            ->send();
                    }),

                Action::make('view_document')
                    ->label(__('View'))
                    ->icon('heroicon-o-eye')
                    ->url(fn (Model $record): string => DocResource::getUrl('view', ['record' => $record->getAttribute('doc_id')])),
            ])
            ->defaultSort('created_at', 'desc')
            ->emptyStateHeading(__('No Pending Approvals'))
            ->emptyStateDescription(__('You have no documents waiting for your approval.'))
            ->emptyStateIcon('heroicon-o-clipboard-document-check');
    }

    protected function getTableQuery(): Builder
    {
        $model = ModelClassGuard::assertModelClass(app(ApprovalsApi::class)->approvalModelClass());
        $userId = Auth::id();

        if (! $userId) {
            return $model::query()->whereRaw('1 = 0');
        }

        $query = OwnerUiScope::apply($model::query(), includeGlobal: false)
            ->with(['doc', 'requestedBy'])
            ->where('assigned_to', $userId)
            ->where('status', DocApprovalStatus::Pending);

        return $query->whereHas('doc', static fn (Builder $query): Builder => OwnerUiScope::apply($query, includeGlobal: false));
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('refresh')
                ->label(__('Refresh'))
                ->icon('heroicon-o-arrow-path')
                ->action(fn () => $this->resetTable()),
        ];
    }

    private static function approveApproval(Model $approval, ?string $comments): void
    {
        self::assertCanActOnApproval($approval);
        DocsOwnerScope::assertCanMutateRecord($approval, 'Approval not found.');

        app(ApprovalsApi::class)->decideApproval((string) $approval->getAttribute('doc_id'), (string) $approval->getKey(), (string) Auth::id(), true, $comments);
    }

    private static function rejectApproval(Model $approval, string $comments): void
    {
        self::assertCanActOnApproval($approval);
        DocsOwnerScope::assertCanMutateRecord($approval, 'Approval not found.');

        app(ApprovalsApi::class)->decideApproval((string) $approval->getAttribute('doc_id'), (string) $approval->getKey(), (string) Auth::id(), false, $comments);
    }

    private static function assertCanActOnApproval(Model $approval): void
    {
        $userId = Auth::id();

        abort_unless($userId !== null, 403);
        abort_unless((string) $approval->getAttribute('assigned_to') === (string) $userId, 403);
        abort_unless($approval->getAttribute('status') === DocApprovalStatus::Pending, 403);

        $doc = OwnerUiScope::apply(Doc::query(), includeGlobal: false)
            ->whereKey($approval->getAttribute('doc_id'))
            ->first();

        abort_if(! $doc instanceof Doc, 404);
    }

    private static function docCurrency(Model $record): string
    {
        $doc = $record->getRelationValue('doc');

        if ($doc instanceof Model) {
            $currency = $doc->getAttribute('currency');

            if (is_string($currency) && $currency !== '') {
                return $currency;
            }
        }

        return 'MYR';
    }
}
