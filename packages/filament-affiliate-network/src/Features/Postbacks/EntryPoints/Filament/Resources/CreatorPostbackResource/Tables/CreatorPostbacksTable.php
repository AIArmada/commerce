<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork\Features\Postbacks\EntryPoints\Filament\Resources\CreatorPostbackResource\Tables;

use AIArmada\AffiliateNetwork\Data\PostbackEventType;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\OfferNameQuery;
use AIArmada\AffiliateNetwork\Features\Postbacks\Api\PostbacksWriteApi;
use Filament\Actions;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class CreatorPostbacksTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(function (Builder $query): Builder {
                if ($query->getQuery()->columns === null) {
                    $query->addSelect($query->getModel()->getTable() . '.*');
                }

                $query->getQuery()->selectExpression(app(OfferNameQuery::class)->forColumn($query->getModel()->qualifyColumn('offer_id')), 'offer_name');

                return $query;
            })
            ->columns([
                TextColumn::make('affiliate_id')
                    ->label('Affiliate ID')
                    ->searchable()
                    ->copyable(),

                TextColumn::make('offer_id')
                    ->label('Offer')
                    ->state(fn (Model $record): string => filled($record->getAttribute('offer_name')) ? (string) $record->getAttribute('offer_name') : 'All offers'),

                TextColumn::make('http_method')
                    ->label('Method')
                    ->badge(),

                TextColumn::make('url_template')
                    ->label('URL template')
                    ->limit(60)
                    ->copyable(),

                TextColumn::make('events')
                    ->badge()
                    ->formatStateUsing(fn (mixed $state): string => PostbackEventType::tryFrom((string) $state)?->label() ?? (string) $state),

                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),

                TextColumn::make('deliveries_count')
                    ->label('Deliveries')
                    ->counts('deliveries')
                    ->numeric(),

                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(),
            ])
            ->filters([
                TernaryFilter::make('is_active')
                    ->label('Active'),

                SelectFilter::make('http_method')
                    ->label('Method')
                    ->options([
                        'GET' => 'GET',
                        'POST' => 'POST',
                    ]),
            ])
            ->actions([
                Actions\EditAction::make(),
                Actions\DeleteAction::make()
                    ->action(function (Model $record): void {
                        app(PostbacksWriteApi::class)->delete((string) $record->getKey());
                    }),
            ])
            ->bulkActions([
                Actions\BulkActionGroup::make([
                    Actions\DeleteBulkAction::make()
                        ->action(function ($records): void {
                            foreach ($records as $record) {
                                app(PostbacksWriteApi::class)->delete((string) $record->getKey());
                            }
                        }),
                ]),
            ])
            ->defaultSort('created_at', 'desc');
    }
}
