<?php

declare(strict_types=1);

namespace AIArmada\FilamentCustomers\Resources\SegmentResource\Schemas;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Customers\Enums\CustomerStatus;
use AIArmada\Customers\Enums\SegmentType;
use AIArmada\Customers\Features\Segmentation\Api\SegmentationApi;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final class SegmentForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Group::make()
                    ->schema([
                        Section::make('Segment Information')
                            ->schema([
                                TextInput::make('name')
                                    ->label('Segment Name')
                                    ->required()
                                    ->maxLength(255)
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(
                                        fn (Set $set, ?string $state) => $set('slug', Str::slug($state ?? ''))
                                    ),

                                TextInput::make('slug')
                                    ->label('Slug')
                                    ->required()
                                    ->maxLength(100)
                                    ->unique(ignoreRecord: true, modifyRuleUsing: function ($rule) {
                                        $segmentClass = ModelClassGuard::assertModelClass(app(SegmentationApi::class)->segmentModelClass());
                                        $config = OwnerScopeConfigFactory::forModelClass($segmentClass);

                                        if (! $config->enabled) {
                                            return $rule;
                                        }

                                        $owner = OwnerUiScope::resolveOwner($segmentClass);

                                        if ($owner !== null) {
                                            return $rule
                                                ->where($config->ownerTypeColumn, $owner->getMorphClass())
                                                ->where($config->ownerIdColumn, $owner->getKey());
                                        }

                                        return $rule
                                            ->whereNull($config->ownerTypeColumn)
                                            ->whereNull($config->ownerIdColumn);
                                    }),

                                Select::make('type')
                                    ->label('Type')
                                    ->options(
                                        collect(SegmentType::cases())
                                            ->mapWithKeys(fn ($type) => [$type->value => $type->label()])
                                    )
                                    ->required()
                                    ->default('custom'),

                                Textarea::make('description')
                                    ->label('Description')
                                    ->rows(3)
                                    ->columnSpanFull(),
                            ])
                            ->columns(2),

                        Section::make('Assignment Rules')
                            ->schema([
                                Toggle::make('is_automatic')
                                    ->label('Automatic Assignment')
                                    ->helperText('Automatically assign customers based on conditions')
                                    ->live(),

                                Repeater::make('conditions')
                                    ->label('Conditions')
                                    ->schema([
                                        Select::make('field')
                                            ->label('Field')
                                            ->options([
                                                'accepts_marketing' => 'Accepts Marketing',
                                                'status' => 'Customer Status',
                                                'created_days_ago' => 'Customer for X Days',
                                            ])
                                            ->required()
                                            ->live(),

                                        TextInput::make('value_numeric')
                                            ->label('Value')
                                            ->required()
                                            ->numeric()
                                            ->visible(fn (Get $get) => in_array($get('field'), ['created_days_ago'])),

                                        Toggle::make('value_boolean')
                                            ->label('Value')
                                            ->visible(fn (Get $get) => in_array($get('field'), ['accepts_marketing'])),

                                        Select::make('value_status')
                                            ->label('Status')
                                            ->options(
                                                collect(CustomerStatus::cases())
                                                    ->mapWithKeys(fn ($status) => [$status->value => $status->label()])
                                            )
                                            ->visible(fn (Get $get) => $get('field') === 'status'),
                                    ])
                                    ->columns(2)
                                    ->addActionLabel('Add Condition')
                                    ->visible(fn (Get $get) => $get('is_automatic') === true),
                            ]),
                    ])
                    ->columnSpan(['lg' => 2]),

                Group::make()
                    ->schema([
                        Section::make('Settings')
                            ->schema([
                                DateTimePicker::make('deactivated_at')
                                    ->label('Deactivated At')
                                    ->helperText('Set a date to deactivate. Leave empty for active.'),

                                TextInput::make('priority')
                                    ->label('Priority')
                                    ->numeric()
                                    ->default(0)
                                    ->helperText('Higher = more important for pricing'),
                            ]),

                        Section::make('Manual Assignment')
                            ->schema([
                                Select::make('customers')
                                    ->label('Customers')
                                    ->relationship(
                                        name: 'customers',
                                        titleAttribute: 'full_name',
                                        modifyQueryUsing: fn (Builder $query): Builder => OwnerUiScope::apply($query, includeGlobal: false),
                                    )
                                    ->multiple()
                                    ->searchable()
                                    ->helperText('For manual segments only')
                                    ->saveRelationshipsUsing(function (Model $record, ?array $state): void {
                                        static::syncManualCustomers($record, $state);
                                    }),
                            ])
                            ->visible(fn (Get $get) => ! $get('is_automatic')),
                    ])
                    ->columnSpan(['lg' => 1]),
            ])
            ->columns(3);
    }

    /**
     * @param  array<int, mixed>|null  $state
     */
    public static function syncManualCustomers(Model $record, ?array $state): void
    {
        static::ensureRecordOwnerScope($record);

        $ids = [];
        foreach ($state ?? [] as $id) {
            abort_unless(is_string($id) && $id !== '', 403);
            $ids[] = $id;
        }

        try {
            app(SegmentationApi::class)->syncManualMembershipsForSegment((string) $record->getKey(), array_values(array_unique($ids)));
        } catch (AuthorizationException) {
            abort(403);
        }
    }

    protected static function ensureRecordOwnerScope(Model $record): ?Model
    {
        $config = OwnerScopeConfigFactory::forModelClass($record::class);
        $owner = OwnerUiScope::resolveOwner($record::class);

        if (! $config->enabled) {
            return $owner;
        }

        if ($owner === null) {
            abort_unless($record->getAttribute($config->ownerTypeColumn) === null && $record->getAttribute($config->ownerIdColumn) === null, 403);

            return null;
        }

        abort_unless(
            $record->getAttribute($config->ownerTypeColumn) === $owner->getMorphClass()
            && (string) $record->getAttribute($config->ownerIdColumn) === (string) $owner->getKey(),
            403
        );

        return $owner;
    }
}
