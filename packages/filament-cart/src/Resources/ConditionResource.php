<?php

declare(strict_types=1);

namespace AIArmada\FilamentCart\Resources;

use AIArmada\Cart\Features\Conditions\Api\ConditionsApi;
use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\FilamentCart\Resources\ConditionResource\Pages\CreateCondition;
use AIArmada\FilamentCart\Resources\ConditionResource\Pages\EditCondition;
use AIArmada\FilamentCart\Resources\ConditionResource\Pages\ListConditions;
use AIArmada\FilamentCart\Resources\ConditionResource\Schemas\ConditionForm;
use AIArmada\FilamentCart\Resources\ConditionResource\Tables\ConditionsTable;
use AIArmada\FilamentCart\Support\OwnerScopedCacheContext;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

final class ConditionResource extends Resource
{
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(ConditionsApi::class)->conditionModelClass());
    }

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedTag;

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?string $navigationLabel = 'Conditions';

    protected static ?string $modelLabel = 'Condition';

    protected static ?string $pluralModelLabel = 'Conditions';

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-cart.navigation.group');
    }

    public static function getNavigationSort(): int
    {
        return (int) config('filament-cart.resources.navigation_sort.conditions');
    }

    public static function form(Schema $schema): Schema
    {
        return ConditionForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ConditionsTable::configure($table);
    }

    /**
     * @return Builder<Model>
     */
    public static function getEloquentQuery(): Builder
    {
        $conditions = app(ConditionsApi::class);
        $model = $conditions->conditionModelClass();

        $query = $model::query();

        if (! $conditions->ownerScopingEnabled()) {
            return $query;
        }

        $owner = OwnerContext::resolve();

        OwnerContext::assertResolvedOrExplicitGlobal(
            $owner,
            'Condition requires an owner context or explicit global context.',
        );

        if ($owner === null) {
            return $query->globalOnly();
        }

        return $query->forOwner($owner, OwnerScopeConfigFactory::fromConfig('cart.owner')->includeGlobal);
    }

    public static function getRelations(): array
    {
        return [
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListConditions::route('/'),
            'create' => CreateCondition::route('/create'),
            'edit' => EditCondition::route('/{record}/edit'),
        ];
    }

    public static function getNavigationBadge(): ?string
    {
        $conditions = app(ConditionsApi::class);
        $context = OwnerScopedCacheContext::for(
            'filament-cart.nav.conditions-count',
            $conditions->includeGlobalRecords(),
            $conditions->ownerScopingEnabled(),
        );

        $count = (int) OwnerCache::remember(
            $context->owner,
            $context->key,
            30,
            fn (): int => self::getEloquentQuery()->where('is_active', true)->count(),
        );

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'primary';
    }

    /**
     * @param  Model  $record
     */
    public static function canEdit($record): bool
    {
        return parent::canEdit($record) && ! self::isGlobalRecordOutsideExplicitGlobalContext($record);
    }

    /**
     * @param  Model  $record
     */
    public static function canDelete($record): bool
    {
        return ! self::isGlobalRecordOutsideExplicitGlobalContext($record);
    }

    public static function isGlobalRecordOutsideExplicitGlobalContext(Model $record): bool
    {
        $ownerType = $record->getAttribute('owner_type');
        $ownerId = $record->getAttribute('owner_id');

        return app(ConditionsApi::class)->isConditionGlobalOutsideExplicitGlobalContext(
            is_string($ownerType) ? $ownerType : null,
            is_string($ownerId) || is_int($ownerId) ? $ownerId : null,
        );
    }
}
