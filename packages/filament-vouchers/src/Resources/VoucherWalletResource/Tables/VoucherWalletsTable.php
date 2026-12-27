<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Resources\VoucherWalletResource\Tables;

use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\FilamentVouchers\Resources\VoucherResource;
use AIArmada\Vouchers\Features\Wallet\Models\VoucherWallet;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

final class VoucherWalletsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(static function (Builder $query): Builder {
                $wallet = $query->getModel();
                $voucherQuery = VoucherResource::getEloquentQuery()->select(['id', 'code', 'name']);

                return $query->select($wallet->qualifyColumn('*'))
                    ->leftJoinSub(
                        $voucherQuery,
                        'voucher_lookup',
                        static fn (JoinClause $join): JoinClause => $join->on('voucher_lookup.id', '=', $wallet->qualifyColumn('voucher_id')),
                    )
                    ->addSelect([
                        DB::raw('voucher_lookup.code as voucher_code'),
                        DB::raw('voucher_lookup.name as voucher_name'),
                    ]);
            })
            ->columns([
                TextColumn::make('voucher_code')
                    ->label('Voucher Code')
                    ->copyable()
                    ->searchable(query: static fn (Builder $query, string $search): Builder => self::searchVoucher($query, 'code', $search))
                    ->sortable(query: static fn (Builder $query, string $direction): Builder => $query->orderBy('voucher_code', mb_strtolower($direction) === 'desc' ? 'desc' : 'asc'))
                    ->icon(Heroicon::Ticket),

                TextColumn::make('voucher_name')
                    ->label('Voucher Name')
                    ->searchable(query: static fn (Builder $query, string $search): Builder => self::searchVoucher($query, 'name', $search))
                    ->toggleable(),

                TextColumn::make('holder_type')
                    ->label('Holder Type')
                    ->formatStateUsing(fn (?string $state): string => $state ? class_basename($state) : '—')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('holder_id')
                    ->label('Holder ID')
                    ->toggleable(isToggledHiddenByDefault: true),

                IconColumn::make('is_claimed')
                    ->label('Claimed')
                    ->boolean()
                    ->state(fn (VoucherWallet $record): bool => $record->claimed_at !== null),

                TextColumn::make('claimed_at')
                    ->label('Claimed At')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(),

                IconColumn::make('is_redeemed')
                    ->label('Redeemed')
                    ->boolean()
                    ->state(fn (VoucherWallet $record): bool => $record->redeemed_at !== null),

                TextColumn::make('redeemed_at')
                    ->label('Redeemed At')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('created_at')
                    ->label('Added')
                    ->since()
                    ->sortable(),
            ])
            ->filters([
                Filter::make('claimed')
                    ->label('Claimed Only')
                    ->query(static fn (Builder $query): Builder => $query->whereNotNull('claimed_at')),

                Filter::make('not_redeemed')
                    ->label('Not Redeemed')
                    ->query(static fn (Builder $query): Builder => $query->whereNull('redeemed_at')),

                Filter::make('redeemed')
                    ->label('Redeemed')
                    ->query(static fn (Builder $query): Builder => $query->whereNotNull('redeemed_at')),
            ])
            ->defaultSort('created_at', 'desc')
            ->paginated([25, 50, 100])
            ->striped();
    }

    private static function searchVoucher(Builder $query, string $column, string $search): Builder
    {
        $voucherQuery = VoucherResource::getEloquentQuery()->select('id');
        $voucherModel = $voucherQuery->getModel();

        LikeSearch::whereLike($voucherQuery, $voucherModel->qualifyColumn($column), LikeSearch::contains($search));

        return $query->whereIn($query->getModel()->qualifyColumn('voucher_id'), $voucherQuery);
    }
}
