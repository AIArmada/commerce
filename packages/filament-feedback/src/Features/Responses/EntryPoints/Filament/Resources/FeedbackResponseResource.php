<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Responses\EntryPoints\Filament\Resources;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Feedback\Enums\FeedbackResponseStatus;
use AIArmada\Feedback\Features\Forms\Api\FormsApi;
use AIArmada\Feedback\Features\Responses\Api\ResponsesApi;
use AIArmada\FilamentFeedback\Features\Responses\EntryPoints\Filament\Exports\FeedbackResponsesExport;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ExportBulkAction;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

final class FeedbackResponseResource extends Resource
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(ResponsesApi::class)->responseModelClass()());
    }

    /**
     * @return class-string<Model>
     */
    private static function formModelClass(): string
    {
        return ModelClassGuard::assertModelClass(app(FormsApi::class)->formModelClass()());
    }

    public static function getNavigationGroup(): ?string
    {
        return config('filament-feedback.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        $sort = config('filament-feedback.resources.navigation_sort.feedback_response');

        return is_numeric($sort) ? (int) $sort : null;
    }

    public static function getNavigationIcon(): string
    {
        return 'heroicon-o-document-text';
    }

    public static function getEloquentQuery(): Builder
    {
        $query = OwnerUiScope::apply(parent::getEloquentQuery(), includeGlobal: false);
        $forms = OwnerUiScope::apply(self::formModelClass()::query(), includeGlobal: false)
            ->whereColumn('id', $query->getModel()->qualifyColumn('feedback_form_id'));

        return $query->addSelect(['form_name' => $forms->select('name')]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('form_name')
                    ->label('Form')
                    ->searchable(query: static function (Builder $query, string $search): Builder {
                        return $query->whereIn(
                            $query->getModel()->qualifyColumn('feedback_form_id'),
                            LikeSearch::whereLike(OwnerUiScope::apply(self::formModelClass()::query(), includeGlobal: false)->select('id'), 'name', LikeSearch::contains($search)),
                        );
                    }),
                Tables\Columns\TextColumn::make('subject_type')
                    ->label('Subject Type'),
                Tables\Columns\TextColumn::make('respondent_type')
                    ->label('Respondent')
                    ->state(function (Model $record): ?string {
                        $respondentType = $record->getAttribute('respondent_type');

                        return $record->getAttribute('is_anonymous') ? null : (is_string($respondentType) ? $respondentType : null);
                    }),
                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (FeedbackResponseStatus | string $state): string => $state instanceof FeedbackResponseStatus ? $state->label() : $state)
                    ->color(fn (FeedbackResponseStatus | string $state): string => match ($state instanceof FeedbackResponseStatus ? $state->value : $state) {
                        'draft' => 'gray',
                        'submitted' => 'info',
                        'reviewed' => 'success',
                        'rejected' => 'danger',
                        'spam' => 'warning',
                        default => 'gray',
                    }),
                Tables\Columns\IconColumn::make('is_anonymous')
                    ->boolean(),
                Tables\Columns\TextColumn::make('score')
                    ->numeric(2),
                Tables\Columns\TextColumn::make('submitted_at')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options(FeedbackResponseStatus::options()),
                Tables\Filters\SelectFilter::make('is_anonymous')
                    ->label('Anonymous')
                    ->options([
                        '0' => 'Identified',
                        '1' => 'Anonymous',
                    ]),
                Filter::make('submitted_at')
                    ->label('Submitted At')
                    ->form([
                        DatePicker::make('from')
                            ->label('From'),
                        DatePicker::make('until')
                            ->label('Until'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                filled($data['from'] ?? null),
                                fn (Builder $query): Builder => $query->whereDate('submitted_at', '>=', (string) $data['from'])
                            )
                            ->when(
                                filled($data['until'] ?? null),
                                fn (Builder $query): Builder => $query->whereDate('submitted_at', '<=', (string) $data['until'])
                            );
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];

                        if (filled($data['from'] ?? null)) {
                            $indicators[] = 'From ' . CarbonImmutable::parse((string) $data['from'])->toFormattedDateString();
                        }

                        if (filled($data['until'] ?? null)) {
                            $indicators[] = 'Until ' . CarbonImmutable::parse((string) $data['until'])->toFormattedDateString();
                        }

                        return $indicators;
                    }),
            ])
            ->actions([
                Action::make('review')
                    ->label('Review')
                    ->icon('heroicon-o-check')
                    ->color('success')
                    ->action(function (Model $record): void {
                        app(ResponsesApi::class)->reviewResponse((string) $record->getKey());
                    })
                    ->authorize('review')
                    ->visible(fn (Model $record): bool => $record->getAttribute('status') === FeedbackResponseStatus::Submitted)
                    ->requiresConfirmation(),
                Action::make('reject')
                    ->label('Reject')
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->action(function (Model $record): void {
                        app(ResponsesApi::class)->rejectResponse((string) $record->getKey());
                    })
                    ->authorize('reject')
                    ->visible(fn (Model $record): bool => $record->getAttribute('status') === FeedbackResponseStatus::Submitted)
                    ->requiresConfirmation(),
                Action::make('mark_spam')
                    ->label('Mark Spam')
                    ->icon('heroicon-o-flag')
                    ->color('warning')
                    ->action(function (Model $record): void {
                        app(ResponsesApi::class)->markResponseAsSpam((string) $record->getKey());
                    })
                    ->authorize('markSpam')
                    ->visible(fn (Model $record): bool => $record->getAttribute('status') !== FeedbackResponseStatus::Spam)
                    ->requiresConfirmation(),
            ])
            ->bulkActions([
                ExportBulkAction::make()
                    ->exporter(FeedbackResponsesExport::class)
                    ->authorize(fn (): bool => Gate::allows('export', app(ResponsesApi::class)->responseModelClass())),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => FeedbackResponseResource\Pages\ListFeedbackResponses::route('/'),
        ];
    }
}
