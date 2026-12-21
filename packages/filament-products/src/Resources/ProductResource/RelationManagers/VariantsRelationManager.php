<?php

declare(strict_types=1);

namespace AIArmada\FilamentProducts\Resources\ProductResource\RelationManagers;

use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRelationManagerOwnerContext;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\CommerceSupport\Support\MoneyNormalizer;
use AIArmada\CommerceSupport\Support\OwnerUniqueRule;
use AIArmada\Products\Actions\GenerateVariants;
use AIArmada\Products\Actions\SaveVariant;
use AIArmada\Products\Exceptions\VariantGenerationLimitExceeded;
use AIArmada\Products\Models\Product;
use AIArmada\Products\Models\Variant;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\LazyCollection;
use Illuminate\Validation\Rules\Unique;
use Throwable;

final class VariantsRelationManager extends RelationManager
{
    use VerifiesRelationManagerOwnerContext;

    protected static string $relationship = 'variants';

    protected static ?string $recordTitleAttribute = 'sku';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof Product && $ownerRecord->supportsVariants();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                TextInput::make('sku')
                    ->label('SKU')
                    ->required()
                    ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule): Unique => OwnerUniqueRule::scopeToOwner($rule, Variant::class))
                    ->maxLength(100),

                TextInput::make('barcode')
                    ->label('Barcode')
                    ->maxLength(100),

                Section::make('Pricing')
                    ->schema([
                        TextInput::make('price')
                            ->label('Price Override')
                            ->numeric()
                            ->prefix('RM')
                            ->helperText('Leave blank to use product price'),

                        TextInput::make('compare_price')
                            ->label('Compare Price')
                            ->numeric()
                            ->prefix('RM'),

                        TextInput::make('cost')
                            ->label('Cost')
                            ->numeric()
                            ->prefix('RM'),
                    ])
                    ->columns(3),

                Section::make('Physical Attributes')
                    ->schema([
                        TextInput::make('weight')
                            ->label('Weight')
                            ->numeric()
                            ->suffix('kg'),

                        Grid::make(3)
                            ->schema([
                                TextInput::make('length')
                                    ->label('Length')
                                    ->numeric()
                                    ->suffix('cm'),

                                TextInput::make('width')
                                    ->label('Width')
                                    ->numeric()
                                    ->suffix('cm'),

                                TextInput::make('height')
                                    ->label('Height')
                                    ->numeric()
                                    ->suffix('cm'),
                            ]),
                    ])
                    ->collapsible(),

                Toggle::make('is_enabled')
                    ->label('Enabled')
                    ->default(true),

                Toggle::make('is_default')
                    ->label('Default Variant'),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('sku')
            ->columns([
                Tables\Columns\TextColumn::make('sku')
                    ->label('SKU')
                    ->searchable()
                    ->sortable()
                    ->copyable(),

                Tables\Columns\TextColumn::make('optionValues.name')
                    ->label('Options')
                    ->badge()
                    ->separator(', '),

                Tables\Columns\TextColumn::make('price')
                    ->label('Price')
                    ->formatStateUsing(fn ($state): ?string => $state === null
                        ? null
                        : MoneyFormatter::formatMinor((int) $state, (string) ($this->getOwnerRecord()->currency ?? config('products.defaults.currency', 'MYR'))))
                    ->placeholder('Uses product price'),

                Tables\Columns\IconColumn::make('is_default')
                    ->label('Default')
                    ->boolean(),

                Tables\Columns\IconColumn::make('is_enabled')
                    ->label('Enabled')
                    ->boolean(),
            ])
            ->filters([
                Tables\Filters\TernaryFilter::make('is_enabled')
                    ->label('Enabled'),
            ])
            ->headerActions([
                Action::make('generate_variants')
                    ->label('Generate variants')
                    ->requiresConfirmation()
                    ->action(function (): void {
                        $ownerRecord = $this->getOwnerRecord();

                        if (! $ownerRecord instanceof Product) {
                            return;
                        }

                        Gate::authorize('update', $ownerRecord);

                        try {
                            app(GenerateVariants::class)->execute($ownerRecord);

                            Notification::make()
                                ->success()
                                ->title('Variant generation started')
                                ->body('Existing SKUs are skipped and larger matrices are queued.')
                                ->send();
                        } catch (VariantGenerationLimitExceeded $exception) {
                            Notification::make()
                                ->danger()
                                ->title('Variant limit exceeded')
                                ->body($exception->getMessage())
                                ->send();
                        }
                    }),
                CreateAction::make()
                    ->mutateFormDataUsing(function (array $data): array {
                        if (isset($data['price']) && is_numeric($data['price'])) {
                            $data['price'] = MoneyNormalizer::fromDecimal((string) $data['price']);
                        }
                        if (isset($data['compare_price']) && is_numeric($data['compare_price'])) {
                            $data['compare_price'] = MoneyNormalizer::fromDecimal((string) $data['compare_price']);
                        }
                        if (isset($data['cost']) && is_numeric($data['cost'])) {
                            $data['cost'] = MoneyNormalizer::fromDecimal((string) $data['cost']);
                        }

                        return $data;
                    })
                    ->using(fn (array $data): Variant => app(SaveVariant::class)->create($this->catalogProduct(), $data)),
            ])
            ->actions([
                EditAction::make()
                    ->mutateRecordDataUsing(function (array $data): array {
                        if (isset($data['price'])) {
                            $data['price'] = MoneyNormalizer::toDecimalString((int) $data['price']);
                        }
                        if (isset($data['compare_price'])) {
                            $data['compare_price'] = MoneyNormalizer::toDecimalString((int) $data['compare_price']);
                        }
                        if (isset($data['cost'])) {
                            $data['cost'] = MoneyNormalizer::toDecimalString((int) $data['cost']);
                        }

                        return $data;
                    })
                    ->mutateFormDataUsing(function (array $data): array {
                        if (isset($data['price']) && is_numeric($data['price'])) {
                            $data['price'] = MoneyNormalizer::fromDecimal((string) $data['price']);
                        }
                        if (isset($data['compare_price']) && is_numeric($data['compare_price'])) {
                            $data['compare_price'] = MoneyNormalizer::fromDecimal((string) $data['compare_price']);
                        }
                        if (isset($data['cost']) && is_numeric($data['cost'])) {
                            $data['cost'] = MoneyNormalizer::fromDecimal((string) $data['cost']);
                        }

                        return $data;
                    })
                    ->using(fn (Variant $record, array $data): Variant => app(SaveVariant::class)->update($this->catalogProduct(), $record, $data)),
                DeleteAction::make()
                    ->using(fn (Variant $record): bool => app(SaveVariant::class)->delete($this->catalogProduct(), $record)),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->authorizeIndividualRecords('delete')
                        ->using(function (DeleteBulkAction $action, Collection | LazyCollection $records): void {
                            $reported = false;
                            $product = $this->catalogProduct();

                            foreach ($records as $record) {
                                try {
                                    if (! $record instanceof Variant
                                        || ! app(SaveVariant::class)->delete($product, $record)) {
                                        $action->reportBulkProcessingFailure();
                                    }
                                } catch (Throwable $exception) {
                                    $action->reportBulkProcessingFailure();

                                    if (! $reported) {
                                        report($exception);
                                        $reported = true;
                                    }
                                }
                            }
                        }),
                    BulkAction::make('enable')
                        ->label('Enable')
                        ->icon('heroicon-o-check-circle')
                        ->authorize(fn (): bool => FilamentGate::allows('updateAny', Variant::class))
                        ->authorizeIndividualRecords('update')
                        ->action(function (Collection $records): void {
                            /** @var Collection<int, Variant> $records */
                            $records->each(function (Variant $record): void {
                                app(SaveVariant::class)->update($this->catalogProduct(), $record, ['is_enabled' => true]);
                            });
                        }),
                    BulkAction::make('disable')
                        ->label('Disable')
                        ->icon('heroicon-o-x-circle')
                        ->authorize(fn (): bool => FilamentGate::allows('updateAny', Variant::class))
                        ->authorizeIndividualRecords('update')
                        ->action(function (Collection $records): void {
                            /** @var Collection<int, Variant> $records */
                            $records->each(function (Variant $record): void {
                                app(SaveVariant::class)->update($this->catalogProduct(), $record, ['is_enabled' => false]);
                            });
                        }),
                ]),
            ]);
    }

    private function catalogProduct(): Product
    {
        $product = $this->getOwnerRecord();
        abort_unless($product instanceof Product, 404);

        return $product;
    }
}
