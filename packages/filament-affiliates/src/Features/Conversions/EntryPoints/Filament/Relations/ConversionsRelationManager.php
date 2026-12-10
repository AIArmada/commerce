<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Relations;

use AIArmada\Affiliates\Enums\ConversionStatus as ConversionStatusEnum;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionAdministration;
use AIArmada\Affiliates\Support\Integrations\CartBridge;
use AIArmada\Affiliates\Support\Integrations\VoucherBridge;
use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRelationManagerOwnerContext;
use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateConversionResource;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateConversionResource\Tables\AffiliateConversionsTable;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

use function Filament\authorize;

final class ConversionsRelationManager extends RelationManager
{
    use VerifiesRelationManagerOwnerContext;

    protected static string $relationship = 'conversions';

    /** @return HasMany<Model, Model> */
    #[Unexposed]
    public function getRelationship(): HasMany
    {
        /** @var class-string<Model> $conversionClass */
        $conversionClass = app(ConversionAdministration::class)->conversionModelClass();

        return $this->getOwnerRecord()->hasMany($conversionClass, 'affiliate_id');
    }

    #[Unexposed]
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        if (static::shouldSkipAuthorization()) {
            return true;
        }

        try {
            return authorize('viewAny', ModelClassGuard::assertModelClass(app(ConversionAdministration::class)->conversionModelClass()), static::shouldCheckPolicyExistence())->allowed();
        } catch (AuthorizationException $exception) {
            return $exception->toResponse()->allowed();
        }
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('external_reference')
            ->columns([
                TextColumn::make('external_reference')
                    ->label('Reference')
                    ->icon(Heroicon::OutlinedReceiptPercent)
                    ->placeholder('—')
                    ->searchable(),

                TextColumn::make('origin')
                    ->label('Origin')
                    ->badge()
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('source_ref')
                    ->label('Source Ref')
                    ->placeholder('—')
                    ->copyable()
                    ->toggleable(),

                TextColumn::make('conversion_type')
                    ->label('Type')
                    ->badge()
                    ->toggleable(),

                TextColumn::make('event_type')
                    ->label('Event')
                    ->toggleable(),

                TextColumn::make('commission_minor')
                    ->label('Commission')
                    ->formatStateUsing(fn (Model $record): string => MoneyFormatter::formatMinor((int) $record->getAttribute('commission_minor'), (string) $record->getAttribute('commission_currency')))
                    ->badge()
                    ->color(fn (Model $record): string => (int) $record->getAttribute('commission_minor') < 0 ? 'danger' : 'success')
                    ->sortable(),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (mixed $state): string => AffiliateConversionsTable::statusColor($state))
                    ->formatStateUsing(fn (mixed $state): string => AffiliateConversionsTable::statusLabel($state))
                    ->sortable(),

                TextColumn::make('occurred_at')
                    ->label('Occurred')
                    ->dateTime()
                    ->sortable(),
            ])
            ->actions([
                Action::make('view')
                    ->label('View')
                    ->icon(Heroicon::OutlinedEye)
                    ->url(fn (Model $record): string => AffiliateConversionResource::getUrl('view', ['record' => $record]))
                    ->openUrlInNewTab(),
                Action::make('cart')
                    ->label('Cart')
                    ->icon(Heroicon::OutlinedShoppingCart)
                    ->visible(fn () => app(CartBridge::class)->isAvailable())
                    ->url(fn (Model $record): ?string => app(CartBridge::class)->resolveUrl(
                        is_string($record->getAttribute('subject_key')) ? $record->getAttribute('subject_key') : null,
                        is_string($record->getAttribute('subject_instance')) ? $record->getAttribute('subject_instance') : null
                    ))
                    ->openUrlInNewTab(),
                Action::make('voucher')
                    ->label('Voucher')
                    ->icon(Heroicon::OutlinedTicket)
                    ->visible(fn (Model $record): bool => $record->getAttribute('voucher_code') !== null && app(VoucherBridge::class)->isAvailable())
                    ->url(fn (Model $record): ?string => app(VoucherBridge::class)->resolveUrl(is_string($record->getAttribute('voucher_code')) ? $record->getAttribute('voucher_code') : null))
                    ->openUrlInNewTab(),
                Action::make('approve')
                    ->label('Approve')
                    ->icon(Heroicon::OutlinedCheck)
                    ->color('success')
                    ->authorize(fn (): bool => FilamentPermission::hasAnyAbility(['affiliate_conversion.update', 'affiliate.approve']))
                    ->visible(fn (Model $record): bool => $record->getAttribute('conversion_type') !== 'adjustment' && app(ConversionAdministration::class)->conversionCanTransitionTo(AffiliateConversionsTable::statusString($record->getAttribute('status')), ConversionStatusEnum::Approved->value))
                    ->requiresConfirmation()
                    ->action(fn (Model $record): bool => AffiliateConversionsTable::updateStatus($record, ConversionStatusEnum::Approved->value)),
                Action::make('reject')
                    ->label('Reject')
                    ->icon(Heroicon::OutlinedXMark)
                    ->color('danger')
                    ->authorize(fn (): bool => FilamentPermission::hasAnyAbility(['affiliate_conversion.update', 'affiliate.approve']))
                    ->visible(fn (Model $record): bool => $record->getAttribute('conversion_type') !== 'adjustment' && app(ConversionAdministration::class)->conversionCanTransitionTo(AffiliateConversionsTable::statusString($record->getAttribute('status')), ConversionStatusEnum::Rejected->value))
                    ->requiresConfirmation()
                    ->action(fn (Model $record): bool => AffiliateConversionsTable::updateStatus($record, ConversionStatusEnum::Rejected->value)),
                Action::make('mark_paid')
                    ->label('Mark Paid')
                    ->icon(Heroicon::OutlinedBanknotes)
                    ->color('primary')
                    ->authorize(fn (): bool => FilamentPermission::hasAnyAbility(['affiliate_conversion.update', 'affiliate.approve']))
                    ->visible(fn (Model $record): bool => $record->getAttribute('conversion_type') !== 'adjustment' && app(ConversionAdministration::class)->conversionCanTransitionTo(AffiliateConversionsTable::statusString($record->getAttribute('status')), ConversionStatusEnum::Paid->value))
                    ->requiresConfirmation()
                    ->action(fn (Model $record): bool => AffiliateConversionsTable::updateStatus($record, ConversionStatusEnum::Paid->value)),
            ])
            ->emptyStateHeading('No conversions yet');
    }
}
