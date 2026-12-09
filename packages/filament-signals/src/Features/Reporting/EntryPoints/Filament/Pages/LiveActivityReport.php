<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages;

use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\Signals\Features\Ingestion\Api\LiveActivityReportRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

final class LiveActivityReport extends ReportPage implements HasTable
{
    use InteractsWithTable;

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedBolt;

    protected static ?string $navigationLabel = 'Live Activity';

    protected static ?string $title = 'Live Activity';

    protected static ?string $slug = 'signals/live-activity';

    protected string $view = 'filament-signals::pages.live-activity-report';

    protected function savedReportType(): string
    {
        return 'live_activity';
    }

    public static function getNavigationSort(): int
    {
        return (int) config('filament-signals.resources.navigation_sort.live_activity', 21);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return (bool) config('filament-signals.features.live_activity', true)
            && static::canAccess();
    }

    /**
     * @return array{events:int,page_views:int,conversions:int,revenue_minor?:int,currency?:string,revenue?:array<string, int>}
     */
    public function getSummary(): array
    {
        return app(LiveActivityReportRead::class)->summary(
            $this->trackedPropertyId !== '' ? $this->trackedPropertyId : null,
            $this->dateFrom,
            $this->dateTo,
            $this->signalSegmentId !== '' ? $this->signalSegmentId : null,
        );
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(SignalEvent::liveActivityRows(
                $this->trackedPropertyId !== '' ? $this->trackedPropertyId : null,
                $this->dateFrom,
                $this->dateTo,
                $this->signalSegmentId !== '' ? $this->signalSegmentId : null,
            ))
            ->paginated([25, 50, 100])
            ->columns([
                TextColumn::make('occurred_at')
                    ->label('When')
                    ->formatStateUsing(fn (mixed $state): ?string => $this->formatAggregateTimestamp($state))
                    ->sortable(),
                TextColumn::make('trackedProperty.name')
                    ->label('Property')
                    ->toggleable(),
                TextColumn::make('event_name')
                    ->badge()
                    ->searchable(),
                TextColumn::make('event_category')
                    ->badge()
                    ->toggleable(),
                TextColumn::make('path')
                    ->label('Path')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('identity.external_id')
                    ->label('Identity')
                    ->visible(fn (): bool => FilamentPermission::hasAbility('signal-subject.view'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('identity.auth_user_id')
                    ->label('User ID')
                    ->visible(fn (): bool => FilamentPermission::hasAbility('signal-subject.view'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('identity.auth_user_type')
                    ->label('User Type')
                    ->visible(fn (): bool => FilamentPermission::hasAbility('signal-subject.view'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('session.session_identifier')
                    ->label('Session')
                    ->visible(fn (): bool => FilamentPermission::hasAbility('signal-subject.view'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('revenue_minor')
                    ->label($this->monetaryValueLabel())
                    ->formatStateUsing(fn (mixed $state, SignalEvent $record): string => $this->formatMoney((int) $state, $record->currency))
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->visible(fn (): bool => (bool) config('signals.features.monetary.enabled', true)),
                TextColumn::make('session.device_type')
                    ->label('Device')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => ucfirst((string) ($state ?? '')))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('session.browser')
                    ->label('Browser')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('session.browser_version')
                    ->label('Browser Version')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('session.os')
                    ->label('OS')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('session.os_version')
                    ->label('OS Version')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('session.device_brand')
                    ->label('Brand')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('session.device_model')
                    ->label('Model')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('session.ip_address')
                    ->label('IP Address')
                    ->visible(fn (): bool => (bool) config('signals.features.ip_tracking.enabled', true) && FilamentPermission::hasAbility('signal-subject.view'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('session.country_code')
                    ->label('Country')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('session.country_source')
                    ->label('Country Source')
                    ->badge()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('session.resolved_city')
                    ->label('City')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('session.resolved_state')
                    ->label('State')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('session.resolved_country_name')
                    ->label('Country Name')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('session.reverse_geocode_provider')
                    ->label('Geocode Provider')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->emptyStateHeading('No live activity recorded yet')
            ->emptyStateDescription('Recent events will appear here as soon as Signals starts capturing traffic and outcomes.');
    }
}
