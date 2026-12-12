<?php

declare(strict_types=1);

namespace AIArmada\FilamentPricing\Pages;

use AIArmada\CommerceSupport\Contracts\Priceable;
use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Customers\Models\Customer;
use AIArmada\FilamentPricing\Resources\PriceListResource;
use AIArmada\FilamentPricing\Support\CatalogReference;
use AIArmada\Pricing\Contracts\PriceCalculatorInterface;
use AIArmada\Products\Models\Product;
use AIArmada\Products\Models\Variant;
use BackedEnum;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use UnitEnum;

final class PriceSimulator extends Page
{
    public static function canAccess(): bool
    {
        return PriceListResource::canViewAny();
    }

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** @var array<string, mixed>|null */
    public ?array $result = null;

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-calculator';

    /** @var view-string */
    protected string $view = 'filament-pricing::pages.price-simulator';

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-pricing.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        $sort = config('filament-pricing.pages.navigation_sort.price_simulator');

        return is_numeric($sort) ? (int) $sort : null;
    }

    private function customerIncludesGlobal(): bool
    {
        return OwnerScopeConfigFactory::fromConfig('customers.owner')->includeGlobal;
    }

    protected static ?string $title = 'Price Simulator';

    public function mount(): void
    {
        $this->getSchema('form')?->fill();
    }

    private function productsPackageAvailable(?string $productClass = null, ?string $variantClass = null): bool
    {
        return class_exists($productClass ?? Product::class)
            && class_exists($variantClass ?? Variant::class);
    }

    public function form(Schema $schema): Schema
    {
        if (! $this->productsPackageAvailable()) {
            return $this->productsUnavailableSchema($schema);
        }

        return $schema
            ->schema([
                Section::make('Input Parameters')
                    ->schema([
                        Forms\Components\Select::make('product_type')
                            ->label('Product Type')
                            ->options([
                                'product' => 'Product',
                                'variant' => 'Variant',
                            ])
                            ->required()
                            ->live()
                            ->default('product'),

                        Forms\Components\Select::make('product_id')
                            ->label('Product')
                            ->searchable()
                            ->required()
                            ->visible(fn (Get $get) => $get('product_type') === 'product')
                            ->getSearchResultsUsing(function (string $search): array {
                                if (! $this->productsPackageAvailable()) {
                                    return [];
                                }

                                $query = CatalogReference::applyOwnerScope(Product::query(), 'products');

                                LikeSearch::whereLike($query, 'name', LikeSearch::contains($search));

                                return $query
                                    ->limit(50)
                                    ->get()
                                    ->mapWithKeys(function (Product $product): array {
                                        $name = (string) $product->getAttribute('name');
                                        $priceMinor = (int) $product->getAttribute('price');
                                        $currency = (string) ($product->getAttribute('currency') ?? config('commerce-support.currency.default', 'MYR'));

                                        return [
                                            (string) $product->getKey() => $name . ' (Base: ' . MoneyFormatter::formatMinor($priceMinor, $currency) . ')',
                                        ];
                                    })
                                    ->toArray();
                            })
                            ->getOptionLabelUsing(function ($value): ?string {
                                if (! is_string($value) || ! Str::isUuid($value) || ! $this->productsPackageAvailable()) {
                                    return null;
                                }

                                $query = CatalogReference::applyOwnerScope(Product::query(), 'products');

                                $product = $query
                                    ->whereKey($value)
                                    ->first();

                                if (! $product instanceof Product) {
                                    return null;
                                }

                                $name = (string) $product->getAttribute('name');
                                $priceMinor = (int) $product->getAttribute('price');
                                $currency = (string) ($product->getAttribute('currency') ?? config('commerce-support.currency.default', 'MYR'));

                                return $name . ' (Base: ' . MoneyFormatter::formatMinor($priceMinor, $currency) . ')';
                            }),

                        Forms\Components\Select::make('variant_id')
                            ->label('Variant')
                            ->searchable()
                            ->required()
                            ->visible(fn (Get $get) => $get('product_type') === 'variant')
                            ->getSearchResultsUsing(function (string $search): array {
                                if (! $this->productsPackageAvailable()) {
                                    return [];
                                }

                                $pattern = LikeSearch::contains($search);

                                return Variant::query()
                                    ->with('product')
                                    ->where(function ($query) use ($pattern): void {
                                        LikeSearch::whereLike($query, 'sku', $pattern);
                                        $query->orWhereHas('product', function ($inner) use ($pattern): void {
                                            LikeSearch::whereLike(
                                                CatalogReference::applyOwnerScope($inner, 'products'),
                                                'name',
                                                $pattern,
                                            );
                                        });
                                    })
                                    ->whereHas('product', function ($query): void {
                                        CatalogReference::applyOwnerScope($query, 'products');
                                    })
                                    ->limit(50)
                                    ->get()
                                    ->mapWithKeys(function (Variant $variant): array {
                                        $product = $variant->getRelation('product');
                                        $product = $product instanceof Product ? $product : null;
                                        $productName = (string) $product?->getAttribute('name');
                                        $sku = (string) $variant->getAttribute('sku');

                                        $variantPrice = $variant->getAttribute('price');
                                        $variantPriceMinor = is_int($variantPrice) ? $variantPrice : null;

                                        $productPrice = $product?->getAttribute('price');
                                        $productPriceMinor = is_int($productPrice) ? $productPrice : 0;

                                        $priceMinor = $variantPriceMinor ?? $productPriceMinor;
                                        $currency = (string) ($variant->getAttribute('currency') ?? $product?->getAttribute('currency') ?? config('commerce-support.currency.default', 'MYR'));

                                        return [
                                            (string) $variant->getKey() => $productName . ' - ' . $sku . ' (' . MoneyFormatter::formatMinor($priceMinor, $currency) . ')',
                                        ];
                                    })
                                    ->toArray();
                            })
                            ->getOptionLabelUsing(function ($value): ?string {
                                if (! is_string($value) || ! Str::isUuid($value) || ! $this->productsPackageAvailable()) {
                                    return null;
                                }

                                $variant = Variant::query()
                                    ->with('product')
                                    ->whereKey($value)
                                    ->whereHas('product', function ($query): void {
                                        CatalogReference::applyOwnerScope($query, 'products');
                                    })
                                    ->first();

                                if (! $variant instanceof Variant) {
                                    return null;
                                }

                                $product = $variant->getRelation('product');
                                $product = $product instanceof Product ? $product : null;
                                $productName = (string) $product?->getAttribute('name');
                                $sku = (string) $variant->getAttribute('sku');

                                $variantPrice = $variant->getAttribute('price');
                                $variantPriceMinor = is_int($variantPrice) ? $variantPrice : null;

                                $productPrice = $product?->getAttribute('price');
                                $productPriceMinor = is_int($productPrice) ? $productPrice : 0;

                                $priceMinor = $variantPriceMinor ?? $productPriceMinor;
                                $currency = (string) ($variant->getAttribute('currency') ?? $product?->getAttribute('currency') ?? config('commerce-support.currency.default', 'MYR'));

                                return $productName . ' - ' . $sku . ' (' . MoneyFormatter::formatMinor($priceMinor, $currency) . ')';
                            }),

                        Forms\Components\Select::make('customer_id')
                            ->label('Customer')
                            ->searchable()
                            ->helperText('Optional: simulate for a specific customer')
                            ->visible(fn (): bool => class_exists(Customer::class))
                            ->getSearchResultsUsing(function (string $search): array {
                                if (! class_exists(Customer::class)) {
                                    return [];
                                }

                                $query = CatalogReference::applyOwnerScope(Customer::query(), 'customers', includeGlobal: $this->customerIncludesGlobal());

                                $pattern = LikeSearch::contains($search);

                                return $query
                                    ->where(function (Builder $query) use ($pattern): void {
                                        LikeSearch::whereLike($query, 'first_name', $pattern);
                                        LikeSearch::orWhereLike($query, 'last_name', $pattern);
                                        LikeSearch::orWhereLike($query, 'company', $pattern);
                                    })
                                    ->limit(50)
                                    ->get()
                                    ->mapWithKeys(function (Customer $customer): array {
                                        $fullName = (string) $customer->getAttribute('full_name');
                                        $email = (string) $customer->getAttribute('email');

                                        return [
                                            (string) $customer->getKey() => $fullName . ' (' . $email . ')',
                                        ];
                                    })
                                    ->toArray();
                            })
                            ->getOptionLabelUsing(function ($value): ?string {
                                if (! is_string($value) || ! Str::isUuid($value) || ! class_exists(Customer::class)) {
                                    return null;
                                }

                                $query = CatalogReference::applyOwnerScope(Customer::query(), 'customers', includeGlobal: $this->customerIncludesGlobal());

                                $customer = $query
                                    ->whereKey($value)
                                    ->first();

                                if (! $customer instanceof Customer) {
                                    return null;
                                }

                                $fullName = (string) $customer->getAttribute('full_name');
                                $email = (string) $customer->getAttribute('email');

                                return $fullName . ' (' . $email . ')';
                            }),

                        Forms\Components\TextInput::make('quantity')
                            ->label('Quantity')
                            ->numeric()
                            ->required()
                            ->default(1)
                            ->minValue(1),

                        Forms\Components\DateTimePicker::make('effective_date')
                            ->label('Effective Date')
                            ->default(CarbonImmutable::now())
                            ->native(false)
                            ->helperText('Simulate pricing at a specific date/time'),
                    ])
                    ->columns(2),
            ])
            ->statePath('data');
    }

    public function calculate(): void
    {
        /** @var array<string, mixed> $data */
        $data = $this->data ?? [];

        // Server-side validation: the form rules are bypassable through
        // direct Livewire calls, so invalid input yields no result instead
        // of reaching the calculator.
        $input = self::validatedSimulationInput($data);

        if ($input === null) {
            $this->result = null;

            return;
        }

        if (! $this->productsPackageAvailable()) {
            $this->result = null;

            return;
        }

        $priceable = null;
        if ($input['product_type'] === 'product') {
            $query = CatalogReference::applyOwnerScope(Product::query(), 'products');

            $priceable = $query->find($input['id']);
        } else {
            $priceable = Variant::query()
                ->whereHas('product', function ($query): void {
                    CatalogReference::applyOwnerScope($query, 'products');
                })
                ->find($input['id']);
        }

        if (! $priceable) {
            $this->result = null;

            return;
        }

        $customer = null;

        $customerId = Arr::get($data, 'customer_id');
        if (is_string($customerId) && Str::isUuid($customerId) && class_exists(Customer::class)) {
            $query = CatalogReference::applyOwnerScope(Customer::query(), 'customers', includeGlobal: $this->customerIncludesGlobal());
            $customer = $query->find($customerId);
        }

        $pricingService = app(PriceCalculatorInterface::class);
        $context = $customer ? ['customer_id' => (string) $customer->getKey()] : [];

        $effectiveAt = Arr::get($data, 'effective_date');

        if ($effectiveAt instanceof DateTimeInterface) {
            $context['effective_at'] = $effectiveAt;
        } elseif (is_string($effectiveAt) && $effectiveAt !== '' && strtotime($effectiveAt) !== false) {
            $context['effective_at'] = $effectiveAt;
        }
        /** @var Priceable $priceable */
        $priceResult = $pricingService->calculate(
            item: $priceable,
            quantity: $input['quantity'],
            context: $context
        );

        $this->result = [
            'original_price' => $priceResult->originalPrice,
            'final_price' => $priceResult->finalPrice,
            'discount_amount' => $priceResult->discountAmount,
            'discount_source' => $priceResult->discountSource,
            'discount_percentage' => $priceResult->discountPercentage,
            'price_list_name' => $priceResult->priceListName,
            'tier_description' => $priceResult->tierDescription,
            'promotion_name' => $priceResult->promotionName,
            'breakdown' => $priceResult->breakdown,
            'quantity' => $input['quantity'],
            'currency' => $priceResult->currency,
            'unit_price' => $priceResult->finalPrice,
            'total_price' => $priceResult->finalPrice * $input['quantity'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{product_type: string, id: string, quantity: int}|null
     */
    private static function validatedSimulationInput(array $data): ?array
    {
        if ($data === []) {
            return null;
        }

        $productType = $data['product_type'] ?? null;

        if (! in_array($productType, ['product', 'variant'], true)) {
            return null;
        }

        $id = $productType === 'product' ? ($data['product_id'] ?? null) : ($data['variant_id'] ?? null);

        if (! is_string($id) || ! Str::isUuid($id)) {
            return null;
        }

        $quantity = $data['quantity'] ?? null;

        if (is_int($quantity)) {
            $qty = $quantity;
        } elseif (is_string($quantity) && preg_match('/^\d+$/', mb_trim($quantity)) === 1) {
            $qty = (int) $quantity;
        } else {
            return null;
        }

        if ($qty < 1 || $qty > 1000000) {
            return null;
        }

        return ['product_type' => $productType, 'id' => (string) $id, 'quantity' => $qty];
    }

    public function clear(): void
    {
        $this->result = null;
        $this->getSchema('form')?->fill();
    }

    public function resultInfolist(Schema $schema): Schema
    {
        if (! $this->result) {
            return $schema->schema([]);
        }

        return $schema
            ->state($this->result)
            ->schema([
                Section::make('Price Calculation Result')
                    ->schema([
                        Grid::make(3)
                            ->schema([
                                TextEntry::make('original_price')
                                    ->label('Original Price (per unit)')
                                    ->formatStateUsing(fn ($state): string => $this->formatResultAmount((int) $state))
                                    ->weight(FontWeight::Bold),

                                TextEntry::make('final_price')
                                    ->label('Final Price (per unit)')
                                    ->formatStateUsing(fn ($state): string => $this->formatResultAmount((int) $state))
                                    ->weight(FontWeight::Bold)
                                    ->color('success'),

                                TextEntry::make('discount_amount')
                                    ->label('Discount (per unit)')
                                    ->formatStateUsing(fn ($state): string => $this->formatResultAmount((int) $state))
                                    ->weight(FontWeight::Bold)
                                    ->color('danger'),
                            ]),

                        Grid::make(2)
                            ->schema([
                                TextEntry::make('quantity')
                                    ->label('Quantity')
                                    ->weight(FontWeight::Bold),

                                TextEntry::make('total_price')
                                    ->label('Total Price')
                                    ->formatStateUsing(fn ($state): string => $this->formatResultAmount((int) $state))
                                    ->weight(FontWeight::Bold)
                                    ->size(TextSize::Large)
                                    ->color('success'),
                            ]),
                    ]),

                Section::make('Applied Pricing Rules')
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                TextEntry::make('price_list_name')
                                    ->label('Price List')
                                    ->placeholder('Default pricing')
                                    ->badge()
                                    ->color('info'),

                                TextEntry::make('promotion_name')
                                    ->label('Promotion')
                                    ->placeholder('No promotion applied')
                                    ->badge()
                                    ->color('warning'),

                                TextEntry::make('tier_description')
                                    ->label('Price Tier')
                                    ->placeholder('No tier pricing')
                                    ->badge()
                                    ->color('success'),

                                TextEntry::make('discount_percentage')
                                    ->label('Discount Percentage')
                                    ->placeholder('0%')
                                    ->suffix('%')
                                    ->numeric(decimalPlaces: 2),
                            ]),

                        TextEntry::make('discount_source')
                            ->label('Discount Source')
                            ->placeholder('No discount applied')
                            ->columnSpanFull(),
                    ])
                    ->visible(
                        fn (): bool => ! empty($this->result['price_list_name']) ||
                        ! empty($this->result['promotion_name']) ||
                        ! empty($this->result['tier_description']) ||
                        ! empty($this->result['discount_source'])
                    ),

                Section::make('Breakdown')
                    ->schema([
                        RepeatableEntry::make('breakdown')
                            ->label('')
                            ->schema([
                                TextEntry::make('step')
                                    ->label('Step'),
                                TextEntry::make('value')
                                    ->label('Value')
                                    ->formatStateUsing(fn ($state): string => is_numeric($state) ? $this->formatResultAmount((int) $state) : (string) $state),
                            ])
                            ->columns(2),
                    ])
                    ->visible(fn () => ! empty($this->result['breakdown']))
                    ->collapsible(),
            ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('calculate')
                ->label('Calculate Price')
                ->icon('heroicon-o-calculator')
                ->color('primary')
                ->action('calculate'),
            Action::make('clear')
                ->label('Clear')
                ->icon('heroicon-o-x-mark')
                ->color('gray')
                ->action('clear')
                ->visible(fn () => $this->result !== null),
        ];
    }

    private function productsUnavailableSchema(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Section::make('Price Simulator Unavailable')
                    ->description('Install the Products package to enable product and variant price simulation.')
                    ->schema([
                        Forms\Components\Placeholder::make('products_package_unavailable')
                            ->label('Products package required')
                            ->content('The Price Simulator is disabled until aiarmada/products is installed.'),
                    ]),
            ])
            ->statePath('data');
    }

    private function formatResultAmount(int $amountMinor): string
    {
        return MoneyFormatter::formatMinor($amountMinor, (string) ($this->result['currency'] ?? config('commerce-support.currency.default', 'MYR')));
    }
}
