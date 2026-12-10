<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Upline\EntryPoints\Filament\Resources;

use AIArmada\Affiliates\Features\Upline\Api\UplineApi;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\FilamentAffiliates\Features\Upline\EntryPoints\Filament\Resources\AffiliateUplineResource\Pages\ListAffiliateUplines;
use AIArmada\FilamentAffiliates\Features\Upline\EntryPoints\Filament\Resources\AffiliateUplineResource\Pages\ViewAffiliateUpline;
use BackedEnum;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

final class AffiliateUplineResource extends Resource
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(UplineApi::class)->uplineModelClass());
    }

    protected static ?string $tenantOwnershipRelationshipName = 'owner';

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-share';

    protected static ?string $navigationLabel = 'Affiliate Upline';

    protected static ?string $modelLabel = 'Upline Link';

    protected static ?string $pluralModelLabel = 'Upline Links';

    public static function canViewAny(): bool
    {
        return FilamentPermission::hasAbility('affiliate.viewAny');
    }

    public static function canView(Model $record): bool
    {
        return FilamentPermission::hasAbility('affiliate.view');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canViewAny();
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with(['ancestor', 'descendant']);

        if (! OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
            /** @var Builder<Model> $unscopedQuery */
            $unscopedQuery = $query;

            return $unscopedQuery;
        }

        $scopedQuery = OwnerUiScope::apply($query, includeGlobal: false);

        /** @var Builder<Model> $modelQuery */
        $modelQuery = $scopedQuery;

        return $modelQuery;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('ancestor.code')
                    ->label('Ancestor')
                    ->searchable()
                    ->sortable(),

                Tables\Columns\TextColumn::make('descendant.code')
                    ->label('Descendant')
                    ->searchable()
                    ->sortable(),

                Tables\Columns\TextColumn::make('depth')
                    ->numeric()
                    ->sortable(),
            ])
            ->defaultSort('depth');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->schema([
            Section::make('Upline Link')
                ->schema([
                    TextEntry::make('ancestor.code')
                        ->label('Ancestor'),
                    TextEntry::make('descendant.code')
                        ->label('Descendant'),
                    TextEntry::make('depth')
                        ->numeric(),
                ])
                ->columns(2),
        ]);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAffiliateUplines::route('/'),
            'view' => ViewAffiliateUpline::route('/{record}'),
        ];
    }

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-affiliates.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return config('filament-affiliates.resources.navigation_sort.affiliate_upline', 68);
    }
}
