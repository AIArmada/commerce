<?php

declare(strict_types=1);

namespace AIArmada\FilamentContacting\Features\SocialProfiles\EntryPoints\Filament\Resources;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Contacting\Features\SocialProfiles\Api\SocialProfilesApi;
use AIArmada\FilamentContacting\Features\SocialProfiles\EntryPoints\Filament\Schemas\SocialProfileFormSchema;
use AIArmada\FilamentContacting\Features\SocialProfiles\EntryPoints\Filament\Schemas\SocialProfileInfolistSchema;
use AIArmada\FilamentContacting\Features\SocialProfiles\EntryPoints\Filament\Tables\SocialProfileTable;
use AIArmada\FilamentContacting\Support\GuardsContactingUi;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class SocialProfileResource extends Resource
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(SocialProfilesApi::class)->socialProfileModelClass()());
    }

    protected static BackedEnum | string | null $navigationIcon = 'heroicon-o-share';

    public static function getNavigationGroup(): ?string
    {
        return config('filament-contacting.navigation.group');
    }

    public static function getNavigationIcon(): BackedEnum | string | null
    {
        return config('filament-contacting.navigation.icons.social_profiles', parent::getNavigationIcon());
    }

    public static function getNavigationSort(): int
    {
        return (int) config('filament-contacting.navigation.sort', 70) + 1;
    }

    public static function getEloquentQuery(): Builder
    {
        return OwnerUiScope::apply(parent::getEloquentQuery(), includeGlobal: false);
    }

    public static function table(Table $table): Table
    {
        return SocialProfileTable::table($table);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->schema(SocialProfileFormSchema::make());
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->schema(SocialProfileInfolistSchema::make());
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return ! app(GuardsContactingUi::class)->socialProfilesReadOnly() && parent::canEdit($record);
    }

    public static function canDelete(Model $record): bool
    {
        return ! app(GuardsContactingUi::class)->socialProfilesReadOnly() && parent::canDelete($record);
    }

    public static function canDeleteAny(): bool
    {
        return ! app(GuardsContactingUi::class)->socialProfilesReadOnly() && parent::canDeleteAny();
    }

    public static function getPages(): array
    {
        $guard = app(GuardsContactingUi::class);
        $pages = [
            'index' => SocialProfileResource\Pages\ListSocialProfiles::route('/'),
            'view' => SocialProfileResource\Pages\ViewSocialProfile::route('/{record}'),
        ];

        if (! $guard->socialProfilesReadOnly()) {
            $pages['edit'] = SocialProfileResource\Pages\EditSocialProfile::route('/{record}/edit');
        }

        return $pages;
    }
}
