<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Resources\SavedSignalReportResource\Schemas;

use AIArmada\CommerceSupport\Support\OwnerUniqueRule;
use AIArmada\FilamentSignals\Features\Reporting\Support\ExplorerFields;
use AIArmada\FilamentSignals\Features\Reporting\Support\SignalsReportStateSanitizer;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use AIArmada\Signals\Features\Reporting\Models\SignalGoal;
use AIArmada\Signals\Features\Reporting\Models\SignalSegment;
use AIArmada\Signals\Support\SavedSignalReportDefinition;
use AIArmada\Signals\Support\SignalRouteCatalog;
use Filament\Forms;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Unique;

final class SavedSignalReportForm
{
    public static function settingsErrorKey(mixed $reportType): string
    {
        return match ($reportType) {
            'conversion_funnel' => 'settings.funnel_steps',
            'acquisition' => 'settings.attribution_model',
            'journey', 'content_performance' => 'settings.breakdown_dimension',
            'retention' => 'settings.retention_mode',
            'event_explorer' => 'settings.metric',
            default => 'settings',
        };
    }

    public static function configure(Schema $schema): Schema
    {
        return $schema->schema([
            Section::make('Saved Report')
                ->schema([
                    Forms\Components\TextInput::make('name')
                        ->required()
                        ->maxLength(255)
                        ->live(onBlur: true)
                        ->afterStateUpdated(function (Set $set, ?string $state, mixed $record = null): void {
                            if ($record instanceof Model) {
                                return;
                            }

                            $set('slug', $state ? Str::slug($state) : '');
                        }),

                    Forms\Components\TextInput::make('slug')
                        ->required()
                        ->maxLength(255)
                        ->alphaDash()
                        ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule): Unique => OwnerUniqueRule::scopeToOwner($rule, SavedSignalReport::class)),

                    Forms\Components\Select::make('report_type')
                        ->options(SavedSignalReportDefinition::reportTypeOptions())
                        ->default(function (): ?string {
                            $type = request()->query('type');

                            return is_string($type) && isset(SavedSignalReportDefinition::reportTypeOptions()[$type]) ? $type : null;
                        })
                        ->live()
                        ->required()
                        ->afterStateUpdated(function (Set $set, ?string $state): void {
                            // Switching report type must not carry another type's
                            // settings into validation or model normalization.
                            $set('settings', match ($state) {
                                'conversion_funnel' => [
                                    'funnel_breakdown' => 'none',
                                    'funnel_order' => 'ordered',
                                    'funnel_actor' => 'visitor',
                                ],
                                'acquisition' => [
                                    'attribution_model' => SavedSignalReportDefinition::ATTRIBUTION_MODEL_EVENT,
                                    'lookback_days' => 30,
                                    'conversion_event_name' => SavedSignalReportDefinition::conversionEventName(null),
                                ],
                                'journey' => ['breakdown_dimension' => 'path_pair'],
                                'content_performance' => ['breakdown_dimension' => 'path'],
                                'retention' => ['retention_mode' => 'rolling'],
                                'event_explorer' => [
                                    'metric' => 'count',
                                    'dimensions' => ['event_name'],
                                    'percentile' => 95,
                                    'limit' => 100,
                                ],
                                default => [],
                            });
                        }),

                    Forms\Components\Select::make('tracked_property_id')
                        ->default(function (): ?string {
                            $value = request()->query('property');

                            return is_string($value) ? (app(SignalsReportStateSanitizer::class)->sanitizeTrackedPropertyId($value) ?: null) : null;
                        })
                        ->label('Tracked Property')
                        ->getSearchResultsUsing(fn (string $search): array => app(TelemetryRead::class)->searchPropertyOptions($search))
                        ->getOptionLabelUsing(fn (mixed $value): ?string => is_scalar($value) ? app(TelemetryRead::class)->propertyLabel((string) $value) : null)
                        ->live()
                        ->searchable(),

                    Forms\Components\Select::make('signal_segment_id')
                        ->default(function (): ?string {
                            $value = request()->query('segment');

                            return is_string($value) ? (app(SignalsReportStateSanitizer::class)->sanitizeSignalSegmentId($value) ?: null) : null;
                        })
                        ->label('Segment')
                        ->relationship(
                            name: 'segment',
                            titleAttribute: 'name',
                            modifyQueryUsing: fn (Builder $query): Builder => $query->whereIn(
                                'id',
                                SignalSegment::query()->forOwner()->select('id')
                            ),
                        )
                        ->searchable()
                        ->preload(),

                    Forms\Components\Toggle::make('is_shared')
                        ->default(false),

                    Forms\Components\Toggle::make('is_active')
                        ->default(true),

                    Forms\Components\Textarea::make('description')
                        ->rows(3)
                        ->columnSpanFull(),

                    Forms\Components\Repeater::make('filters')
                        ->defaultItems(0)
                        ->schema([
                            Forms\Components\Select::make('key')
                                ->options(SavedSignalReportDefinition::filterFieldOptions())
                                ->required()
                                ->distinct(),
                            Forms\Components\TextInput::make('value')
                                ->required()
                                ->maxLength(255)
                                ->placeholder('YYYY-MM-DD'),
                        ])
                        ->columns(2)
                        ->columnSpanFull()
                        ->addActionLabel('Add Filter')
                        ->helperText('Leave dates empty for a rolling report. Add dates only to keep a fixed period.'),

                    Section::make('Event Explorer Settings')
                        ->schema(ExplorerFields::schema('settings.'))
                        ->visible(fn (Get $get): bool => $get('report_type') === 'event_explorer')
                        ->columnSpanFull(),

                    Section::make('Funnel Settings')
                        ->description('Build the journey step by step using an existing goal, a page route, a simple event name, or a detailed event rule.')
                        ->schema([
                            Forms\Components\Select::make('settings.funnel_breakdown')
                                ->label('Breakdown')
                                ->options(SavedSignalReportDefinition::funnelBreakdownOptions())
                                ->default('none')
                                ->required(),
                            Forms\Components\Select::make('settings.funnel_order')
                                ->label('Step ordering')
                                ->options(['ordered' => 'Ordered', 'unordered' => 'Any order'])
                                ->default('ordered')
                                ->live()
                                ->required(),
                            Forms\Components\Select::make('settings.funnel_actor')
                                ->label('Count each')
                                ->options(['visitor' => 'Visitor', 'identity' => 'Identified visitor', 'session' => 'Session'])
                                ->default('visitor')
                                ->required(),
                            Forms\Components\TextInput::make('settings.conversion_window_minutes')
                                ->label('Overall conversion window (minutes)')
                                ->integer()
                                ->minValue(1),
                            Forms\Components\Repeater::make('settings.funnel_steps')
                                ->label('Funnel steps')
                                ->defaultItems(0)
                                ->collapsible()
                                ->itemLabel(fn (array $state): string => filled($state['label'] ?? null) ? $state['label'] : 'New step')
                                ->reorderableWithButtons()
                                ->schema([
                                    Forms\Components\TextInput::make('label')
                                        ->label('Step name')
                                        ->live(onBlur: true)
                                        ->required()
                                        ->maxLength(100)
                                        ->placeholder('Example: Viewed the event page')
                                        ->helperText('This is the name people will see in the funnel report.'),
                                    Forms\Components\Toggle::make('optional')
                                        ->label('Optional step')
                                        ->helperText('Only intermediate steps may be optional.'),
                                    Forms\Components\Select::make('step_type')
                                        ->label('How this step should be matched')
                                        ->options([
                                            'event' => 'A single event name',
                                            'goal' => 'An existing goal',
                                            'route' => 'A page or route',
                                            'conditions' => 'An event with extra rules',
                                        ])
                                        ->default('event')
                                        ->live()
                                        ->helperText('Choose the simplest option that matches what you want this step to count.')
                                        ->afterStateHydrated(function (Set $set, Get $get, mixed $state): void {
                                            if (is_string($state) && $state !== '') {
                                                return;
                                            }

                                            if (filled($get('goal_slug'))) {
                                                $set('step_type', 'goal');

                                                return;
                                            }

                                            if (filled($get('route_name'))) {
                                                $set('step_type', 'route');

                                                return;
                                            }

                                            if (filled($get('conditions'))) {
                                                $set('step_type', 'conditions');

                                                return;
                                            }

                                            $set('step_type', 'event');
                                        }),
                                    Forms\Components\Select::make('goal_slug')
                                        ->label('Goal to count')
                                        ->options(function (Get $get): array {
                                            $options = self::availableGoalOptions($get('../../../tracked_property_id'));
                                            $current = $get('goal_slug');

                                            if (is_string($current) && $current !== '' && ! array_key_exists($current, $options)) {
                                                $options[$current] = 'Unavailable goal (' . $current . ')';
                                            }

                                            return $options;
                                        })
                                        ->searchable()
                                        ->preload()
                                        ->helperText(function (Get $get): string {
                                            $trackedPropertyId = $get('../../../tracked_property_id');
                                            $current = $get('goal_slug');

                                            if (is_string($current) && $current !== '' && ! array_key_exists($current, self::availableGoalOptions($trackedPropertyId))) {
                                                return 'The previously selected goal is no longer available. Choose another goal or change how this step is matched before saving.';
                                            }

                                            return filled($trackedPropertyId)
                                                ? 'Shows active goals for the selected tracked property, plus shared goals.'
                                                : 'Choose a tracked property first if you want a shorter list. Without one, all active goals are shown.';
                                        })
                                        ->required(fn (Get $get): bool => $get('step_type') === 'goal')
                                        ->visible(fn (Get $get): bool => $get('step_type') === 'goal'),
                                    Forms\Components\Select::make('route_name')
                                        ->label('Page or route')
                                        ->options(fn (): array => app(SignalRouteCatalog::class)->options())
                                        ->searchable()
                                        ->preload()
                                        ->helperText('Choose a page from your site. Dynamic routes are matched by their path prefix automatically.')
                                        ->required(fn (Get $get): bool => $get('step_type') === 'route')
                                        ->visible(fn (Get $get): bool => $get('step_type') === 'route'),
                                    Forms\Components\TextInput::make('event_name')
                                        ->label('Event name')
                                        ->helperText('Use this for event-based steps. Leave it empty when you are using a goal or a page route.')
                                        ->maxLength(255)
                                        ->placeholder('Example: page_view or affiliate.conversion.recorded')
                                        ->required(fn (Get $get): bool => in_array($get('step_type'), ['event', 'conditions'], true))
                                        ->visible(fn (Get $get): bool => in_array($get('step_type'), ['event', 'conditions'], true)),
                                    Forms\Components\TextInput::make('event_category')
                                        ->label('Event category (optional)')
                                        ->maxLength(100)
                                        ->placeholder('Example: conversion')
                                        ->helperText('Optional. Use this only when the event name on its own is not specific enough.')
                                        ->visible(fn (Get $get): bool => in_array($get('step_type'), ['event', 'conditions'], true)),
                                    Forms\Components\Select::make('condition_match_type')
                                        ->label('How extra rules should match')
                                        ->options([
                                            'all' => 'All rules must match',
                                            'any' => 'Any rule can match',
                                        ])
                                        ->default('all')
                                        ->helperText('Use all rules for a strict step. Use any rule if one matching condition is enough.')
                                        ->visible(fn (Get $get): bool => $get('step_type') === 'conditions'),
                                    Forms\Components\Repeater::make('conditions')
                                        ->label('Extra rules')
                                        ->helperText('Add the extra checks that define this step more precisely.')
                                        ->schema([
                                            Forms\Components\TextInput::make('field')
                                                ->label('Field to check')
                                                ->required()
                                                ->maxLength(255)
                                                ->placeholder('Example: path or properties.checkout.gateway')
                                                ->helperText('You can use built-in fields like path, url, source, event_name, or your own properties.* values.'),
                                            Forms\Components\Select::make('operator')
                                                ->label('Compare using')
                                                ->options([
                                                    'equals' => 'Equals',
                                                    'not_equals' => 'Not Equals',
                                                    'contains' => 'Contains',
                                                    'starts_with' => 'Starts With',
                                                    'ends_with' => 'Ends With',
                                                    'greater_than' => 'Greater Than',
                                                    'greater_than_or_equal' => 'Greater Than or Equal',
                                                    'less_than' => 'Less Than',
                                                    'less_than_or_equal' => 'Less Than or Equal',
                                                    'in' => 'In List',
                                                ])
                                                ->helperText('Use In List for comma-separated values like whatsapp,telegram,email.')
                                                ->required(),
                                            Forms\Components\TextInput::make('value')
                                                ->label('Value to match')
                                                ->required()
                                                ->maxLength(255)
                                                ->placeholder('Example: /majlis or telegram'),
                                        ])
                                        ->columns(3)
                                        ->addActionLabel('Add rule')
                                        ->columnSpanFull()
                                        ->visible(fn (Get $get): bool => $get('step_type') === 'conditions'),
                                ])
                                ->columns(3)
                                ->columnSpanFull()
                                ->addActionLabel('Add step')
                                ->helperText('Each step is one milestone in the journey you want to measure. Leave this empty to use the starter funnel template.'),
                            Forms\Components\TextInput::make('settings.step_window_minutes')
                                ->integer()
                                ->minValue(1)
                                ->visible(fn (Get $get): bool => $get('settings.funnel_order') !== 'unordered')
                                ->dehydrated(fn (Get $get): bool => $get('settings.funnel_order') !== 'unordered')
                                ->helperText('Maximum time allowed between matched steps.'),
                        ])
                        ->visible(fn (Get $get): bool => $get('report_type') === 'conversion_funnel')
                        ->columnSpanFull(),

                    Section::make('Acquisition Settings')
                        ->schema([
                            Forms\Components\Select::make('settings.attribution_model')
                                ->options(SavedSignalReportDefinition::attributionModelOptions())
                                ->default(SavedSignalReportDefinition::ATTRIBUTION_MODEL_EVENT)
                                ->required(),
                            Forms\Components\TextInput::make('settings.lookback_days')
                                ->label('Attribution lookback (days)')
                                ->integer()->minValue(1)->maxValue(90)->default(30)->required(),
                            Forms\Components\TextInput::make('settings.conversion_event_name')
                                ->default(SavedSignalReportDefinition::conversionEventName(null))
                                ->required()
                                ->helperText('Defaults to the configured primary outcome event.')
                                ->maxLength(255),
                        ])
                        ->visible(fn (Get $get): bool => $get('report_type') === 'acquisition')
                        ->columns(2)
                        ->columnSpanFull(),

                    Section::make('Breakdown Settings')
                        ->schema([
                            Forms\Components\Select::make('settings.breakdown_dimension')
                                ->label('Breakdown Dimension')
                                ->options(fn (Get $get): array => $get('report_type') === 'journey'
                                    ? SavedSignalReportDefinition::journeyBreakdownDimensionOptions()
                                    : SavedSignalReportDefinition::contentBreakdownDimensionOptions())
                                ->default(fn (Get $get): string => $get('report_type') === 'journey' ? 'path_pair' : 'path')
                                ->required(),
                        ])
                        ->visible(fn (Get $get): bool => in_array($get('report_type'), ['journey', 'content_performance'], true))
                        ->columnSpanFull(),

                    Section::make('Retention Settings')
                        ->schema([
                            Forms\Components\Select::make('settings.retention_mode')
                                ->label('Retention Method')
                                ->options(SavedSignalReportDefinition::retentionModeOptions())
                                ->default('rolling')
                                ->live()
                                ->required(),
                            Forms\Components\TextInput::make('settings.retention_interval_days')
                                ->label('Interval Length (Days)')
                                ->numeric()
                                ->minValue(1)
                                ->maxValue(365)
                                ->default(7)
                                ->visible(fn (Get $get): bool => $get('settings.retention_mode') === 'interval')
                                ->required(),
                            Forms\Components\TextInput::make('settings.return_event_name')
                                ->label('Return Event (Optional)')
                                ->maxLength(255)
                                ->helperText('Leave empty to measure any recorded return activity.'),
                            Forms\Components\Repeater::make('settings.retention_windows')
                                ->schema([
                                    Forms\Components\TextInput::make('days')
                                        ->label('Days')
                                        ->numeric()
                                        ->minValue(1)
                                        ->maxValue(3650)
                                        ->required(),
                                ])
                                ->columnSpanFull()
                                ->default([
                                    ['days' => 7],
                                    ['days' => 30],
                                ])
                                ->addActionLabel('Add Retention Window')
                                ->helperText('Leave empty to use the default 7-day and 30-day retention windows.'),
                        ])
                        ->visible(fn (Get $get): bool => $get('report_type') === 'retention')
                        ->columnSpanFull(),
                ])
                ->columns(2),
        ]);
    }

    /** @return array<string, string> */
    private static function availableGoalOptions(mixed $trackedPropertyId): array
    {
        return SignalGoal::query()
            ->forOwner()
            ->where('is_active', true)
            ->when(
                is_string($trackedPropertyId) && Str::isUuid($trackedPropertyId),
                fn (Builder $query): Builder => $query->where(function (Builder $goalQuery) use ($trackedPropertyId): void {
                    $goalQuery->where('tracked_property_id', $trackedPropertyId)
                        ->orWhereNull('tracked_property_id');
                }),
            )
            ->orderBy('name')
            ->pluck('name', 'slug')
            ->all();
    }
}
