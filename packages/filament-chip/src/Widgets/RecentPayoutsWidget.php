<?php

declare(strict_types=1);

namespace AIArmada\FilamentChip\Widgets;

use AIArmada\Chip\Features\Payouts\Api\SendInstructionOperations;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\FilamentChip\Widgets\Concerns\RequiresChipOwnerContext;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Database\Eloquent\Model;

final class RecentPayoutsWidget extends BaseWidget
{
    use RequiresChipOwnerContext;

    protected static ?int $sort = 12;

    protected int | string | array $columnSpan = 'full';

    protected static ?string $heading = 'Recent Payouts';

    public function table(Table $table): Table
    {
        $modelClass = ModelClassGuard::assertModelClass(app(SendInstructionOperations::class)->sendInstructionModelClass());

        return $table
            ->query(
                tap($modelClass::query(), function ($query): void {
                    $model = $query->getModel();

                    if (method_exists($model, 'scopeForOwner')) {
                        $model->scopeForOwner($query);
                    }
                })
                    ->with('bankAccount')
                    ->latest('created_at')
                    ->limit(10)
            )
            ->columns([
                TextColumn::make('id')
                    ->label('ID')
                    ->sortable(),

                TextColumn::make('reference')
                    ->label('Reference')
                    ->searchable(),

                TextColumn::make('bankAccount.name')
                    ->label('Recipient')
                    ->placeholder('Unknown'),

                TextColumn::make('amount')
                    ->label('Amount')
                    ->formatStateUsing(fn (mixed $state, Model $record): string => MoneyFormatter::formatMinor(
                        app(SendInstructionOperations::class)->sendInstructionAmountInMinorUnits((string) $record->getAttribute('amount')),
                        (string) config('filament-chip.default_currency', 'MYR'),
                    ))
                    ->alignEnd(),

                TextColumn::make('state')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (Model $record): string => app(SendInstructionOperations::class)->sendInstructionStateLabel($record->getAttribute('state') !== null ? (string) $record->getAttribute('state') : null))
                    ->color(fn (Model $record): string => app(SendInstructionOperations::class)->sendInstructionStateColor($record->getAttribute('state') !== null ? (string) $record->getAttribute('state') : null)),

                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime()
                    ->sortable(),
            ])
            ->actions([
                ViewAction::make()
                    ->url(fn (Model $record): string => $this->getResourceViewUrl($record))
                    ->openUrlInNewTab(),
            ])
            ->paginated(false)
            ->emptyStateHeading('No recent payouts')
            ->emptyStateDescription('Payouts created via CHIP Send will appear here.')
            ->emptyStateIcon('heroicon-o-banknotes');
    }

    private function getResourceViewUrl(Model $record): string
    {
        $panelId = Filament::getCurrentPanel()?->getId() ?? 'admin';

        return route("filament.{$panelId}.resources.send-instructions.view", ['record' => $record]);
    }
}
