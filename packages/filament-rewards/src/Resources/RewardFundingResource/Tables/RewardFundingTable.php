<?php

declare(strict_types=1);

namespace AIArmada\FilamentRewards\Resources\RewardFundingResource\Tables;

use AIArmada\FilamentRewards\Queries\RewardProgramScopeQuery;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class RewardFundingTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => RewardProgramScopeQuery::withProgramTitle($query))
            ->defaultSort('funded_at', 'desc')
            ->columns([
                TextColumn::make('program_title')
                    ->label('Program')
                    ->state(fn (Model $record): string => (string) ($record->getAttribute('program_title') ?? $record->getAttribute('program_id'))),
                TextColumn::make('currency')->badge(),
                TextColumn::make('amount_minor')->label('Amount (minor)')->numeric(),
                TextColumn::make('source_ref')->label('Source ref')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('balances')
                    ->label('Funded / Avail')
                    ->state(fn (Model $record): string => ((int) $record->getAttribute('funded_minor')) . ' / ' . ((int) $record->getAttribute('available_minor'))),
                TextColumn::make('funded_at')->dateTime()->sortable(),
            ]);
    }
}
