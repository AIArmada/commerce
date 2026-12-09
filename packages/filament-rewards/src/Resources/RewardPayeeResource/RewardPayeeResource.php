<?php

declare(strict_types=1);

namespace AIArmada\FilamentRewards\Resources\RewardPayeeResource;

use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\FilamentRewards\Resources\RewardPayeeResource\Pages\ListRewardPayees;
use AIArmada\FilamentRewards\Resources\RewardPayeeResource\Tables\RewardPayeesTable;
use AIArmada\FilamentRewards\Resources\StaffRewardResource;
use AIArmada\Rewards\Features\Finance\Api\RewardFinanceAdminApi;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Override;
use UnitEnum;

class RewardPayeeResource extends StaffRewardResource
{
    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-rewards.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return config('filament-rewards.navigation.sort.payees');
    }

    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(RewardFinanceAdminApi::class)->payeeModelClass()());
    }

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedIdentification;

    protected static ?string $navigationLabel = 'Payees';

    /** @return Builder<Model> */
    #[Override]
    public static function getEloquentQuery(): Builder
    {
        $config = OwnerScopeConfigFactory::forModelClass(static::getModel());

        if (! $config->enabled) {
            return parent::getEloquentQuery();
        }

        $owner = OwnerContext::resolveConfigured($config);

        OwnerContext::assertResolvedOrExplicitGlobal(
            $owner,
            'Reward payees require an owner context or explicit global context.',
        );

        $query = parent::getEloquentQuery();
        $query->withoutGlobalScope(OwnerScope::class);

        return OwnerQuery::applyToEloquentBuilder(
            $query,
            $owner,
            $config->includeGlobal,
            $config->ownerTypeColumn,
            $config->ownerIdColumn,
        );
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return RewardPayeesTable::configure($table);
    }

    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListRewardPayees::route('/'),
        ];
    }
}
