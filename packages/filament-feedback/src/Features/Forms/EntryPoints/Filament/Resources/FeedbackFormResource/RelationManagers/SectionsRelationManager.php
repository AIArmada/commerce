<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Forms\EntryPoints\Filament\Resources\FeedbackFormResource\RelationManagers;

use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRelationManagerOwnerContext;
use AIArmada\Feedback\Features\Forms\Api\FormsApi;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

final class SectionsRelationManager extends RelationManager
{
    use VerifiesRelationManagerOwnerContext;

    protected static string $relationship = 'sections';

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('title'),
                Tables\Columns\TextColumn::make('key'),
                Tables\Columns\TextColumn::make('order_column')->sortable(),
                Tables\Columns\TextColumn::make('questions_count')->counts('questions'),
            ])
            ->headerActions([
                CreateAction::make()
                    ->form([
                        TextInput::make('title')->required(),
                        TextInput::make('key'),
                        TextInput::make('order_column')->numeric()->default(0),
                    ])
                    ->action(function (array $data): void {
                        app(FormsApi::class)->saveSection(
                            (string) $this->getOwnerRecord()->getKey(),
                            $data,
                        );
                    }),
            ])
            ->actions([
                EditAction::make()
                    ->form([
                        TextInput::make('title')->required(),
                        TextInput::make('key'),
                        TextInput::make('order_column')->numeric(),
                    ])
                    ->action(function (Model $record, array $data): void {
                        app(FormsApi::class)->saveSection(
                            (string) $this->getOwnerRecord()->getKey(),
                            $data,
                            (string) $record->getKey(),
                        );
                    }),
                DeleteAction::make()
                    ->action(function (Model $record): void {
                        app(FormsApi::class)->deleteSection((string) $record->getKey());
                    }),
            ]);
    }
}
