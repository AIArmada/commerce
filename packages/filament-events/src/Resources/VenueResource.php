<?php

declare(strict_types=1);

namespace AIArmada\FilamentEvents\Resources;

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Events\Features\Venues\Models\Venue;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\FilamentEvents\Actions\Exporter\Jobs\OwnerAwarePrepareCsvExport;
use AIArmada\FilamentEvents\Actions\Exporter\VenueExporter;
use AIArmada\FilamentEvents\Actions\Importer\Jobs\OwnerAwareImportCsv;
use AIArmada\FilamentEvents\Actions\Importer\VenueImporter;
use AIArmada\FilamentEvents\Support\OwnerContextOptions;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\ExportAction;
use Filament\Actions\ImportAction;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class VenueResource extends Resource
{
    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-map-pin';

    protected static ?string $recordTitleAttribute = 'name';

    /**
     * @return class-string<Venue>
     */
    public static function getModel(): string
    {
        /** @var class-string<Venue> $model */
        $model = ModelResolver::venueClass();

        return $model;
    }

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-events.resources.navigation_group.venue')
            ?? config('filament-events.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        $sort = config('filament-events.resources.navigation_sort.venue');

        return is_numeric($sort) ? (int) $sort : null;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with('addresses'))
            ->columns(static::getTableColumns())
            ->filters(static::getTableFilters())
            ->headerActions(static::getTableHeaderActions())
            ->recordActions(static::getTableRecordActions());
    }

    /**
     * @return array<int, Tables\Columns\Column>
     */
    protected static function getTableColumns(): array
    {
        return [
            Tables\Columns\TextColumn::make('name')
                ->searchable(),
            Tables\Columns\TextColumn::make('venue_type')
                ->badge(),
            Tables\Columns\TextColumn::make('city')
                ->state(static fn (Venue $record): ?string => static::address($record)?->city),
            Tables\Columns\TextColumn::make('state')
                ->state(static fn (Venue $record): ?string => static::address($record)?->state),
            Tables\Columns\TextColumn::make('country_code')
                ->label('Country')
                ->state(static fn (Venue $record): ?string => static::address($record)?->country_code),
            Tables\Columns\TextColumn::make('status')
                ->badge()
                ->color(fn (mixed $state): string => match ((string) $state) {
                    'active' => 'success',
                    'inactive' => 'gray',
                    'closed' => 'danger',
                    default => 'gray',
                }),
            Tables\Columns\TextColumn::make('created_at')
                ->dateTime(),
        ];
    }

    /**
     * @return array<int, Tables\Filters\BaseFilter>
     */
    protected static function getTableFilters(): array
    {
        return [
            Tables\Filters\SelectFilter::make('venue_type')
                ->options([
                    'physical' => 'Physical',
                    'online' => 'Online',
                    'virtual' => 'Virtual',
                ]),
            Tables\Filters\SelectFilter::make('status')
                ->options([
                    'active' => 'Active',
                    'inactive' => 'Inactive',
                    'closed' => 'Closed',
                ]),
        ];
    }

    /**
     * @return array<int, Action>
     */
    protected static function getTableHeaderActions(): array
    {
        return [
            ImportAction::make()
                ->importer(VenueImporter::class)
                ->label('Import Venues')
                ->job(OwnerAwareImportCsv::class)
                ->options(fn (): array => OwnerContextOptions::explicitGlobal())
                ->visible(fn (): bool => static::canCreate())
                ->authorize(fn (): bool => static::canCreate()),
            ExportAction::make()
                ->exporter(VenueExporter::class)
                ->label('Export Venues')
                ->job(OwnerAwarePrepareCsvExport::class)
                ->options(fn (): array => OwnerContextOptions::explicitGlobal())
                ->visible(fn (): bool => static::canViewAny())
                ->authorize(fn (): bool => static::canViewAny()),
        ];
    }

    /**
     * @return array<int, Action | ActionGroup>
     */
    protected static function getTableRecordActions(): array
    {
        return [
            ViewAction::make(),
        ];
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Section::make('Identity')
                    ->schema([
                        TextEntry::make('name'),
                        TextEntry::make('slug'),
                        TextEntry::make('venue_type')->badge(),
                        TextEntry::make('status')->badge(),
                        TextEntry::make('visibility')->badge(),
                    ])->columns(2),
                Section::make('Address')
                    ->schema([
                        TextEntry::make('line1')
                            ->state(static fn (Venue $record): ?string => static::address($record)?->line1),
                        TextEntry::make('line2')
                            ->state(static fn (Venue $record): ?string => static::address($record)?->line2),
                        TextEntry::make('city')
                            ->state(static fn (Venue $record): ?string => static::address($record)?->city),
                        TextEntry::make('state')
                            ->state(static fn (Venue $record): ?string => static::address($record)?->state),
                        TextEntry::make('postcode')
                            ->state(static fn (Venue $record): ?string => static::address($record)?->postcode),
                        TextEntry::make('country_code')
                            ->label('Country')
                            ->state(static fn (Venue $record): ?string => static::address($record)?->country_code),
                    ])->columns(2),
                Section::make('Coordinates / Maps')
                    ->schema([
                        TextEntry::make('latitude')
                            ->state(static fn (Venue $record): ?float => static::address($record)?->latitude),
                        TextEntry::make('longitude')
                            ->state(static fn (Venue $record): ?float => static::address($record)?->longitude),
                        TextEntry::make('google_place_id')
                            ->label('Google Place ID')
                            ->state(static fn (Venue $record): ?string => static::address($record)?->google_place_id),
                        TextEntry::make('google_feature_id')
                            ->label('Google Feature ID')
                            ->state(static fn (Venue $record): ?string => static::address($record)?->google_feature_id),
                        TextEntry::make('google_cid')
                            ->label('Google CID')
                            ->state(static fn (Venue $record): ?string => static::address($record)?->google_cid),
                        TextEntry::make('google_entity_id')
                            ->label('Google Entity ID')
                            ->state(static fn (Venue $record): ?string => static::address($record)?->google_entity_id),
                        TextEntry::make('google_maps_url')
                            ->state(static fn (Venue $record): ?string => static::address($record)?->google_maps_url),
                    ])->columns(2),
                Section::make('Contact')
                    ->schema([
                        TextEntry::make('phone'),
                        TextEntry::make('email'),
                        TextEntry::make('website_url'),
                        TextEntry::make('directions')
                            ->state(static fn (Venue $record): ?string => static::directions($record)),
                    ])->columns(2),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => VenueResource\Pages\ListVenues::route('/'),
            'view' => VenueResource\Pages\ViewVenue::route('/{record}'),
        ];
    }

    /**
     * @return array<int, class-string<RelationManager>>
     */
    public static function getRelations(): array
    {
        $configuredRelations = config('filament-events.resources.venue_relation_managers', []);

        if (! is_array($configuredRelations)) {
            return [];
        }

        $relations = [];

        foreach ($configuredRelations as $relationClass) {
            if (is_string($relationClass) && is_a($relationClass, RelationManager::class, true)) {
                $relations[] = $relationClass;
            }
        }

        return array_values(array_unique($relations));
    }

    protected static function address(Venue $venue): ?Address
    {
        return $venue->primaryAddress();
    }

    protected static function directions(Venue $venue): ?string
    {
        $directions = static::address($venue)?->metadata['directions'] ?? null;

        return is_string($directions) ? $directions : null;
    }
}
