<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Responses\EntryPoints\Filament\Exports;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Feedback\Features\Forms\Api\FormsApi;
use AIArmada\Feedback\Features\Responses\Api\ResponsesApi;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class FeedbackAnswersExport extends Exporter
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(ResponsesApi::class)->answerModelClass()());
    }

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('form_name')
                ->label('Form'),
            ExportColumn::make('question_key')
                ->label('Question Key'),
            ExportColumn::make('question_label')
                ->label('Question'),
            ExportColumn::make('text_value')
                ->label('Text Answer'),
            ExportColumn::make('number_value')
                ->label('Number Answer'),
            ExportColumn::make('boolean_value')
                ->label('Boolean Answer'),
            ExportColumn::make('score')
                ->label('Score'),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        return 'Your export has been completed.';
    }

    public static function modifyQuery(Builder $query): Builder
    {
        $query = OwnerUiScope::apply($query, includeGlobal: false);

        if ($query->getQuery()->columns === null) {
            $query->select($query->getModel()->qualifyColumn('*'));
        }

        $responses = OwnerUiScope::apply(self::responseModelClass()::query(), includeGlobal: false)
            ->select(['id as export_response_id', 'feedback_form_id as response_form_id']);
        $forms = OwnerUiScope::apply(self::formModelClass()::query(), includeGlobal: false)
            ->select(['id as export_form_id', 'name']);
        $questions = OwnerUiScope::apply(self::questionModelClass()::query(), includeGlobal: false)
            ->select(['id as export_question_id', 'feedback_form_id as question_form_id', 'key', 'label']);

        return $query
            ->joinSub(
                $responses->toBase(),
                'export_responses',
                fn ($join) => $join->on(
                    'export_responses.export_response_id',
                    '=',
                    $query->getModel()->qualifyColumn('feedback_response_id'),
                ),
            )
            ->joinSub(
                $forms->toBase(),
                'export_forms',
                fn ($join) => $join->on('export_forms.export_form_id', '=', 'export_responses.response_form_id'),
            )
            ->joinSub(
                $questions->toBase(),
                'export_questions',
                function ($join) use ($query): void {
                    $join->on(
                        'export_questions.export_question_id',
                        '=',
                        $query->getModel()->qualifyColumn('feedback_question_id'),
                    )->on(
                        'export_questions.question_form_id',
                        '=',
                        'export_responses.response_form_id',
                    );
                },
            )
            ->addSelect([
                'export_forms.name as form_name',
                'export_questions.key as question_key',
                'export_questions.label as question_label',
            ]);
    }

    /**
     * @return class-string<Model>
     */
    private static function responseModelClass(): string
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

    /**
     * @return class-string<Model>
     */
    private static function questionModelClass(): string
    {
        return ModelClassGuard::assertModelClass(app(FormsApi::class)->questionModelClass()());
    }
}
