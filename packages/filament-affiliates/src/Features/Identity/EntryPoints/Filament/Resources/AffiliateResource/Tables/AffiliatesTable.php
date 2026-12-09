<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Identity\EntryPoints\Filament\Resources\AffiliateResource\Tables;

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Enums\RegistrationApprovalMode;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateLifecycle;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateRemoval;
use AIArmada\Affiliates\States\AffiliateStatus;
use AIArmada\Affiliates\States\Pending;
use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\FilamentAffiliates\Features\Identity\EntryPoints\Filament\Resources\AffiliateResource;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

final class AffiliatesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('handle')->label('Public Handle')->searchable()->copyable(),

                TextColumn::make('code')
                    ->label('Code')
                    ->icon(Heroicon::OutlinedLink)
                    ->copyable()
                    ->searchable()
                    ->sortable(),

                TextColumn::make('name')
                    ->label('Name')
                    ->description(function (Model $record): ?string {
                        $voucherCode = $record->getAttribute('default_voucher_code');

                        return $voucherCode ? "Voucher: {$voucherCode}" : null;
                    })
                    ->searchable()
                    ->sortable(),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (AffiliateStatus | string $state): string => AffiliateStatus::colorFor($state))
                    ->formatStateUsing(fn (AffiliateStatus | string $state): string => AffiliateStatus::labelFor($state))
                    ->sortable(),

                TextColumn::make('registration_approval_mode')
                    ->label('Admitted under')
                    ->formatStateUsing(fn (string $state): string => RegistrationApprovalMode::tryFrom($state)?->label() ?? $state)
                    ->toggleable(),

                TextColumn::make('commission_rate')
                    ->label('Commission')
                    ->state(function (Model $record): string {
                        $commissionType = $record->getAttribute('commission_type');
                        $type = $commissionType instanceof CommissionType
                            ? $commissionType
                            : CommissionType::from((string) $commissionType);

                        $value = (int) $record->getAttribute('commission_rate');

                        return $type === CommissionType::Percentage
                            ? number_format($value / 100, 2) . ' %'
                            : MoneyFormatter::formatMinor($value, (string) $record->getAttribute('currency'));
                    })
                    ->badge()
                    ->color('primary'),

                TextColumn::make('parent.name')
                    ->label('Parent')
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('updated_at')
                    ->label('Updated')
                    ->since()
                    ->sortable()
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(AffiliateStatus::options()),
            ])
            ->actions([
                Action::make('approve')
                    ->label('Approve')
                    ->icon(Heroicon::OutlinedCheck)
                    ->color('success')
                    ->authorize(fn (): bool => FilamentPermission::hasAnyAbility(['affiliate.update']))
                    ->visible(fn (Model $record): bool => $record->getAttribute('status') instanceof Pending)
                    ->requiresConfirmation()
                    ->action(fn (Model $record): bool => self::approveAffiliate($record)),
                ViewAction::make(),
                EditAction::make(),
                DeleteAction::make()
                    ->authorize(fn (Model $record): bool => AffiliateResource::canDelete($record))
                    ->visible(fn (Model $record): bool => AffiliateResource::canDelete($record))
                    ->using(fn (Model $record): bool => app(AffiliateRemoval::class)->delete((string) $record->getKey())),
            ]);
    }

    public static function approveAffiliate(Model $record): bool
    {
        Gate::authorize('update', $record);

        return app(AffiliateLifecycle::class)->approve((string) $record->getKey());
    }
}
