<?php

declare(strict_types=1);

namespace AIArmada\FilamentShipping\Widgets;

use AIArmada\FilamentShipping\Resources\ShipmentResource;
use AIArmada\FilamentShipping\Support\OwnerScopedQuery;
use AIArmada\FilamentShipping\Support\StatusValue;
use AIArmada\Shipping\Features\Shipments\Api\ShipmentsApi;
use Filament\Actions\Action;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Database\Eloquent\Model;

class PendingShipmentsWidget extends BaseWidget
{
    public static function canView(): bool
    {
        return ShipmentResource::canViewAny();
    }

    protected int | string | array $columnSpan = 'full';

    protected static ?int $sort = 2;

    public function getHeading(): string
    {
        return 'Pending Shipments';
    }

    public function table(Table $table): Table
    {
        $weightUnit = (string) config('shipping.defaults.weight_unit', 'g');

        $model = ShipmentResource::getModel();
        $query = OwnerScopedQuery::apply($model::query());

        return $table
            ->query(
                $query
                    ->where('status', app(ShipmentsApi::class)->pendingStatusValue())
                    ->latest()
                    ->limit(10)
            )
            ->columns([
                Tables\Columns\TextColumn::make('reference')
                    ->searchable(),

                Tables\Columns\TextColumn::make('carrier_code')
                    ->label('Carrier')
                    ->badge(),

                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->color(fn (mixed $state): string => app(ShipmentsApi::class)->statusColor(StatusValue::from($state))),

                Tables\Columns\TextColumn::make('total_weight')
                    ->label('Weight')
                    ->formatStateUsing(fn ($state) => $state === null
                        ? '-'
                        : ($weightUnit === 'kg'
                            ? number_format($state / 1000, 2) . ' kg'
                            : number_format($state) . ' g')),

                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable(),
            ])
            ->actions([
                Action::make('view')
                    ->url(fn (Model $record): string => ShipmentResource::getUrl('view', ['record' => $record])),
            ])
            ->paginated(false);
    }
}
