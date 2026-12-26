<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources\TrackedPropertyResource\Schemas;

use AIArmada\CommerceSupport\Support\OwnerUniqueRule;
use AIArmada\FilamentSignals\Platform\SignalFormOptionLists;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use DateTimeZone;
use Filament\Forms;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;

final class TrackedPropertyForm
{
    public static function configure(Schema $schema): Schema
    {
        $timezones = DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC);
        $currencies = array_keys(SignalFormOptionLists::currencies());

        return $schema->schema([
            Section::make('Property')
                ->schema([
                    Forms\Components\TextInput::make('name')
                        ->required()
                        ->maxLength(255)
                        ->live(onBlur: true)
                        ->afterStateUpdated(function (Set $set, ?string $state, mixed $record = null): void {
                            // The slug is a stable key used by tracker/heatmap config and APIs;
                            // renaming a property must not rewrite it silently on edit.
                            if ($record instanceof Model) {
                                return;
                            }

                            $set('slug', $state ? Str::slug($state) : '');
                        }),

                    Forms\Components\TextInput::make('slug')
                        ->required()
                        ->maxLength(255)
                        ->alphaDash()
                        ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule): Unique => OwnerUniqueRule::scopeToOwner($rule, TrackedProperty::class)),

                    Forms\Components\TextInput::make('domain')
                        ->maxLength(255),

                    Forms\Components\Select::make('type')
                        ->options([
                            'website' => 'Website',
                            'storefront' => 'Storefront',
                            'app' => 'App',
                        ])
                        ->default('website')
                        ->required(),

                    Forms\Components\TextInput::make('timezone')
                        ->disabledOn('edit')
                        ->helperText('Reporting timezone is fixed when the property is created. Use an IANA timezone such as UTC or Asia/Kuala_Lumpur.')
                        ->default(config('signals.defaults.timezone', 'UTC'))
                        ->required()
                        ->rules([Rule::in($timezones)])
                        ->maxLength(100),

                    Forms\Components\TextInput::make('currency')
                        ->disabledOn('edit')
                        ->helperText('Reporting currency is fixed when the property is created.')
                        ->default(config('signals.defaults.currency', 'MYR'))
                        ->required(fn (): bool => (bool) config('signals.features.monetary.enabled', true))
                        ->rules([Rule::in($currencies)])
                        ->length(3)
                        ->visible(fn (): bool => (bool) config('signals.features.monetary.enabled', true)),

                    Forms\Components\TextInput::make('write_key')
                        ->required()
                        ->default(Str::random(40))
                        ->unique(ignoreRecord: true)
                        ->maxLength(100)
                        ->helperText('Use this key from your tracker or ingestion client.'),

                    Forms\Components\Toggle::make('is_active')
                        ->default(true),
                ])
                ->columns(2),
        ]);
    }
}
