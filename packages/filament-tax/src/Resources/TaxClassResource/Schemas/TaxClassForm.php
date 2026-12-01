<?php

declare(strict_types=1);

namespace AIArmada\FilamentTax\Resources\TaxClassResource\Schemas;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Tax\Models\TaxClass;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Set as SetFormState;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Unique;

final class TaxClassForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Section::make('Tax Class Details')
                    ->schema([
                        TextInput::make('name')
                            ->label('Name')
                            ->required()
                            ->maxLength(255)
                            ->live(onBlur: true)
                            ->afterStateUpdated(
                                function (SetFormState $set, ?string $state, string $operation): void {
                                    if ($operation === 'create') {
                                        $set('slug', Str::slug($state ?? ''));
                                    }
                                }
                            ),

                        TextInput::make('slug')
                            ->label('Slug')
                            ->required()
                            ->maxLength(50)
                            ->disabled(fn (string $operation): bool => $operation !== 'create')
                            ->unique(ignoreRecord: true, modifyRuleUsing: function (Unique $rule): Unique {
                                $config = OwnerScopeConfigFactory::forModelClass(TaxClass::class);

                                if (! $config->enabled) {
                                    return $rule;
                                }

                                $owner = OwnerUiScope::resolveOwner(TaxClass::class);

                                if ($owner !== null) {
                                    return $rule
                                        ->where($config->ownerTypeColumn, $owner->getMorphClass())
                                        ->where($config->ownerIdColumn, $owner->getKey());
                                }

                                return $rule
                                    ->whereNull($config->ownerTypeColumn)
                                    ->whereNull($config->ownerIdColumn);
                            }),

                        Textarea::make('description')
                            ->label('Description')
                            ->rows(3)
                            ->columnSpanFull(),

                        Toggle::make('is_default')
                            ->label('Default Tax Class')
                            ->helperText('Applied when no class is specified'),

                        Toggle::make('is_active')
                            ->label('Active')
                            ->default(true),

                        TextInput::make('position')
                            ->label('Display Order')
                            ->numeric()
                            ->default(0),
                    ])
                    ->columns(2),
            ]);
    }
}
