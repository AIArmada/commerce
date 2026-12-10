<?php

declare(strict_types=1);

namespace AIArmada\FilamentDocs\Resources;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Docs\Features\Templates\Api\TemplatesApi;
use AIArmada\FilamentDocs\Resources\DocTemplateResource\Pages\CreateDocTemplate;
use AIArmada\FilamentDocs\Resources\DocTemplateResource\Pages\EditDocTemplate;
use AIArmada\FilamentDocs\Resources\DocTemplateResource\Pages\ListDocTemplates;
use AIArmada\FilamentDocs\Resources\DocTemplateResource\Pages\ViewDocTemplate;
use AIArmada\FilamentDocs\Resources\DocTemplateResource\Schemas\DocTemplateForm;
use AIArmada\FilamentDocs\Resources\DocTemplateResource\Schemas\DocTemplateInfolist;
use AIArmada\FilamentDocs\Resources\DocTemplateResource\Tables\DocTemplatesTable;
use AIArmada\FilamentDocs\Support\DocPermissions;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

final class DocTemplateResource extends Resource
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(TemplatesApi::class)->templateModelClass());
    }

    protected static ?string $tenantOwnershipRelationshipName = 'owner';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedDocumentDuplicate;

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?string $navigationLabel = 'Templates';

    protected static ?string $modelLabel = 'Template';

    protected static ?string $pluralModelLabel = 'Templates';

    public static function canViewAny(): bool
    {
        return DocPermissions::allows(DocPermissions::DOCUMENT_TEMPLATE, 'viewAny');
    }

    public static function canView(Model $record): bool
    {
        return DocPermissions::allows(DocPermissions::DOCUMENT_TEMPLATE, 'view');
    }

    public static function canCreate(): bool
    {
        return DocPermissions::allows(DocPermissions::DOCUMENT_TEMPLATE, 'create');
    }

    public static function canEdit(Model $record): bool
    {
        return DocPermissions::allows(DocPermissions::DOCUMENT_TEMPLATE, 'update');
    }

    public static function canDelete(Model $record): bool
    {
        return DocPermissions::allows(DocPermissions::DOCUMENT_TEMPLATE, 'delete');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canViewAny();
    }

    public static function form(Schema $schema): Schema
    {
        return DocTemplateForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return DocTemplateInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return DocTemplatesTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDocTemplates::route('/'),
            'create' => CreateDocTemplate::route('/create'),
            'view' => ViewDocTemplate::route('/{record}'),
            'edit' => EditDocTemplate::route('/{record}/edit'),
        ];
    }

    public static function getNavigationBadge(): ?string
    {
        $count = (int) OwnerCache::remember(
            OwnerUiScope::resolveOwner(static::getModel()),
            'filament-docs.nav-badge.templates-count',
            30,
            static fn (): int => static::getEloquentQuery()->count(),
        );

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'gray';
    }

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-docs.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return config('filament-docs.resources.navigation_sort.doc_templates', 20);
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        return OwnerUiScope::apply($query, includeGlobal: false);
    }
}
