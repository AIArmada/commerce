<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Forms\EntryPoints\Filament\Resources\FeedbackFormResource\Pages;

use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRecordOwnerContext;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Feedback\Enums\FeedbackResponseStatus;
use AIArmada\Feedback\Features\Responses\Api\ResponsesApi;
use AIArmada\FilamentFeedback\Features\Forms\EntryPoints\Filament\Resources\FeedbackFormResource;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

final class FeedbackFormResponses extends Page implements HasTable
{
    use InteractsWithRecord;
    use InteractsWithTable;
    use VerifiesRecordOwnerContext;

    protected static string $resource = FeedbackFormResource::class;

    public function mount(int | string $record): void
    {
        $this->record = $this->resolveRecord($record);
        $this->authorizeAccess();
    }

    protected function authorizeAccess(): void
    {
        abort_unless(static::getResource()::canView($this->getRecord()), 403);

        $responseModel = ModelClassGuard::assertModelClass(app(ResponsesApi::class)->responseModelClass());

        if (Gate::getPolicyFor($responseModel) !== null) {
            Gate::authorize('viewAny', $responseModel);
        }
    }

    protected function failOwnerGuard(): void
    {
        abort(403);
    }

    public function getView(): string
    {
        return 'filament-feedback::pages.feedback-form-records';
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(OwnerUiScope::apply(self::responseModelClass()::query(), includeGlobal: false)
                ->where('feedback_form_id', $this->getRecord()->getKey()))
            ->columns([
                Tables\Columns\TextColumn::make('respondent_type')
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
                Tables\Columns\IconColumn::make('is_anonymous')->boolean(),
                Tables\Columns\TextColumn::make('score')->numeric(2),
                Tables\Columns\TextColumn::make('submitted_at')->dateTime(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options(FeedbackResponseStatus::options()),
            ]);
    }

    /**
     * @return class-string<Model>
     */
    private static function responseModelClass(): string
    {
        return ModelClassGuard::assertModelClass(app(ResponsesApi::class)->responseModelClass());
    }
}
