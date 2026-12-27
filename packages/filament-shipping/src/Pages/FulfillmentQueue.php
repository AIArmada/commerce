<?php

declare(strict_types=1);

namespace AIArmada\FilamentShipping\Pages;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentOrders\Resources\OrderResource;
use AIArmada\FilamentShipping\Support\OwnerScopedQuery;
use AIArmada\Orders\Contracts\FulfillmentHandler;
use AIArmada\Orders\Contracts\OrderFulfillment;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\States\Processing;
use AIArmada\Orders\Support\PackageUnit;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Component;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Throwable;
use UnitEnum;

/**
 * Fulfillment queue page for processing orders ready to ship.
 *
 * This page displays orders in "Processing" state and allows warehouse
 * staff to create shipments with tracking numbers.
 */
class FulfillmentQueue extends Page implements HasTable
{
    use InteractsWithTable;

    public bool $isTableVisible = true;

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-cube';

    /** @var view-string */
    protected string $view = 'filament-shipping::pages.fulfillment-queue';

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-shipping.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return (int) config('filament-shipping.pages.navigation_sort.fulfillment_queue');
    }

    protected static ?string $title = 'Fulfillment Queue';

    public static function canAccess(): bool
    {
        if (! class_exists(Order::class)) {
            return false;
        }

        $user = Filament::auth()->user();

        return $user !== null && Gate::forUser($user)->allows('viewAny', Order::class);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return class_exists(Order::class) && static::canAccess() && parent::shouldRegisterNavigation();
    }

    public static function getNavigationBadge(): ?string
    {
        if (! class_exists(Order::class)) {
            return null;
        }

        $query = OwnerScopedQuery::apply(Order::query())
            ->whereState('status', Processing::class)
            ->toBase();

        $count = OwnerCache::rememberQueryCount(
            OwnerContext::resolve(),
            'filament-shipping.nav-badge.fulfillment',
            30,
            $query,
        );

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        if (! class_exists(Order::class)) {
            return null;
        }

        $urgentThreshold = (int) config('filament-shipping.fulfillment.urgent_threshold_hours', 48);

        $query = OwnerScopedQuery::apply(Order::query())
            ->whereState('status', Processing::class)
            ->where('created_at', '<=', CarbonImmutable::now()->startOfMinute()->subHours($urgentThreshold))
            ->toBase();

        $urgentCount = OwnerCache::rememberQueryCount(
            OwnerContext::resolve(),
            'filament-shipping.nav-badge.urgent',
            30,
            $query,
        );

        return $urgentCount > 0 ? 'danger' : 'success';
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(
                OwnerScopedQuery::apply(Order::query())
                    ->whereState('status', Processing::class)
                    ->with(['customer', 'items'])
            )
            ->columns([
                Tables\Columns\TextColumn::make('order_number')
                    ->label('#')
                    ->searchable()
                    ->sortable()
                    ->weight('bold')
                    ->copyable(),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Order Date')
                    ->dateTime('d M Y, H:i')
                    ->sortable()
                    ->description(fn ($record) => $record->created_at->diffForHumans()),

                Tables\Columns\TextColumn::make('customer.full_name')
                    ->label('Customer')
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        $pattern = LikeSearch::contains($search);

                        return $query->whereHas('customer', function (Builder $customerQuery) use ($pattern): void {
                            $customerQuery->where(function (Builder $nameQuery) use ($pattern): void {
                                LikeSearch::whereLike($nameQuery, 'first_name', $pattern, 'or');
                                LikeSearch::whereLike($nameQuery, 'last_name', $pattern, 'or');
                                LikeSearch::whereLike($nameQuery, 'company', $pattern, 'or');
                            });
                        });
                    })
                    ->placeholder('Guest')
                    ->description(function (Order $record): string {
                        $customer = $record->customer;

                        if ($customer === null) {
                            return 'Guest';
                        }

                        $email = $customer->getAttributes()['email'] ?? null;

                        if (is_string($email) && $email !== '') {
                            return $email;
                        }

                        $contactMethods = $customer->getRelationValue('contactMethods');

                        if ($contactMethods instanceof Collection) {
                            $contact = $contactMethods
                                ->where('type', 'email')
                                ->sortByDesc('is_primary')
                                ->first();

                            if ($contact instanceof Model) {
                                $value = $contact->getAttribute('normalized_value') ?? $contact->getAttribute('value');

                                if (is_string($value) && $value !== '') {
                                    return $value;
                                }
                            }
                        }

                        return 'Guest';
                    }),

                Tables\Columns\TextColumn::make('items_count')
                    ->label('Items')
                    ->counts('items')
                    ->badge()
                    ->color('info'),

                Tables\Columns\TextColumn::make('grand_total')
                    ->label('Total')
                    ->money(fn (Order $record): string => $record->currency, divideBy: 100)
                    ->sortable()
                    ->weight('bold'),

                Tables\Columns\TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn ($state) => $state?->color() ?? 'gray')
                    ->icon(fn ($state) => $state?->icon() ?? 'heroicon-o-question-mark-circle'),

                Tables\Columns\TextColumn::make('shipping_method')
                    ->label('Ship Via')
                    ->placeholder('Not set')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('priority')
                    ->label('Priority')
                    ->badge()
                    ->formatStateUsing(function ($record) {
                        $urgentThreshold = (int) config('filament-shipping.fulfillment.urgent_threshold_hours', 48);

                        return $record->created_at->diffInHours(CarbonImmutable::now()) > $urgentThreshold ? 'High' : 'Normal';
                    })
                    ->color(function ($record) {
                        $urgentThreshold = (int) config('filament-shipping.fulfillment.urgent_threshold_hours', 48);

                        return $record->created_at->diffInHours(CarbonImmutable::now()) > $urgentThreshold ? 'danger' : 'success';
                    }),
            ])
            ->defaultSort('created_at', 'asc')
            ->filters([
                Tables\Filters\Filter::make('old_orders')
                    ->label('Older than 24h')
                    ->query(function (Builder $query): Builder {
                        $oldThreshold = (int) config('filament-shipping.fulfillment.old_threshold_hours', 24);

                        return $query->where('created_at', '<=', CarbonImmutable::now()->subHours($oldThreshold));
                    })
                    ->toggle(),

                Tables\Filters\Filter::make('urgent')
                    ->label('Urgent (>48h)')
                    ->query(function (Builder $query): Builder {
                        $urgentThreshold = (int) config('filament-shipping.fulfillment.urgent_threshold_hours', 48);

                        return $query->where('created_at', '<=', CarbonImmutable::now()->subHours($urgentThreshold));
                    })
                    ->toggle(),

                Tables\Filters\SelectFilter::make('shipping_method')
                    ->label('Shipping Method')
                    ->options((array) config('filament-shipping.shipping_methods', [
                        'standard' => 'Standard',
                        'express' => 'Express',
                        'overnight' => 'Overnight',
                    ])),
            ])
            ->actions([
                Action::make('fulfill')
                    ->label('Ship')
                    ->visible(fn (Order $record): bool => ! $this->hasPackageUnits($record))
                    ->icon('heroicon-o-truck')
                    ->color('success')
                    ->authorize(function (Order $record): bool {
                        $user = Filament::auth()->user();

                        return $user ? Gate::forUser($user)->allows('update', $record) : false;
                    })
                    ->form(fn (): array => $this->getFulfillmentForm())
                    ->action(function (Order $record, array $data): void {
                        try {
                            $service = app(OrderFulfillment::class);
                            $service->ship(
                                (string) $record->getKey(),
                                $data['carrier'],
                                $data['tracking_number'],
                            );

                            Notification::make()
                                ->title('Order marked as shipped')
                                ->success()
                                ->send();
                        } catch (Throwable $exception) {
                            report($exception);

                            Notification::make()
                                ->title('Unable to ship order')
                                ->body($exception->getMessage())
                                ->danger()
                                ->send();
                        }
                    })
                    ->modalHeading('Ship Order')
                    ->modalDescription(fn ($record) => "Complete shipment for order {$record->order_number}"),

                Action::make('ship_package_units')
                    ->label('Ship Package Units')
                    ->visible(fn (Order $record): bool => $this->hasPackageUnits($record))
                    ->url(fn (Order $record): string => $this->getOrderViewUrl($record)),

                Action::make('view')
                    ->label('View')
                    ->icon('heroicon-o-eye')
                    ->url(fn ($record) => $this->getOrderViewUrl($record))
                    ->openUrlInNewTab(),
            ])
            ->poll(fn (): ?string => $this->isTableVisible ? '30s' : null);
    }

    /**
     * @return array<int, Component>
     */
    protected function getFulfillmentForm(): array
    {
        $carriers = $this->getCarrierOptions();

        if ($carriers === []) {
            return [
                Forms\Components\TextInput::make('carrier')
                    ->label('Carrier')
                    ->required(),
                Forms\Components\TextInput::make('tracking_number')
                    ->label('Tracking Number')
                    ->required()
                    ->maxLength(100),
            ];
        }

        return [
            Forms\Components\Select::make('carrier')
                ->label('Carrier')
                ->options($carriers)
                ->required()
                ->searchable(),
            Forms\Components\TextInput::make('tracking_number')
                ->label('Tracking Number')
                ->required()
                ->maxLength(100),
        ];
    }

    /**
     * Get carrier options from the bound fulfillment handler.
     *
     * @return array<string, string>
     */
    protected function getCarrierOptions(): array
    {
        if (! app()->bound(FulfillmentHandler::class)) {
            return [];
        }

        $handler = app(FulfillmentHandler::class);

        /** @var mixed $handler */
        return $handler instanceof FulfillmentHandler ? $handler->availableCarriers() : [];
    }

    /**
     * Get the URL to view an order.
     */
    private function hasPackageUnits(Order $order): bool
    {
        return $order->items->contains(fn ($item): bool => PackageUnit::hasShippableComponents($item));
    }

    protected function getOrderViewUrl(Order $order): string
    {
        if (class_exists(OrderResource::class)) {
            return OrderResource::getUrl('view', ['record' => $order]);
        }

        return '#';
    }
}
