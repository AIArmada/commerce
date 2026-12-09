<?php

declare(strict_types=1);

namespace AIArmada\FilamentCart\Widgets;

use AIArmada\Cart\Features\Snapshots\Api\SnapshotsApi;
use AIArmada\Cart\Support\CartMoney;
use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\FilamentCart\Resources\CartResource;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class AbandonedCartsWidget extends BaseWidget
{
    public static function canView(): bool
    {
        return CartResource::canViewAny();
    }

    protected static ?int $sort = 2;

    protected int | string | array $columnSpan = 'full';

    protected static ?string $heading = 'Abandoned Carts';

    public function table(Table $table): Table
    {
        return $table
            ->query($this->getTableQuery())
            ->columns([
                Tables\Columns\TextColumn::make('identifier')
                    ->label('Cart ID')
                    ->searchable()
                    ->limit(20),

                Tables\Columns\TextColumn::make('email')
                    ->label('Customer')
                    ->getStateUsing(fn (Model $record): string => $this->getCustomerEmail($record))
                    ->searchable(query: fn (Builder $query, string $search): Builder => $this->applyMetadataSearch($query, $search)),

                Tables\Columns\TextColumn::make('items_count')
                    ->label('Items')
                    ->getStateUsing(fn (Model $record): int => $this->getItemsCount($record)),

                Tables\Columns\TextColumn::make('value')
                    ->label('Value')
                    ->getStateUsing(fn (Model $record): string => $this->getCartValue($record)),

                Tables\Columns\TextColumn::make('checkout_abandoned_at')
                    ->label('Abandoned')
                    ->dateTime()
                    ->sortable(),

                Tables\Columns\TextColumn::make('time_since_abandonment')
                    ->label('Age')
                    ->getStateUsing(fn (Model $record): string => $this->getTimeSinceAbandonment($record)),
            ])
            ->defaultSort('checkout_abandoned_at', 'desc')
            ->recordActions([
                Action::make('view')
                    ->icon('heroicon-o-eye')
                    ->url(fn (Model $record): string => CartResource::getUrl('view', ['record' => $record])),
            ])
            ->emptyStateHeading('No abandoned carts')
            ->emptyStateDescription('Great! There are no currently abandoned carts.')
            ->emptyStateIcon('heroicon-o-check-circle')
            ->paginated([10, 25, 50]);
    }

    /**
     * @return Builder<Model>
     */
    protected function getTableQuery(): Builder
    {
        $snapshots = app(SnapshotsApi::class);
        $model = $snapshots->snapshotModelClass();

        return $model::query()->forOwner(includeGlobal: $snapshots->includeGlobalRecords())
            ->whereNotNull('checkout_abandoned_at')
            ->where('checkout_abandoned_at', '>=', CarbonImmutable::now()->subDays(7));
    }

    private function getCustomerEmail(Model $record): string
    {
        $metadata = $record->getAttribute('metadata');

        if (! is_array($metadata)) {
            return 'Unknown';
        }

        $email = $metadata['customer_email'] ?? $metadata['email'] ?? 'Unknown';

        return is_string($email) ? $email : 'Unknown';
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function applyMetadataSearch(Builder $query, string $search): Builder
    {
        $pattern = LikeSearch::contains($search);

        return $query->whereRaw("COALESCE(metadata->>'customer_email', metadata->>'email', 'Unknown') ILIKE ? " . LikeSearch::escapeClause(), [$pattern]);
    }

    private function getItemsCount(Model $record): int
    {
        $items = $record->getAttribute('items');

        if (is_string($items)) {
            $items = json_decode($items, true) ?? [];
        }

        return is_array($items) ? count($items) : 0;
    }

    private function getCartValue(Model $record): string
    {
        $currency = $record->getAttribute('currency');

        return CartMoney::formatMinor((int) $record->getAttribute('subtotal'), is_string($currency) ? $currency : null);
    }

    private function getTimeSinceAbandonment(Model $record): string
    {
        $abandonedAt = $record->getAttribute('checkout_abandoned_at');

        if (! $abandonedAt instanceof CarbonInterface) {
            return 'Unknown';
        }

        return $abandonedAt->diffForHumans(['short' => true]);
    }
}
