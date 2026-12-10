<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Forms\EntryPoints\Filament\Resources\FeedbackFormResource\RelationManagers;

use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRelationManagerOwnerContext;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Feedback\Enums\FeedbackQuestionType;
use AIArmada\Feedback\Features\Forms\Api\FormsApi;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use LogicException;

final class QuestionsRelationManager extends RelationManager
{
    use VerifiesRelationManagerOwnerContext;

    protected static string $relationship = 'questions';

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('key'),
                Tables\Columns\TextColumn::make('type')->badge(),
                Tables\Columns\TextColumn::make('label')->limit(40),
                Tables\Columns\IconColumn::make('is_required')->boolean(),
                Tables\Columns\TextColumn::make('order_column')->sortable(),
            ])
            ->headerActions([
                CreateAction::make()
                    ->form([
                        TextInput::make('key')->required(),
                        Select::make('type')->options(FeedbackQuestionType::options())->required(),
                        TextInput::make('label')->required(),
                        TextInput::make('description'),
                        TextInput::make('help_text'),
                        TextInput::make('placeholder'),
                        Toggle::make('is_required'),
                        Toggle::make('is_scored'),
                        TextInput::make('order_column')->numeric()->default(0),
                        Select::make('feedback_section_id')
                            ->label('Section')
                            ->options(fn (): array => $this->sectionOptions()),
                    ])
                    ->action(function (array $data): void {
                        app(FormsApi::class)->saveQuestion(
                            (string) $this->getOwnerRecord()->getKey(),
                            $data,
                        );
                    }),
            ])
            ->actions([
                EditAction::make()
                    ->form([
                        TextInput::make('key')->required(),
                        Select::make('type')->options(FeedbackQuestionType::options())->required(),
                        TextInput::make('label')->required(),
                        TextInput::make('description'),
                        TextInput::make('help_text'),
                        TextInput::make('placeholder'),
                        Toggle::make('is_required'),
                        Toggle::make('is_scored'),
                        TextInput::make('order_column')->numeric(),
                        Select::make('feedback_section_id')
                            ->label('Section')
                            ->options(fn (): array => $this->sectionOptions()),
                    ])
                    ->action(function (Model $record, array $data): void {
                        app(FormsApi::class)->saveQuestion(
                            (string) $this->getOwnerRecord()->getKey(),
                            $data,
                            (string) $record->getKey(),
                        );
                    }),
                DeleteAction::make()
                    ->action(function (Model $record): void {
                        app(FormsApi::class)->deleteQuestion((string) $record->getKey());
                    }),
            ]);
    }

    /**
     * @return array<string, string>
     */
    private function sectionOptions(): array
    {
        $form = $this->getOwnerRecord();
        $modelClass = ModelClassGuard::assertModelClass(app(FormsApi::class)->formModelClass());

        if (! $form instanceof $modelClass) {
            throw new LogicException('The question relation manager requires a feedback form owner record.');
        }

        return app(FormsApi::class)->sectionOptions((string) $form->getKey());
    }
}
