<?php

declare(strict_types=1);

namespace AIArmada\FilamentTicketing\Resources;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Ticketing\Features\Passes\Api\PassesApi;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

final class PassTransferResource extends Resource
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(PassesApi::class)->passTransferModelClass());
    }

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-arrow-path';

    public static function canViewAny(): bool
    {
        return FilamentPermission::hasAbility('pass-transfer.viewAny');
    }

    public static function canView(Model $record): bool
    {
        return FilamentPermission::hasAbility('pass-transfer.view') && OwnerUiScope::canAccessRecord($record);
    }

    public static function canCreate(): bool
    {
        return FilamentPermission::hasAbility('pass-transfer.create') && OwnerUiScope::canCreate(static::getModel());
    }

    public static function canEdit(Model $record): bool
    {
        return FilamentPermission::hasAbility('pass-transfer.update') && OwnerUiScope::canMutateRecord($record);
    }

    public static function canDelete(Model $record): bool
    {
        return FilamentPermission::hasAbility('pass-transfer.delete') && OwnerUiScope::canMutateRecord($record);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canViewAny();
    }

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-ticketing.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        $sort = config('filament-ticketing.resources.navigation_sort.pass_transfer');

        return is_numeric($sort) ? (int) $sort : null;
    }

    public static function getEloquentQuery(): Builder
    {
        return OwnerUiScope::apply(parent::getEloquentQuery(), includeGlobal: false)
            ->whereHas('pass', fn (Builder $query): Builder => OwnerUiScope::apply($query, includeGlobal: false))
            ->with(['pass', 'fromHolder', 'toHolder']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('pass.pass_no')->label('Pass No.')->searchable(),
                Tables\Columns\TextColumn::make('fromHolder.name')->label('From'),
                Tables\Columns\TextColumn::make('toHolder.name')->label('To'),
                Tables\Columns\TextColumn::make('reason'),
                Tables\Columns\TextColumn::make('created_at')->dateTime()->sortable(),
            ])
            ->filters([])
            ->actions([])
            ->bulkActions([])
            ->defaultSort('created_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => PassTransferResource\Pages\ListPassTransfers::route('/'),
        ];
    }
}
