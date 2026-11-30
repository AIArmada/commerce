<?php

declare(strict_types=1);

namespace AIArmada\FilamentReferences\Resources;

use AIArmada\FilamentReferences\Resources\ReferenceResource\Pages\CreateReference;
use AIArmada\FilamentReferences\Resources\ReferenceResource\Pages\EditReference;
use AIArmada\FilamentReferences\Resources\ReferenceResource\Pages\ListReferences;
use AIArmada\FilamentReferences\Resources\ReferenceResource\Pages\ViewReference;
use AIArmada\FilamentReferences\Schemas\ReferenceForm;
use AIArmada\FilamentReferences\Schemas\ReferenceInfolist;
use AIArmada\FilamentReferences\Tables\ReferencesTable;
use AIArmada\References\Models\Reference;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

final class ReferenceResource extends Resource
{
    protected static ?string $model = Reference::class;

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-book-open';

    protected static ?string $recordTitleAttribute = 'title';

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        $group = config('filament-references.navigation.group');

        return is_string($group) || $group instanceof UnitEnum ? $group : null;
    }

    public static function getNavigationSort(): ?int
    {
        $sort = config('filament-references.navigation.sort');

        return is_numeric($sort) ? (int) $sort : null;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return parent::shouldRegisterNavigation() && (bool) config('filament-references.navigation.enabled', true);
    }

    public static function isReadOnly(): bool
    {
        return (bool) config('filament-references.resources.references.read_only', false);
    }

    public static function canCreate(): bool
    {
        return ! self::isReadOnly() && parent::canCreate();
    }

    public static function canEdit(Model $record): bool
    {
        return ! self::isReadOnly() && parent::canEdit($record);
    }

    public static function canDelete(Model $record): bool
    {
        return ! self::isReadOnly() && parent::canDelete($record);
    }

    // Bulk deletion, replication and soft-delete operations are not supported by this adapter.
    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function canForceDelete(Model $record): bool
    {
        return false;
    }

    public static function canForceDeleteAny(): bool
    {
        return false;
    }

    public static function canRestore(Model $record): bool
    {
        return false;
    }

    public static function canRestoreAny(): bool
    {
        return false;
    }

    public static function canReplicate(Model $record): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return ReferenceForm::make($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return ReferenceInfolist::make($schema);
    }

    public static function table(Table $table): Table
    {
        return ReferencesTable::make($table);
    }

    public static function getPages(): array
    {
        $pages = ['index' => ListReferences::route('/')];

        if (! self::isReadOnly()) {
            $pages['create'] = CreateReference::route('/create');
            $pages['edit'] = EditReference::route('/{record}/edit');
        }

        $pages['view'] = ViewReference::route('/{record}');

        return $pages;
    }
}
