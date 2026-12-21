<?php

declare(strict_types=1);

namespace AIArmada\FilamentDocs\Resources\DocResource\Tables;

use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\Docs\Contracts\DocServiceInterface;
use AIArmada\Docs\Contracts\DocumentLifecycle;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\States\Cancelled;
use AIArmada\Docs\States\DocStatus;
use AIArmada\Docs\States\Draft;
use AIArmada\Docs\States\Paid;
use AIArmada\Docs\States\Pending;
use AIArmada\Docs\States\Refunded;
use AIArmada\FilamentDocs\Actions\RecordPaymentAction;
use AIArmada\FilamentDocs\Exports\DocExporter;
use AIArmada\FilamentDocs\Support\DocBulkActions;
use AIArmada\FilamentDocs\Support\DocsOwnerScope;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ExportAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

final class DocsTable
{
    public static function configure(Table $table): Table
    {
        $docTypes = config('docs.types', []);

        if (! is_array($docTypes)) {
            $docTypes = [];
        }

        $docTypeOptions = collect($docTypes)
            ->keys()
            ->mapWithKeys(static fn (string $type): array => [$type => Str::headline($type)])
            ->all();

        return $table
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with('template'))
            ->columns([
                TextColumn::make('doc_number')
                    ->label('Number')
                    ->searchable()
                    ->sortable()
                    ->copyable()
                    ->tooltip('Click to copy'),

                TextColumn::make('doc_type')
                    ->label('Type')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ucfirst($state))
                    ->color('gray')
                    ->sortable(),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (DocStatus $state): string => $state->color())
                    ->sortable(),

                TextColumn::make('customer_data.name')
                    ->label('Customer')
                    ->searchable()
                    ->limit(30),

                TextColumn::make('total_minor')
                    ->label('Total')
                    ->formatStateUsing(fn (int | string $state, Doc $record): string => MoneyFormatter::formatMinor((int) $state, $record->currency))
                    ->sortable()
                    ->alignEnd(),

                TextColumn::make('issue_date')
                    ->label('Issue Date')
                    ->date()
                    ->sortable(),

                TextColumn::make('due_date')
                    ->label('Due Date')
                    ->date()
                    ->sortable()
                    ->color(fn (Doc $record): string => $record->isOverdue() ? 'danger' : 'gray')
                    ->toggleable(),

                TextColumn::make('template.name')
                    ->label('Template')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('doc_type')
                    ->label('Type')
                    ->options($docTypeOptions),

                SelectFilter::make('status')
                    ->label('Status')
                    ->options(DocStatus::options()),

                Filter::make('overdue')
                    ->label('Overdue')
                    ->query(
                        fn (Builder $query): Builder => $query
                            ->where('due_date', '<', CarbonImmutable::now())
                            ->whereNotIn('status', [DocStatus::normalize(Paid::class), DocStatus::normalize(Cancelled::class), DocStatus::normalize(Refunded::class)])
                    ),

                Filter::make('paid')
                    ->label('Paid')
                    ->query(fn (Builder $query): Builder => $query->where('status', DocStatus::normalize(Paid::class))),

                Filter::make('has_pdf')
                    ->label('Has PDF')
                    ->query(fn (Builder $query): Builder => $query->whereNotNull('pdf_path')),

