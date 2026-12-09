<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Resources\VoucherResource\Tables;

use AIArmada\Affiliates\Features\Programs\Api\ProgramReferenceReader;
use AIArmada\FilamentVouchers\Resources\VoucherResource;
use AIArmada\FilamentVouchers\Support\ConditionTargetDisplay;
use AIArmada\FilamentVouchers\Support\MoneyHelper;
use AIArmada\Vouchers\Data\VoucherType;
use AIArmada\Vouchers\Features\Lifecycle\Api\LifecycleApi;
use AIArmada\Vouchers\Features\Lifecycle\Api\VoucherDeletion;
use Carbon\CarbonImmutable;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use WeakMap;

final class VouchersTable
{
    public static function configure(Table $table): Table
    {
        $programLabels = new WeakMap;

        return $table
            ->modifyQueryUsing(static function (Builder $query): Builder {
                $query->withCount('usages');

                $query->with('owner');

                if (class_exists('AIArmada\\Promotions\\Models\\Promotion')) {
                    $query->with('promotion');
                }

                return $query;
            })
            ->columns(array_values(array_filter([
                TextColumn::make('code')
                    ->label('Code')
                    ->copyable()
                    ->searchable()
                    ->sortable()
                    ->icon(Heroicon::Tag),

                TextColumn::make('name')
                    ->label('Name')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('promotion_source_label')
                    ->label('Source Promotion')
                    ->placeholder('—')
                    ->wrap()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('type')
                    ->label('Type')
                    ->badge()
                    ->color(static fn (VoucherType | string $state): string => match ($state instanceof VoucherType ? $state : VoucherType::from($state)) {
                        VoucherType::Percentage => 'primary',
                        VoucherType::Fixed => 'success',
                        VoucherType::FreeShipping => 'warning',
                        VoucherType::BuyXGetY => 'info',
                        VoucherType::Tiered => 'secondary',
                        VoucherType::Bundle => 'primary',
                        VoucherType::Cashback => 'success',
                    })
                    ->formatStateUsing(static fn (VoucherType | string $state): string => $state instanceof VoucherType ? $state->label() : VoucherType::from($state)->label())
                    ->sortable(),

                TextColumn::make('value')
                    ->label('Value')
                    ->formatStateUsing(static function ($state, Model $record): string {
                        $rawType = $record->getAttribute('type');
                        $type = $rawType instanceof VoucherType ? $rawType : VoucherType::from((string) $rawType);

                        if ($type === VoucherType::Percentage) {
                            return MoneyHelper::formatPercentage((int) $state);
                        }

                        return MoneyHelper::formatMoney((int) $state, (string) $record->getAttribute('currency'));
                    })
                    ->alignEnd()
                    ->sortable(),

                TextColumn::make('condition_target_display')
                    ->label('Target')
                    ->state(static fn (Model $record): string => ConditionTargetDisplay::presetLabel(self::targetDefinition($record)))
                    ->tooltip(static fn (Model $record): string => ConditionTargetDisplay::dsl(self::targetDefinition($record)))
                    ->badge()
                    ->color('info')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('usages_count')
                    ->label('Redeemed')
                    ->counts('usages')
                    ->alignCenter()
                    ->sortable(),

                TextColumn::make('applied_count')
                    ->label('Applied')
                    ->alignCenter()
                    ->sortable()
                    ->tooltip('Number of times this voucher has been applied to carts'),

                TextColumn::make('usageProgress')
                    ->label('Usage %')
                    ->state(fn (Model $record): ?float => ($value = $record->getAttribute('usageProgress')) !== null ? (float) $value : null)
                    ->formatStateUsing(static fn (?float $state): string => $state === null ? '—' : number_format($state, 1) . '%')
                    ->badge()
                    ->color('success')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('remaining_uses')
                    ->label('Remaining')
                    ->state(fn (Model $record): string => Str::of((string) ($record->getAttribute('remaining_uses') ?? '∞'))->toString())
                    ->badge()
                    ->color('info')
                    ->sortable(),

                TextColumn::make('owner_display_name')
                    ->label('Owner')
                    ->placeholder('Global')
                    ->wrap()
                    ->toggleable(isToggledHiddenByDefault: true),

                interface_exists(ProgramReferenceReader::class) && app()->bound(ProgramReferenceReader::class)
                    ? TextColumn::make('affiliate_program_name')
                        ->label('Program')
                        ->state(static function (Model $record, HasTable $livewire) use ($programLabels): ?string {
                            if ($record->getAttribute('affiliate_program_id') === null) {
                                return null;
                            }

                            $records = $livewire->getTableRecords();

                            if (! isset($programLabels[$records])) {
                                $ids = [];

                                foreach ($records instanceof \Illuminate\Support\Collection ? $records : $records->items() as $voucher) {
                                    if ($voucher instanceof Model && $voucher->getAttribute('affiliate_program_id') !== null) {
                                        $ids[] = (string) $voucher->getAttribute('affiliate_program_id');
                                    }
                                }

                                $programLabels[$records] = app(ProgramReferenceReader::class)->labels(array_values(array_unique($ids)));
                            }

                            return $programLabels[$records][(string) $record->getAttribute('affiliate_program_id')] ?? null;
                        })
                        ->placeholder('—')
                        ->toggleable(isToggledHiddenByDefault: true)
                    : null,

                TextColumn::make('effective_status')
                    ->label('Status')
                    ->badge()
                    ->color(static function (mixed $state): string {
                        $status = is_string($state) ? $state : (string) $state;

                        return match (app(LifecycleApi::class)->voucherStatusKey($status)) {
                            'active' => 'success',
                            'paused' => 'warning',
                            'expired' => 'danger',
                            default => 'gray',
                        };
                    })
                    ->formatStateUsing(static fn (mixed $state): string => app(LifecycleApi::class)->voucherStatusLabel(is_string($state) ? $state : (string) $state))
                    ->sortable(['status']),

                IconColumn::make('allows_manual_redemption')
                    ->label('Manual?')
                    ->boolean()
                    ->tooltip('Allow staff to redeem this voucher manually'),

                TextColumn::make('starts_at')
                    ->label('Starts')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('expires_at')
                    ->label('Expires')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('updated_at')
                    ->label('Updated')
                    ->since()
                    ->sortable()
                    ->toggleable(),
            ])))
            ->filters([
                SelectFilter::make('type')
                    ->label('Voucher Type')
                    ->options(static fn (): array => collect(VoucherType::cases())->mapWithKeys(fn (VoucherType $type): array => [$type->value => $type->label()])->toArray()),

                SelectFilter::make('status')
                    ->label('Status')
                    ->options(static fn (): array => app(LifecycleApi::class)->voucherStatusOptions())
                    ->query(static function ($query, array $data): mixed {
                        $status = $data['value'] ?? null;

                        if ($status === null) {
                            return $query;
                        }

                        $expiredStatus = app(LifecycleApi::class)->expiredVoucherStatus();

                        if ($status !== $expiredStatus) {
                            return $query->where('status', $status);
                        }

                        $depletedStatus = app(LifecycleApi::class)->depletedVoucherStatus();

                        return $query->where(function ($builder) use ($expiredStatus, $depletedStatus): void {
                            $builder
                                ->where('status', $expiredStatus)
                                ->orWhere(function ($builder) use ($expiredStatus, $depletedStatus): void {
                                    $builder
                                        ->whereNotIn('status', [
                                            $expiredStatus,
                                            $depletedStatus,
                                        ])
                                        ->whereNotNull('expires_at')
                                        ->where('expires_at', '<=', now());
                                });
                        });
                    }),

                Filter::make('manual_only')
                    ->label('Manual Redemption')
                    ->query(static fn ($query) => $query->where('allows_manual_redemption', true)),

                Filter::make('active_now')
                    ->label('Active right now')
                    ->query(static function ($query) {
                        $now = CarbonImmutable::now();

                        return $query
                            ->where('status', app(LifecycleApi::class)->activeVoucherStatus())
                            ->where(function ($builder) use ($now): void {
                                $builder
                                    ->whereNull('starts_at')
                                    ->orWhere('starts_at', '<=', $now);
                            })
                            ->where(function ($builder) use ($now): void {
                                $builder
                                    ->whereNull('expires_at')
                                    ->orWhere('expires_at', '>=', $now);
                            });
                    }),
            ])
            ->actions([
                ViewAction::make()
                    ->icon(Heroicon::OutlinedEye),

                EditAction::make()
                    ->icon(Heroicon::OutlinedPencil),

                DeleteAction::make()
                    ->using(fn (Model $record): bool => app(VoucherDeletion::class)->handle((string) $record->getKey()))
                    ->icon(Heroicon::OutlinedTrash)
                    ->requiresConfirmation(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->action(function (Collection $records): void {
                            foreach ($records as $record) {
                                abort_unless(VoucherResource::canDelete($record), 403);
                            }

                            app(VoucherDeletion::class)->handleMany(array_values($records->map(static fn ($record): string => (string) $record->getKey())->all()));
                        })
                        ->label('Delete selected')
                        ->icon(Heroicon::OutlinedTrash)
                        ->requiresConfirmation(),
                ]),
            ])
            ->defaultSort('updated_at', 'desc')
            ->poll(static function () {
                $interval = config('filament-vouchers.polling_interval');

                if ($interval === null || $interval === '') {
                    return null;
                }

                return is_numeric($interval) ? $interval . 's' : (string) $interval;
            })
            ->paginated([25, 50, 100])
            ->striped();
    }

    /** @return array<string, mixed>|null */
    private static function targetDefinition(Model $record): ?array
    {
        $definition = $record->getAttribute('target_definition');

        return is_array($definition) ? $definition : null;
    }
}
