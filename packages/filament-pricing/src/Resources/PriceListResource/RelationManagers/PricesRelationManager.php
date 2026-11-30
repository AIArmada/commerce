<?php

declare(strict_types=1);

namespace AIArmada\FilamentPricing\Resources\PriceListResource\RelationManagers;

use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRelationManagerOwnerContext;
use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\FilamentPricing\Actions\DeletePricingBulkAction;
use AIArmada\FilamentPricing\Support\CatalogReference;
use AIArmada\Pricing\Actions\SavePrice;
use AIArmada\Pricing\Models\Price;
use AIArmada\Products\Models\Product;
use AIArmada\Products\Models\Variant;
use Filament\Actions;
use Filament\Forms;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class PricesRelationManager extends RelationManager
{
    use VerifiesRelationManagerOwnerContext;

    protected static string $relationship = 'prices';

    protected static ?string $title = 'Prices';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Forms\Components\Select::make('priceable_type')
                    ->label('Type')
                    ->options([
                        Product::class => 'Product',
                        Variant::class => 'Variant',
                    ])
                    ->required()
                    ->live()
                    ->default(Product::class),

                Forms\Components\Select::make('priceable_id')
                    ->label('Product/Variant')
                    ->searchable()
                    ->required()
                    ->getSearchResultsUsing(function (string $search, Get $get): array {
                        $type = $get('priceable_type');

                        if ($type === Product::class) {
                            $query = CatalogReference::applyOwnerScope(Product::query(), 'products');

                            LikeSearch::whereLike($query, 'name', LikeSearch::contains($search));

                            return $query
                                ->limit(50)
                                ->pluck('name', 'id')
                                ->toArray();
                        }

                        if ($type === Variant::class) {
                            $variantQuery = Variant::query();

                            return $variantQuery
                                ->with('product')
                                ->whereHas('product', function ($query): void {
                                    CatalogReference::applyOwnerScope($query, 'products');
                                })
                                ->where(function ($query) use ($search): void {
                                    $pattern = LikeSearch::contains($search);
                                    LikeSearch::whereLike($query, 'sku', $pattern);
                                    $query->orWhereHas('product', fn ($inner) => LikeSearch::whereLike($inner, 'name', $pattern));
                                })
                                ->limit(50)
                                ->get()
                                ->mapWithKeys(fn ($v): array => [$v->id => ($v->product->name ?? 'Variant') . ' - ' . $v->sku])
                                ->toArray();
                        }

                        return [];
                    })
                    ->getOptionLabelUsing(function ($value, Get $get): ?string {
                        if ($value === null) {
                            return null;
                        }

                        $type = $get('priceable_type');

                        if (! in_array($type, CatalogReference::allowedTypes(), true)) {
                            return null;
                        }

                        /** @var Builder<Model> $query */
                        $query = $type === Variant::class
                            ? Variant::query()->whereHas('product', static function (Builder $query): void {
                                CatalogReference::applyOwnerScope($query, 'products');
                            })
                            : CatalogReference::applyOwnerScope(Product::query(), 'products');

                        $record = $query
                            ->whereKey($value)
                            ->first();

                        if (! $record) {
                            return null;
                        }

                        if ($record instanceof Variant) {
                            $record->loadMissing('product');

                            return ($record->product->name ?? 'Variant') . ' - ' . $record->sku;
                        }

                        return (string) ($record->name ?? $record->sku ?? $record->getKey());
                    })
                    ->columnSpanFull(),

                Forms\Components\TextInput::make('amount')
                    ->label('Price (cents)')
                    ->numeric()
                    ->required()
                    ->helperText(fn (): string => sprintf(
                        'Enter price in minor units (e.g., 1000 = %s)',
                        MoneyFormatter::formatMinor(1000, (string) config('pricing.defaults.currency', 'MYR'))
                    )),

                Forms\Components\TextInput::make('compare_amount')
                    ->label('Compare Price (cents)')
                    ->numeric()
                    ->helperText('Original price for strike-through display'),

                Forms\Components\TextInput::make('min_quantity')
                    ->label('Minimum Quantity')
                    ->numeric()
                    ->default(1),

                Forms\Components\Select::make('currency')
                    ->options([
                        'MYR' => 'MYR',
                        'USD' => 'USD',
                        'SGD' => 'SGD',
                    ])
                    ->default('MYR'),

                Forms\Components\DateTimePicker::make('starts_at')
                    ->label('Start Date'),

                Forms\Components\DateTimePicker::make('ends_at')
                    ->label('End Date'),
            ])
            ->columns(2);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('priceable'))
            ->columns([
                Tables\Columns\TextColumn::make('priceable_type')
                    ->label('Type')
                    ->formatStateUsing(fn ($state) => class_basename($state)),

                Tables\Columns\TextColumn::make('priceable.name')
                    ->label('Product')
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        $pattern = LikeSearch::contains($search);

                        return $query->whereHasMorph(
                            'priceable',
                            [Product::class, Variant::class],
                            static function (Builder $inner, string $type) use ($pattern): void {
                                if ($type === Product::class) {
                                    LikeSearch::whereLike($inner, 'name', $pattern);

                                    return;
                                }

                                LikeSearch::whereLike($inner, 'sku', $pattern);
                            },
                        );
                    }),

                Tables\Columns\TextColumn::make('amount')
                    ->label('Price')
                    ->formatStateUsing(fn ($state, $record): string => MoneyFormatter::formatMinor((int) $state, (string) ($record->currency ?? config('pricing.defaults.currency', 'MYR'))))
                    ->sortable(),

                Tables\Columns\TextColumn::make('compare_amount')
                    ->label('Compare')
                    ->formatStateUsing(fn ($state, $record): ?string => $state === null ? null : MoneyFormatter::formatMinor((int) $state, (string) ($record->currency ?? config('pricing.defaults.currency', 'MYR'))))
                    ->placeholder('-'),

                Tables\Columns\TextColumn::make('min_quantity')
                    ->label('Min Qty')
                    ->alignEnd(),

                Tables\Columns\TextColumn::make('starts_at')
                    ->label('Starts')
                    ->dateTime('d M Y')
                    ->placeholder('Always'),

                Tables\Columns\TextColumn::make('ends_at')
                    ->label('Ends')
                    ->dateTime('d M Y')
                    ->placeholder('Never'),
            ])
            ->headerActions([
                Actions\CreateAction::make()
                    ->mutateFormDataUsing(fn (array $data): array => CatalogReference::validateFormData($data, 'priceable_type', 'priceable_id'))
                    ->using(fn (array $data): Price => app(SavePrice::class)->create([...$data, 'price_list_id' => $this->getOwnerRecord()->getKey()])),
            ])
            ->actions([
                Actions\EditAction::make()
                    ->mutateFormDataUsing(fn (array $data): array => CatalogReference::validateFormData($data, 'priceable_type', 'priceable_id'))
                    ->using(fn (Price $record, array $data): Price => app(SavePrice::class)->update($record, [...$data, 'price_list_id' => $this->getOwnerRecord()->getKey()])),
                Actions\DeleteAction::make()
                    ->using(fn (Price $record): bool => app(SavePrice::class)->delete($record)),
            ])
            ->bulkActions([
                Actions\BulkActionGroup::make([
                    DeletePricingBulkAction::make(),
                ]),
            ]);
    }
}