                Filter::make('this_month')
                    ->label('This Month')
                    ->query(function (Builder $query): Builder {
                        $start = CarbonImmutable::now()->startOfMonth();
                        $next = $start->addMonth();

                        return $query->where('issue_date', '>=', $start->toDateString())
                            ->where('issue_date', '<', $next->toDateString());
                    }),
            ])
            ->headerActions([
                ExportAction::make()
                    ->exporter(DocExporter::class)
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->label('Export'),
            ])
            ->recordActions([
                ViewAction::make()
                    ->icon(Heroicon::OutlinedEye),

                Action::make('preview_online')
                    ->label('Preview')
                    ->icon(Heroicon::OutlinedDocumentText)
                    ->url(fn (Doc $record): string => route('filament-docs.documents.view', ['doc' => $record->getKey()]))
                    ->openUrlInNewTab(),

                EditAction::make()
                    ->icon(Heroicon::OutlinedPencil),

                ActionGroup::make([
                    Action::make('generate_pdf')
                        ->authorize(fn (Doc $record): bool => FilamentGate::allows('update', $record))
                        ->label('Generate PDF')
                        ->icon(Heroicon::OutlinedDocumentArrowDown)
                        ->action(function (Doc $record): void {
                            DocsOwnerScope::assertCanMutateRecord($record, 'Document not found.');
                            app(DocServiceInterface::class)->generatePdf((string) $record->getKey(), save: true);
                            Notification::make()->title('PDF generated')->success()->send();
                        }),

                    RecordPaymentAction::make(),

                    Action::make('mark_sent')
                        ->authorize(fn (Doc $record): bool => FilamentGate::allows('update', $record))
                        ->label('Mark as Sent')
                        ->icon(Heroicon::OutlinedPaperAirplane)
                        ->visible(fn (Doc $record): bool => self::canMarkAsSent($record))
                        ->action(function (Doc $record): void {
                            DocsOwnerScope::assertCanMutateRecord($record, 'Document not found.');
                            app(DocumentLifecycle::class)->changeStatus((string) $record->getKey(), 'sent');
                            Notification::make()->title('Marked as sent')->success()->send();
                        }),

                    Action::make('mark_paid')
                        ->authorize(fn (Doc $record): bool => FilamentGate::allows('update', $record))
                        ->label('Mark as Paid')
                        ->icon(Heroicon::OutlinedBanknotes)
                        ->color('success')
                        ->visible(fn (Doc $record): bool => $record->canBePaid())
                        ->action(function (Doc $record): void {
                            DocsOwnerScope::assertCanMutateRecord($record, 'Document not found.');
                            app(DocumentLifecycle::class)->changeStatus((string) $record->getKey(), 'paid');
                            Notification::make()->title('Marked as paid')->success()->send();
                        }),

                    Action::make('delete')
                        ->authorize(fn (Doc $record): bool => FilamentGate::allows('delete', $record))
                        ->label('Delete')
                        ->icon(Heroicon::OutlinedTrash)
                        ->color('danger')
                        ->requiresConfirmation()
                        ->action(function (Doc $record): void {
                            DocsOwnerScope::assertCanMutateRecord($record, 'Document not found.');
                            app(DocumentLifecycle::class)->delete([(string) $record->getKey()]);
                        }),
                ])
                    ->icon(Heroicon::OutlinedEllipsisVertical)
                    ->tooltip('More actions'),
            ])
            ->toolbarActions([
                BulkAction::make('generate_pdfs')
                    ->authorize(fn (): bool => FilamentGate::allows('updateAny', Doc::class))
                    ->authorizeIndividualRecords('update')
                    ->label('Generate PDFs')
                    ->icon(Heroicon::OutlinedDocumentArrowDown)
                    ->requiresConfirmation()
                    ->action(function (Collection $records): void {
                        /** @var Collection<int|string, Doc> $records */
                        DocBulkActions::dispatchPdfJobs($records);
                    })
                    ->deselectRecordsAfterCompletion(),

                BulkAction::make('mark_as_sent')
                    ->authorize(fn (): bool => FilamentGate::allows('updateAny', Doc::class))
                    ->authorizeIndividualRecords('update')
                    ->label('Mark as Sent')
                    ->icon(Heroicon::OutlinedPaperAirplane)
                    ->action(function (Collection $records): void {
                        /** @var Collection<int|string, Doc> $records */
                        DocBulkActions::markSelectedAsSent($records);
                    })
                    ->deselectRecordsAfterCompletion(),

                BulkAction::make('delete_selected')
                    ->authorize(fn (): bool => FilamentGate::allows('deleteAny', Doc::class))
                    ->authorizeIndividualRecords('delete')
                    ->label('Delete Selected')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(function (Collection $records): void {
                        /** @var Collection<int|string, Doc> $records */
                        $records->each(fn (Doc $record) => DocsOwnerScope::assertCanMutateRecord($record, 'Document not found.'));
                        app(DocumentLifecycle::class)->delete(array_values(array_map('strval', $records->modelKeys())));
                    })
                    ->deselectRecordsAfterCompletion(),
            ])
            ->defaultSort('created_at', 'desc')
            ->striped();
    }

    public static function canMarkAsSent(Doc $record): bool
    {
        return $record->status->equals(Draft::class) || $record->status->equals(Pending::class);
    }
}
