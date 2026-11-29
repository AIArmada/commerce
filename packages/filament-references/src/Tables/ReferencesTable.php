<?php

declare(strict_types=1);

namespace AIArmada\FilamentReferences\Tables;

use AIArmada\FilamentReferences\Schemas\ReferenceForm;
use AIArmada\References\Enums\ReferenceStatus;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

final class ReferencesTable
{
    public static function make(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('parent')->withCount(['children', 'contributors']))
            ->columns([
                TextColumn::make('title')->searchable()->sortable(),
                TextColumn::make('type')->badge()->sortable(),
                TextColumn::make('record_kind')->badge()->sortable(),
                TextColumn::make('status')->badge()->sortable(),
                TextColumn::make('parent.title')->label('Parent')->toggleable(),
                TextColumn::make('publisher')->searchable()->toggleable(),
                TextColumn::make('year')->sortable()->toggleable(),
                TextColumn::make('isbn')->label('ISBN')->searchable()->toggleable(),
                TextColumn::make('language')->toggleable(),
                TextColumn::make('children_count')->label('Children')->sortable(),
                TextColumn::make('contributors_count')->label('Contributors')->sortable(),
                TextColumn::make('updated_at')->dateTime()->sortable(),
            ])
            ->filters([
                SelectFilter::make('type')->options(ReferenceForm::typeOptions()),
                SelectFilter::make('record_kind')->options(ReferenceForm::kindOptions()),
                SelectFilter::make('status')->options(collect(ReferenceStatus::cases())
                    ->mapWithKeys(fn (ReferenceStatus $status): array => [$status->value => $status->label()])->all()),
            ])
            ->recordActions([ViewAction::make()])
            ->defaultSort('updated_at', 'desc')
            ->paginated([10, 25, 50, 100]);
    }
}
