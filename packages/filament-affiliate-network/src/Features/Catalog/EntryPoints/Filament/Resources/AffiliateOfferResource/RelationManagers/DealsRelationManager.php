<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork\Features\Catalog\EntryPoints\Filament\Resources\AffiliateOfferResource\RelationManagers;

use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\RevokeOfferDeal;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\UpsertOfferDeal;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferDeal;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\AffiliateNetwork\Platform\ScopesByBelongsToOwner;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentAffiliateNetwork\Platform\NetworkAdminAccess;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

final class DealsRelationManager extends RelationManager
{
    protected static string $relationship = 'deals';

    public function form(Schema $schema): Schema
    {
        return $schema->schema([]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withoutGlobalScope(ScopesByBelongsToOwner::class))
            ->recordTitleAttribute('affiliate_id')
            ->columns([
                TextColumn::make('affiliate_id')
                    ->label('Affiliate ID')
                    ->searchable()
                    ->copyable(),

                TextColumn::make('rate_base_bp')
                    ->label('Base rate (bp)')
                    ->numeric()
                    ->placeholder('inherits'),

                TextColumn::make('rate_fixed_minor')
                    ->label('Fixed (minor)')
                    ->numeric()
                    ->placeholder('inherits'),

                TextColumn::make('network_fee_bp')
                    ->label('Fee (bp)')
                    ->numeric()
                    ->placeholder('inherits'),

                TextColumn::make('currency')
                    ->badge(),

                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),
            ])
            ->headerActions([
                Action::make('upsert_deal')
                    ->label('Upsert deal')
                    ->icon('heroicon-o-hand-raised')
                    ->color('primary')
                    ->form([
                        TextInput::make('affiliate_id')
                            ->label('Affiliate ID')
                            ->required()
                            ->maxLength(36),
                        TextInput::make('rate_base_bp')
                            ->disabled(fn (): bool => $this->getOwnerRecord()->getAttribute('managed_program_id') !== null)
                            ->label('Base rate (bp)')
                            ->rule('integer')
                            ->minValue(0)
                            ->nullable(),
                        TextInput::make('rate_fixed_minor')
                            ->disabled(fn (): bool => $this->getOwnerRecord()->getAttribute('managed_program_id') !== null)
                            ->label('Fixed (minor)')
                            ->rule('integer')
                            ->minValue(0)
                            ->nullable(),
                        TextInput::make('network_fee_bp')
                            ->label('Network fee (bp)')
                            ->rule('integer')
                            ->minValue(0)
                            ->maxValue(10000)
                            ->nullable(),
                        TextInput::make('currency')
                            ->disabled(fn (): bool => $this->getOwnerRecord()->getAttribute('managed_program_id') !== null)
                            ->length(3)
                            ->alpha()
                            ->nullable(),
                    ])
                    ->authorize(fn (): bool => NetworkAdminAccess::allows())
                    ->action(function (array $data): void {
                        abort_unless(NetworkAdminAccess::allows(), 403);
                        $offer = $this->getOwnerRecord();
                        abort_unless($offer instanceof AffiliateOffer, 403);

                        $site = app(SitesApi::class)->findByIdUnscoped($offer->site_id);
                        abort_unless($site !== null, 404);

                        $owner = OwnerContext::fromTypeAndIdOrFail($site->ownerType, $site->ownerId);
                        OwnerContext::withOwner($owner, fn () => app(UpsertOfferDeal::class)->execute(
                            (string) $offer->getKey(),
                            (string) $data['affiliate_id'],
                            array_filter([
                                'rate_base_bp' => $data['rate_base_bp'] ?? null,
                                'rate_fixed_minor' => $data['rate_fixed_minor'] ?? null,
                                'network_fee_bp' => $data['network_fee_bp'] ?? null,
                                'currency' => $data['currency'] ?? null,
                            ], static fn (mixed $value): bool => $value !== null && $value !== ''),
                        ));
                    }),
            ])
            ->actions([
                Action::make('revoke')
                    ->label('Revoke')
                    ->color('danger')
                    ->icon('heroicon-o-no-symbol')
                    ->requiresConfirmation()
                    ->visible(fn (AffiliateOfferDeal $record): bool => (bool) $record->is_active)
                    ->authorize(fn (): bool => NetworkAdminAccess::allows())
                    ->action(function (AffiliateOfferDeal $record): void {
                        abort_unless(NetworkAdminAccess::allows(), 403);
                        $offer = $this->getOwnerRecord();
                        abort_unless($offer instanceof AffiliateOffer && $record->offer_id === (string) $offer->getKey(), 403);

                        $site = app(SitesApi::class)->findByIdUnscoped($offer->site_id);
                        abort_unless($site !== null, 404);

                        $owner = OwnerContext::fromTypeAndIdOrFail($site->ownerType, $site->ownerId);
                        OwnerContext::withOwner($owner, fn () => app(RevokeOfferDeal::class)->execute(
                            AffiliateOfferDeal::query()->where('offer_id', $offer->getKey())->whereKey($record->getKey())->firstOrFail(),
                        ));
                    }),
            ])
            ->bulkActions([]);
    }
}
