<?php

declare(strict_types=1);

namespace AIArmada\FilamentDocs\Pages;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\Docs\Contracts\DocumentApprovals;
use AIArmada\Docs\Enums\DocApprovalStatus;
use AIArmada\Docs\Features\Approvals\Models\DocApproval;
use AIArmada\Docs\Models\Doc;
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
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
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

    public static function getNavigationBadgeColor(): string | array | null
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

        // Shared by the navigation badge and the page header; cached per user.
        return (int) OwnerCache::remember(
            OwnerUiScope::resolveOwner(DocApproval::class),
            'filament-docs.pending-approvals.count.' . str_replace(':', '-', (string) $userId),
            30,
            static function () use ($userId): int {
                $query = OwnerUiScope::apply(DocApproval::query(), includeGlobal: false)
                    ->where('assigned_to', $userId)
                    ->where('status', DocApprovalStatus::Pending)
                    ->whereHas('doc', static fn (Builder $query): Builder => OwnerUiScope::apply($query, includeGlobal: false));

                return $query->count();
            },
        );
    }

    public function getTitle(): string | Htmlable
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
                    ->url(fn (DocApproval $record): string => DocResource::getUrl('view', ['record' => $record->doc_id])),

                TextColumn::make('doc.doc_type')
                    ->label(__('Type'))
                    ->badge()
                    ->sortable(),

                TextColumn::make('doc.customer_data.name')
                    ->label(__('Recipient'))
                    ->searchable(),

                TextColumn::make('doc.total_minor')
                    ->label(__('Total'))
                    ->formatStateUsing(fn (int | string $state, DocApproval $record): string => MoneyFormatter::formatMinor((int) $state, $record->doc->currency ?? 'MYR'))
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
                    ->color(fn (DocApproval $record): string => $record->expires_at?->isPast() ? 'danger' : 'gray'),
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
                    ->action(function (DocApproval $record, array $data): void {
                        self::approveApproval($record, $data['comments'] ?? null);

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
                    ->action(function (DocApproval $record, array $data): void {
                        self::rejectApproval($record, $data['comments']);

                        Notification::make()
                            ->title(__('Document Rejected'))
                            ->warning()
                            ->send();
                    }),

                Action::make('view_document')
                    ->label(__('View'))
                    ->icon('heroicon-o-eye')
                    ->url(fn (DocApproval $record): string => DocResource::getUrl('view', ['record' => $record->doc_id])),
            ])
            ->defaultSort('created_at', 'desc')
            ->emptyStateHeading(__('No Pending Approvals'))
            ->emptyStateDescription(__('You have no documents waiting for your approval.'))
            ->emptyStateIcon('heroicon-o-clipboard-document-check');
    }

    /**
     * @return Builder<DocApproval>
     */
    protected function getTableQuery(): Builder
    {
        $userId = Auth::id();

        if (! $userId) {
            return DocApproval::query()->whereRaw('1 = 0');
        }

        $query = OwnerUiScope::apply(DocApproval::query(), includeGlobal: false)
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

    private static function approveApproval(DocApproval $approval, ?string $comments): void
    {
        self::assertCanActOnApproval($approval);
        DocsOwnerScope::assertCanMutateRecord($approval, 'Approval not found.');

        app(DocumentApprovals::class)->decide((string) $approval->doc_id, (string) $approval->getKey(), (string) Auth::id(), true, $comments);
    }

    private static function rejectApproval(DocApproval $approval, string $comments): void
    {
        self::assertCanActOnApproval($approval);
        DocsOwnerScope::assertCanMutateRecord($approval, 'Approval not found.');

        app(DocumentApprovals::class)->decide((string) $approval->doc_id, (string) $approval->getKey(), (string) Auth::id(), false, $comments);
    }

    private static function assertCanActOnApproval(DocApproval $approval): void
    {
        $userId = Auth::id();

        abort_unless($userId !== null, 403);
        abort_unless((string) $approval->assigned_to === (string) $userId, 403);
        abort_unless($approval->status === DocApprovalStatus::Pending, 403);

        $doc = OwnerUiScope::apply(Doc::query(), includeGlobal: false)
            ->whereKey($approval->doc_id)
            ->first();

        abort_if(! $doc instanceof Doc, 404);
    }
}
