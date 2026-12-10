<?php

declare(strict_types=1);

namespace AIArmada\FilamentChip\Widgets;

use AIArmada\Chip\Features\Collect\Api\PurchaseAnalytics;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\FilamentChip\Widgets\Concerns\RequiresChipOwnerContext;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class RecentTransactionsWidget extends BaseWidget
{
    use RequiresChipOwnerContext;

    protected static ?int $sort = 4;

    protected int | string | array $columnSpan = 'full';

    protected static ?string $heading = 'Recent Transactions';

    public function table(Table $table): Table
    {
        return $table
            ->query($this->getRecentTransactionsQuery())
            ->columns([
                TextColumn::make('reference')
                    ->label('Reference')
                    ->searchable()
                    ->copyable(),

                TextColumn::make('client_email')
                    ->label('Customer')
                    ->searchable()
                    ->placeholder('—'),

                TextColumn::make('formatted_total')
                    ->label('Amount')
                    ->badge()
                    ->color('primary'),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (Model $record): string => app(PurchaseAnalytics::class)->purchaseStatusColor($record->getAttribute('status') !== null ? (string) $record->getAttribute('status') : null))
                    ->formatStateUsing(fn (Model $record): string => app(PurchaseAnalytics::class)->purchaseStatusBadge($record->getAttribute('status') !== null ? (string) $record->getAttribute('status') : null)),

                TextColumn::make('created_on')
                    ->label('Date')
                    ->dateTime('M d, Y H:i')
                    ->sortable(),
            ])
            ->actions([
                Action::make('view')
                    ->icon('heroicon-o-eye')
                    ->url(fn (Model $record): string => $this->getResourceViewUrl($record))
                    ->openUrlInNewTab(),
            ])
            ->paginated(false);
    }

    /**
     * @return Builder<Model>
     */
    protected function getRecentTransactionsQuery(): Builder
    {
        $modelClass = ModelClassGuard::assertModelClass(app(PurchaseAnalytics::class)->purchaseModelClass());

        /** @var Builder<Model> $query */
        $query = $this->withResolvedOwnerOrExplicitGlobal(function () use ($modelClass): Builder {
            return tap($modelClass::query(), function ($query): void {
                $model = $query->getModel();

                if (method_exists($model, 'scopeForOwner')) {
                    $model->scopeForOwner($query);
                }
            })
                ->where('is_test', false)
                ->orderBy('created_on', 'desc')
                ->limit(10);
        }, $modelClass::query()->withoutGlobalScope(OwnerScope::class)->whereRaw('1 = 0'));

        return $query;
    }

    private function getResourceViewUrl(Model $record): string
    {
        $panelId = Filament::getCurrentPanel()?->getId() ?? 'admin';

        return route("filament.{$panelId}.resources.purchases.view", ['record' => $record]);
    }

    private function withResolvedOwnerOrExplicitGlobal(callable $callback, mixed $empty = null): mixed
    {
        if (OwnerContext::resolve() !== null) {
            return $callback();
        }

        if (! OwnerContext::isExplicitGlobal()) {
            return $empty;
        }

        return OwnerContext::withOwner(null, static fn (): mixed => $callback());
    }
}
