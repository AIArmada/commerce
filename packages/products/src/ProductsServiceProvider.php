<?php

declare(strict_types=1);

namespace AIArmada\Products;

use AIArmada\CommerceSupport\Authorization\PermissionCatalog;
use AIArmada\Products\Actions\GenerateVariantMatrix;
use AIArmada\Products\Contracts\CompositeCapacityResolverInterface;
use AIArmada\Products\Contracts\VariantGeneratorInterface;
use AIArmada\Products\Models\Attribute;
use AIArmada\Products\Models\AttributeGroup;
use AIArmada\Products\Models\AttributeSet;
use AIArmada\Products\Models\AttributeValue;
use AIArmada\Products\Models\Category;
use AIArmada\Products\Models\Collection;
use AIArmada\Products\Models\Option;
use AIArmada\Products\Models\OptionValue;
use AIArmada\Products\Models\Product;
use AIArmada\Products\Models\Variant;
use AIArmada\Products\Policies\AttributeGroupPolicy;
use AIArmada\Products\Policies\AttributePolicy;
use AIArmada\Products\Policies\AttributeSetPolicy;
use AIArmada\Products\Policies\AttributeValuePolicy;
use AIArmada\Products\Policies\CategoryPolicy;
use AIArmada\Products\Policies\CollectionPolicy;
use AIArmada\Products\Policies\OptionPolicy;
use AIArmada\Products\Policies\OptionValuePolicy;
use AIArmada\Products\Policies\ProductPolicy;
use AIArmada\Products\Policies\VariantPolicy;
use AIArmada\Products\Support\CompositePackageOperations;
use AIArmada\Products\Support\StockBackedCompositeCapacityResolver;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class ProductsServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('products')
            ->hasConfigFile()
            ->hasTranslations()
            ->runsMigrations()
            ->discoversMigrations();
    }

    public function packageRegistered(): void
    {
        $this->app->bind(VariantGeneratorInterface::class, GenerateVariantMatrix::class);
        $this->app->bind(CompositeCapacityResolverInterface::class, StockBackedCompositeCapacityResolver::class);
        $this->app->scoped(CompositePackageOperations::class);
    }

    public function bootingPackage(): void
    {
        Relation::morphMap((array) config('products.composite_buyable_types', []));
        $this->registerPolicies();
    }

    public function packageBooted(): void
    {
        if ($this->app->bound(PermissionCatalog::class)) {
            $this->app->make(PermissionCatalog::class)->registerModelActions(Product::class, ['updateAny', 'duplicate']);
        }
    }

    protected function registerPolicies(): void
    {
        Gate::policy(Product::class, ProductPolicy::class);
        Gate::policy(Category::class, CategoryPolicy::class);
        Gate::policy(Collection::class, CollectionPolicy::class);
        Gate::policy(Attribute::class, AttributePolicy::class);
        Gate::policy(AttributeGroup::class, AttributeGroupPolicy::class);
        Gate::policy(AttributeSet::class, AttributeSetPolicy::class);
        Gate::policy(Option::class, OptionPolicy::class);
        Gate::policy(OptionValue::class, OptionValuePolicy::class);
        Gate::policy(Variant::class, VariantPolicy::class);
        Gate::policy(AttributeValue::class, AttributeValuePolicy::class);
    }
}
