<?php

declare(strict_types=1);

namespace AIArmada\FilamentTax\Resources\TaxRateResource\Schemas;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Tax\Actions\SaveTaxZoneAction;
use AIArmada\Tax\Models\TaxClass;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get as GetFormState;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

final class TaxRateForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Group::make()
                    ->schema([
                        Section::make('Rate Details')
                            ->schema([
                                Select::make('zone_id')
                                    ->label('Tax Zone')
                                    ->relationship(
                                        'zone',
                                        'name',
                                        modifyQueryUsing: fn (Builder $query): Builder => OwnerUiScope::apply($query, includeGlobal: false),
                                    )
                                    ->required()
                                    ->searchable()
                                    ->preload()
                                    ->createOptionForm(fn (): ?array => Filament::auth()->user()?->can('tax.zones.create') ? [
                                        TextInput::make('name')->required()->maxLength(255),
                                        TextInput::make('code')->required()->maxLength(20),
                                    ] : null)
                                    ->createOptionUsing(function (array $data): string {
                                        Gate::forUser(Filament::auth()->user())->authorize('tax.zones.create');

                                        return (string) app(SaveTaxZoneAction::class)->execute($data)->getKey();
                                    }),

                                TextInput::make('name')
                                    ->label('Rate Name')
                                    ->required()
                                    ->maxLength(255)
                                    ->placeholder('e.g., SST, VAT, GST')
                                    ->helperText('Descriptive name for this tax rate'),

                                Select::make('tax_class')
                                    ->label('Tax Class')
                                    ->options(
                                        fn (): array => OwnerUiScope::apply(TaxClass::query(), includeGlobal: false)
                                            ->where('is_active', true)
                                            ->orderBy('position')
                                            ->pluck('name', 'slug')
                                            ->toArray() ?: ['standard' => 'Standard', 'reduced' => 'Reduced', 'zero' => 'Zero Rate', 'exempt' => 'Exempt']
                                    )
                                    ->default('standard')
                                    ->searchable()
                                    ->required(),

                                TextInput::make('rate')
                                    ->label('Tax Rate')
                                    ->numeric()
                                    ->suffix('%')
                                    ->required()
                                    ->minValue(0)
                                    ->maxValue(100)
                                    ->step(0.001)
                                    ->default(0)
                                    ->formatStateUsing(fn ($state): ?float => $state === null ? null : ((float) $state) / 100)
                                    ->dehydrateStateUsing(fn ($state): float => round(((float) $state) * 100, 1))
                                    ->helperText('Tax percentage (e.g., 6 for 6%)'),
                            ])
                            ->columns(2),

                        Section::make('Application Rules')
                            ->schema([
                                DateTimePicker::make('effective_from')->timezone('UTC')->label('Effective from'),

                                DateTimePicker::make('effective_until')->timezone('UTC')->label('Effective until'),

                                Toggle::make('is_compound')
                                    ->label('Compound Tax')
                                    ->helperText('Calculate this tax on top of other taxes')
                                    ->default(false)
                                    ->inline(false),

                                Toggle::make('is_shipping')
                                    ->label('Apply to Shipping')
                                    ->helperText('Include shipping costs in tax calculation')
                                    ->default(true)
                                    ->inline(false),

                                TextInput::make('priority')
                                    ->label('Priority')
                                    ->numeric()
                                    ->default(0)
                                    ->helperText('Higher priority rates are applied first')
                                    ->minValue(0),
                            ])
                            ->columns(3),
                    ])
                    ->columnSpan(['lg' => 2]),

                Group::make()
                    ->schema([
                        Section::make('Status')
                            ->schema([
                                Toggle::make('is_active')
                                    ->label('Active')
                                    ->default(true)
                                    ->helperText('Enable/disable this tax rate'),

                                Placeholder::make('rate_info')
                                    ->label('Effective Rate')
                                    ->content(function ($record, GetFormState $get) {
                                        $rateFromFormState = $get('rate');

                                        if ($rateFromFormState !== null) {
                                            $percentage = (float) $rateFromFormState;

                                            return number_format($percentage, abs($percentage * 100 - round($percentage * 100)) < 0.00000001 ? 2 : 3) . '%';
                                        }

                                        $storedRate = (float) ($record?->rate ?? 0);

                                        return number_format($storedRate / 100, floor($storedRate) === $storedRate ? 2 : 3) . '%';
                                    }),

                                Placeholder::make('created_info')
                                    ->label('Created')
                                    ->content(fn ($record) => $record?->created_at?->diffForHumans() ?? 'Not created yet'),
                            ]),

                        Section::make('Additional Info')
                            ->schema([
                                Textarea::make('description')
                                    ->label('Description')
                                    ->rows(3)
                                    ->helperText('Optional description or notes'),
                            ]),
                    ])
                    ->columnSpan(['lg' => 1]),
            ])
            ->columns(3);
    }
}
