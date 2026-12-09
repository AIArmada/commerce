<?php

declare(strict_types=1);

namespace AIArmada\FilamentShipping\Pages;

use AIArmada\FilamentShipping\Resources\ShipmentResource;
use AIArmada\FilamentShipping\Support\OwnerScopedQuery;
use AIArmada\Shipping\Features\Shipments\Api\MarkShipmentPickedUp;
use AIArmada\Shipping\Features\Shipments\Api\ShipmentsApi;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class ManifestPage extends Page implements HasTable
{
    public static function canAccess(): bool
    {
        return ShipmentResource::canViewAny();
    }

    use InteractsWithForms;
    use InteractsWithTable;

    public ?string $selectedCarrier = null;

    public ?string $manifestDate = null;

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedDocumentText;

    /** @var view-string */
    protected string $view = 'filament-shipping::pages.manifest';

    protected static ?string $slug = 'shipping-manifests';

    public static function getNavigationLabel(): string
    {
        return 'Manifests';
    }

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-shipping.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return (int) config('filament-shipping.pages.navigation_sort.manifest');
    }

    public function getTitle(): string
    {
        return 'Shipping Manifests';
    }

    public function mount(): void
    {
        $this->manifestDate = CarbonImmutable::today()->toDateString();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Grid::make()
                    ->schema([
                        Forms\Components\Select::make('selectedCarrier')
                            ->label('Carrier')
                            ->options(fn () => $this->getCarrierOptions())
                            ->placeholder('All Carriers')
                            ->live(),

                        Forms\Components\DatePicker::make('manifestDate')
                            ->label('Manifest Date')
                            ->default(today())
                            ->required()
                            ->live(),
                    ])
                    ->columns(2),
            ]);
    }

    public function table(Table $table): Table
    {
        $weightUnit = (string) config('shipping.defaults.weight_unit', 'g');

        return $table
            ->query($this->getTableQuery())
            ->columns([
                Tables\Columns\TextColumn::make('reference')
                    ->searchable()
                    ->sortable(),

                Tables\Columns\TextColumn::make('tracking_number')
                    ->searchable()
                    ->copyable(),

                Tables\Columns\TextColumn::make('carrier_code')
                    ->label('Carrier')
                    ->badge(),

                Tables\Columns\TextColumn::make('destination_address')
                    ->label('Destination')
                    ->formatStateUsing(fn ($state) => is_array($state)
                        ? ($state['city'] ?? '') . ', ' . ($state['state'] ?? '')
                        : '-'),

                Tables\Columns\TextColumn::make('total_weight')
                    ->label('Weight')
                    ->formatStateUsing(fn ($state) => $state === null
                        ? '-'
                        : ($weightUnit === 'kg'
                            ? number_format($state / 1000, 2) . ' kg'
                            : number_format($state) . ' g')),

                Tables\Columns\IconColumn::make('picked_up')
                    ->label('Picked Up')
                    ->getStateUsing(fn (Model $record): bool => is_array($record->getAttribute('metadata')) && ! empty($record->getAttribute('metadata')['picked_up']))
                    ->boolean(),

                Tables\Columns\TextColumn::make('shipped_at')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
            ])
            ->actions([
                Action::make('mark_picked_up')
                    ->icon('heroicon-o-check')
                    ->color('success')
                    ->visible(fn (Model $record): bool => ! (is_array($record->getAttribute('metadata')) && ! empty($record->getAttribute('metadata')['picked_up'])))
                    ->authorize(fn (Model $record): bool => auth()->user()?->can('update', $record) ?? false)
                    ->action(function (Model $record): void {
                        if (! app(MarkShipmentPickedUp::class)->execute((string) $record->getKey())) {
                            return;
                        }

                        Notification::make()
                            ->title('Marked as Picked Up')
                            ->success()
                            ->send();
                    }),
            ])
            ->bulkActions([
                BulkAction::make('bulk_mark_picked_up')
                    ->label('Mark Picked Up')
                    ->icon('heroicon-o-check')
                    ->color('success')
                    ->requiresConfirmation()
                    ->deselectRecordsAfterCompletion()
                    ->authorize(fn (): bool => auth()->user()?->can('shipping.shipments.update') ?? false)
                    ->action(function ($records): void {
                        $user = auth()->user();

                        if ($user === null) {
                            return;
                        }

                        $updated = 0;

                        foreach ($records as $record) {
                            if (! $record instanceof Model) {
                                continue;
                            }

                            if (! $user->can('update', $record)) {
                                continue;
                            }

                            if (app(MarkShipmentPickedUp::class)->execute((string) $record->getKey())) {
                                $updated++;
                            }
                        }

                        Notification::make()
                            ->title('Shipments Marked as Picked Up')
                            ->body($updated . ' shipment(s) updated.')
                            ->success()
                            ->send();
                    }),
            ])
            ->defaultSort('shipped_at', 'desc');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('mark_all_picked_up')
                ->label('Mark All Picked Up')
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->requiresConfirmation()
                ->authorize(fn (): bool => auth()->user()?->can('shipping.shipments.update') ?? false)
                ->action(function (): void {
                    $updated = $this->markFilteredShipmentsPickedUp();

                    Notification::make()
                        ->title('All Shipments Marked as Picked Up')
                        ->body($updated . ' shipment(s) updated.')
                        ->success()
                        ->send();
                }),
        ];
    }

    protected function markFilteredShipmentsPickedUp(): int
    {
        $user = auth()->user();

        if ($user === null) {
            return 0;
        }

        $updated = 0;

        $this->getTableQuery()->chunkById(200, function ($shipments) use ($user, &$updated): void {
            foreach ($shipments as $shipment) {
                if (! $shipment instanceof Model) {
                    continue;
                }

                $metadata = $shipment->getAttribute('metadata');

                if ((is_array($metadata) && ! empty($metadata['picked_up'])) || ! $user->can('update', $shipment)) {
                    continue;
                }

                if (app(MarkShipmentPickedUp::class)->execute((string) $shipment->getKey())) {
                    $updated++;
                }
            }
        });

        return $updated;
    }

    /**
     * @return Builder<Model>
     */
    protected function getTableQuery(): Builder
    {
        $model = ShipmentResource::getModel();
        $query = OwnerScopedQuery::apply($model::query());

        $query->where('status', app(ShipmentsApi::class)->shippedStatusValue());

        if ($this->manifestDate !== null) {
            $query->whereDate('shipped_at', $this->manifestDate);
        }

        if ($this->selectedCarrier !== null) {
            $query->where('carrier_code', $this->selectedCarrier);
        }

        return $query;
    }

    /**
     * @return array<string, string>
     */
    protected function getCarrierOptions(): array
    {
        return app(ShipmentsApi::class)->carrierOptions();
    }
}
