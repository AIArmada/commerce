<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Resources\VoucherResource\Tables;

use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\FilamentVouchers\Resources\VoucherWalletResource;
use AIArmada\Vouchers\Features\Lifecycle\Api\VoucherWalletReader;
use AIArmada\Vouchers\Features\Lifecycle\Api\WalletVoucherState;
use AIArmada\Vouchers\Features\Wallet\Api\WalletEntryDeletion;
use AIArmada\Vouchers\Features\Wallet\Api\WalletTimestampTransition;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use WeakMap;

final class WalletEntriesTable
{
    public static function configure(Table $table): Table
    {
        $walletStates = new WeakMap;

        $stateFor = static function (Model $record, HasTable $livewire) use ($walletStates): ?WalletVoucherState {
            $records = $livewire->getTableRecords();

            if (! isset($walletStates[$records])) {
                $voucherIds = [];

                foreach ($records instanceof \Illuminate\Support\Collection ? $records : $records->items() as $wallet) {
                    if ($wallet instanceof Model && $wallet->getAttribute('voucher_id') !== null) {
                        $voucherIds[] = (string) $wallet->getAttribute('voucher_id');
                    }
                }

                $walletStates[$records] = app(VoucherWalletReader::class)->readMany(array_values(array_unique($voucherIds)));
            }

            return $walletStates[$records][(string) $record->getAttribute('voucher_id')] ?? null;
        };

        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('holder_type')
                    ->label('Holder Type')
                    ->formatStateUsing(fn (?string $state): string => $state ? class_basename($state) : '—')
                    ->badge()
                    ->color(function (?string $state): string {
                        $type = $state ? class_basename($state) : '';

                        return match ($type) {
                            'User' => 'success',
                            'Store' => 'info',
                            'Team' => 'warning',
                            default => 'gray',
                        };
                    })
                    ->icon(function (?string $state): Heroicon {
                        $type = $state ? class_basename($state) : '';

                        return match ($type) {
                            'User' => Heroicon::OutlinedUser,
                            'Store' => Heroicon::OutlinedBuildingStorefront,
                            'Team' => Heroicon::OutlinedUserGroup,
                            default => Heroicon::OutlinedQuestionMarkCircle,
                        };
                    })
                    ->sortable()
                    ->searchable(),

                TextColumn::make('holder_id')
                    ->label('Holder ID')
                    ->copyable()
                    ->searchable()
                    ->toggleable(),

                TextColumn::make('status')
                    ->label('Status')
                    ->state(function (Model $record): string {
                        if ($record->getAttribute('redeemed_at') !== null) {
                            return 'Redeemed';
                        }

                        if ($record->getAttribute('claimed_at') !== null) {
                            return 'Claimed';
                        }

                        return 'Available';
                    })
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'Redeemed' => 'danger',
                        'Claimed' => 'warning',
                        'Available' => 'success',
                        default => 'gray',
                    })
                    ->icon(fn (string $state): Heroicon => match ($state) {
                        'Redeemed' => Heroicon::OutlinedCheckBadge,
                        'Claimed' => Heroicon::OutlinedShieldCheck,
                        'Available' => Heroicon::OutlinedSparkles,
                        default => Heroicon::OutlinedQuestionMarkCircle,
                    })
                    ->sortable(query: function ($query, string $direction): void {
                        $query->orderBy('redeemed_at', $direction)
                            ->orderBy('claimed_at', $direction);
                    }),

                IconColumn::make('is_expired')
                    ->label('Expired?')
                    ->state(fn (Model $record, HasTable $livewire): bool => $stateFor($record, $livewire)->expired ?? false)
                    ->boolean()
                    ->trueIcon(Heroicon::OutlinedXCircle)
                    ->falseIcon(Heroicon::OutlinedCheckCircle)
                    ->trueColor('danger')
                    ->falseColor('success')
                    ->tooltip(
                        fn (Model $record, HasTable $livewire): string => ($stateFor($record, $livewire)->expired ?? false)
                        ? 'This voucher has expired'
                        : 'This voucher is still valid'
                    )
                    ->toggleable(),

                TextColumn::make('claimed_at')
                    ->label('Claimed At')
                    ->dateTime()
                    ->sortable()
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('redeemed_at')
                    ->label('Redeemed At')
                    ->dateTime()
                    ->sortable()
                    ->placeholder('—')
                    ->toggleable(),

                IconColumn::make('metadata')
                    ->label('Notes?')
                    ->boolean()
                    ->tooltip('Wallet entry contains metadata')
                    ->state(fn (Model $record): bool => ! empty($record->getAttribute('metadata')))
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('created_at')
                    ->label('Added At')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('holder_type')
                    ->label('Holder Type')
                    ->options(static fn (): array => VoucherWalletResource::getEloquentQuery()
                        ->whereNotNull('holder_type')
                        ->distinct()
                        ->orderBy('holder_type')
                        ->pluck('holder_type')
                        ->mapWithKeys(static fn (string $type): array => [$type => class_basename($type)])
                        ->all())
                    ->native(false),

                TernaryFilter::make('claimed_at')
                    ->label('Claimed')
                    ->nullable()
                    ->trueLabel('Claimed Only')
                    ->falseLabel('Unclaimed Only')
                    ->queries(
                        true: fn ($query) => $query->whereNotNull('claimed_at'),
                        false: fn ($query) => $query->whereNull('claimed_at'),
                        blank: fn ($query) => $query,
                    ),

                TernaryFilter::make('redeemed_at')
                    ->label('Redeemed')
                    ->nullable()
                    ->trueLabel('Redeemed Only')
                    ->falseLabel('Not Redeemed')
                    ->queries(
                        true: fn ($query) => $query->whereNotNull('redeemed_at'),
                        false: fn ($query) => $query->whereNull('redeemed_at'),
                        blank: fn ($query) => $query,
                    ),
            ])
            ->actions([
                Action::make('markAsRedeemed')
                    ->label('Mark Redeemed')
                    ->authorize(fn (): bool => FilamentPermission::hasAbility('voucher.update'))
                    ->icon(Heroicon::OutlinedCheckBadge)
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (Model $record): bool => $record->getAttribute('redeemed_at') === null)
                    ->action(function (Model $record): void {
                        app(WalletTimestampTransition::class)->handle((string) $record->getKey(), true);
                        $record->refresh();
                    }),

                Action::make('removeFromWallet')
                    ->label('Remove')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->authorize(fn (): bool => FilamentPermission::hasAbility('voucher.delete'))
                    ->action(function (Model $record): void {
                        app(WalletEntryDeletion::class)->handle((string) $record->getKey());
                    }),

                Action::make('viewMetadata')
                    ->label('View Metadata')
                    ->icon(Heroicon::OutlinedInformationCircle)
                    ->color('info')
                    ->modalHeading('Wallet Entry Metadata')
                    ->modalContent(fn (Model $record): string => view('filament-vouchers::components.json-viewer', [
                        'data' => $record->getAttribute('metadata') ?? [],
                    ])->render())
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->visible(fn (Model $record): bool => ! empty($record->getAttribute('metadata'))),
            ])
            ->bulkActions([
                BulkAction::make('markAsRedeemed')
                    ->label('Mark as Redeemed')
                    ->authorize(fn (): bool => FilamentPermission::hasAbility('voucher.update'))
                    ->icon(Heroicon::OutlinedCheckBadge)
                    ->color('success')
                    ->requiresConfirmation()
                    ->action(function (Collection $records): void {
                        app(WalletTimestampTransition::class)->handleMany(array_values($records->map(static fn ($record): string => (string) $record->getKey())->all()), true);
                    }),

                DeleteBulkAction::make()
                    ->label('Remove from Wallets')
                    ->authorize(fn (): bool => FilamentPermission::hasAbility('voucher.delete'))
                    ->action(function (Collection $records): void {
                        app(WalletEntryDeletion::class)->handleMany(array_values($records->map(static fn ($record): string => (string) $record->getKey())->all()));
                    }),
            ])
            ->recordUrl(null);
    }
}
