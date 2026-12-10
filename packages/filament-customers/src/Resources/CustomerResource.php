<?php

declare(strict_types=1);

namespace AIArmada\FilamentCustomers\Resources;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Customers\Enums\CustomerStatus;
use AIArmada\Customers\Models\Customer;
use AIArmada\FilamentContacting\Features\ContactMethods\Api\ContactMethodsRelationManagerAccessor;
use AIArmada\FilamentCustomers\Resources\CustomerResource\Pages;
use AIArmada\FilamentCustomers\Resources\CustomerResource\RelationManagers;
use AIArmada\FilamentCustomers\Resources\CustomerResource\Schemas\CustomerForm;
use AIArmada\FilamentCustomers\Resources\CustomerResource\Schemas\CustomerInfolist;
use AIArmada\FilamentCustomers\Resources\CustomerResource\Tables\CustomersTable;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class CustomerResource extends Resource
{
    protected static ?string $model = Customer::class;

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-users';

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-customers.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        $sort = config('filament-customers.resources.navigation_sort.customers');

        return is_numeric($sort) ? (int) $sort : null;
    }

    protected static ?string $recordTitleAttribute = 'full_name';

    public static function getNavigationBadge(): ?string
    {
        $count = OwnerCache::remember(
            OwnerUiScope::resolveOwner(Customer::class),
            'filament-customers.nav-badge.active-customers',
            CarbonImmutable::now()->addSeconds(30),
            function (): int {
                return OwnerUiScope::apply(static::getModel()::query(), includeGlobal: false)
                    ->where('status', CustomerStatus::Active)
                    ->count();
            },
        );

        return $count > 0 ? (string) $count : null;
    }

    /**
     * @return Builder<Customer>
     */
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<Customer> $query */
        $query = parent::getEloquentQuery();

        return OwnerUiScope::apply($query, includeGlobal: false)
            ->with(['contactMethods', 'segments']);
    }

    public static function form(Schema $schema): Schema
    {
        return CustomerForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CustomersTable::configure($table);
    }

    public static function infolist(Schema $schema): Schema
    {
        return CustomerInfolist::configure($schema);
    }

    public static function getRelations(): array
    {
        $relations = [
            RelationManagers\AddressesRelationManager::class,
            RelationManagers\NotesRelationManager::class,
        ];

        if (interface_exists(ContactMethodsRelationManagerAccessor::class) && app()->bound(ContactMethodsRelationManagerAccessor::class)) {
            $relationClass = app(ContactMethodsRelationManagerAccessor::class)->contactMethodsRelationManagerClass();

            if (is_a($relationClass, RelationManager::class, true)) {
                $relations[] = $relationClass;
            }
        }

        return $relations;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCustomers::route('/'),
            'create' => Pages\CreateCustomer::route('/create'),
            'view' => Pages\ViewCustomer::route('/{record}'),
            'edit' => Pages\EditCustomer::route('/{record}/edit'),
        ];
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['first_name', 'last_name', 'company', 'contactMethods.value'];
    }
}
