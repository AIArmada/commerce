<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Responses\EntryPoints\Filament\Exports;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Feedback\Features\Forms\Api\FormsApi;
use AIArmada\Feedback\Features\Responses\Api\ResponsesApi;
use BackedEnum;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class FeedbackResponsesExport extends Exporter
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(ResponsesApi::class)->responseModelClass()());
    }

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('form_name')
                ->label('Form'),
            ExportColumn::make('subject_type')
                ->label('Subject Type'),
            ExportColumn::make('subject_id')
                ->label('Subject ID'),
            ExportColumn::make('respondent_type')
                ->label('Respondent Type')
                ->state(static function (Model $record): ?string {
                    $value = $record->getAttribute('respondent_type');

                    return $record->getAttribute('is_anonymous') ? null : (is_string($value) ? $value : null);
                }),
            ExportColumn::make('respondent_id')
                ->label('Respondent ID')
                ->state(static function (Model $record): ?string {
                    $value = $record->getAttribute('respondent_id');

                    return $record->getAttribute('is_anonymous') ? null : (is_string($value) ? $value : null);
                }),
            ExportColumn::make('status')
                ->formatStateUsing(fn ($state): string => $state instanceof BackedEnum ? (string) $state->value : (string) $state),
            ExportColumn::make('is_anonymous')
                ->label('Anonymous'),
            ExportColumn::make('score')
                ->label('Score'),
            ExportColumn::make('submitted_at')
                ->label('Submitted At'),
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

        $forms = OwnerUiScope::apply(self::formModelClass()::query(), includeGlobal: false)
            ->select(['id as export_form_id', 'name']);

        return $query
            ->joinSub(
                $forms->toBase(),
                'export_forms',
                fn ($join) => $join->on(
                    'export_forms.export_form_id',
                    '=',
                    $query->getModel()->qualifyColumn('feedback_form_id'),
                ),
            )
            ->addSelect(['export_forms.name as form_name']);
    }

    /**
     * @return class-string<Model>
     */
    private static function formModelClass(): string
    {
        return ModelClassGuard::assertModelClass(app(FormsApi::class)->formModelClass()());
    }
}
