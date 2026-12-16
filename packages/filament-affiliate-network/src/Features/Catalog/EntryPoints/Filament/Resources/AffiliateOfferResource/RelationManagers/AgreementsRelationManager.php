<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork\Features\Catalog\EntryPoints\Filament\Resources\AffiliateOfferResource\RelationManagers;

use AIArmada\AffiliateNetwork\Data\AgreementStatus;
use AIArmada\AffiliateNetwork\Data\SettlementResponsibility;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\AcceptOfferAgreement;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\ProposeOfferAgreement;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\RejectOfferAgreement;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\RenewOfferAgreement;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\TerminateOfferAgreement;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferAgreement;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\AffiliateNetwork\Platform\ScopesByBelongsToOwner;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentAffiliateNetwork\Platform\NetworkAdminAccess;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class AgreementsRelationManager extends RelationManager
{
    protected static string $relationship = 'agreements';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return NetworkAdminAccess::allows();
    }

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
                TextColumn::make('affiliate_id')->label('Affiliate ID')->searchable()->copyable(),
                TextColumn::make('version')->label('Version')->numeric()->sortable(),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (AgreementStatus | string $state): string => $state instanceof AgreementStatus ? ucfirst($state->value) : ucfirst((string) $state)),
                TextColumn::make('rate_base_bp')->label('Base rate (bp)')->numeric()->placeholder('program/manual'),
                TextColumn::make('rate_fixed_minor')->label('Fixed (minor)')->numeric()->placeholder('—'),
                TextColumn::make('network_fee_bp')->label('Fee (bp)')->numeric()->placeholder('inherits'),
                TextColumn::make('currency')->badge(),
                TextColumn::make('settlement_responsibility')
                    ->label('Settlement')
                    ->formatStateUsing(fn (SettlementResponsibility | string $state): string => $state instanceof SettlementResponsibility ? ucfirst($state->value) : ucfirst((string) $state)),
                TextColumn::make('payment_terms_days')->label('Terms (days)')->numeric(),
                TextColumn::make('starts_at')->dateTime()->toggleable(),
                TextColumn::make('ends_at')->dateTime()->toggleable(),
                TextColumn::make('accepted_at')->dateTime()->toggleable(),
            ])
            ->headerActions([
                Action::make('propose_agreement')
                    ->label('Propose agreement')
                    ->icon('heroicon-o-document-plus')
                    ->color('primary')
                    ->form([
                        TextInput::make('affiliate_id')->label('Affiliate ID')->required()->maxLength(36),
                        TextInput::make('rate_base_bp')
                            ->disabled(fn (): bool => $this->getOwnerRecord()->getAttribute('managed_program_id') !== null)
                            ->label('Base rate (bp)')->rule('integer')->minValue(0)->nullable(),
                        TextInput::make('rate_fixed_minor')
                            ->disabled(fn (): bool => $this->getOwnerRecord()->getAttribute('managed_program_id') !== null)
                            ->label('Fixed (minor)')->rule('integer')->minValue(0)->nullable(),
                        TextInput::make('network_fee_bp')->label('Network fee (bp)')->rule('integer')->minValue(0)->maxValue(10000)->nullable(),
                        TextInput::make('currency')
                            ->disabled(fn (): bool => $this->getOwnerRecord()->getAttribute('managed_program_id') !== null)
                            ->length(3)->alpha()->nullable(),
                        Select::make('settlement_responsibility')
                            ->label('Settlement responsibility')
                            ->options(['merchant' => 'Merchant', 'network' => 'Network'])
                            ->default('merchant')
                            ->required(),
                        TextInput::make('payment_terms_days')->label('Payment terms (days)')->integer()->minValue(0)->maxValue(365)->default(0),
                        DateTimePicker::make('starts_at')->label('Effective from')->nullable(),
                        DateTimePicker::make('ends_at')->label('Expires at')->nullable(),
                        Textarea::make('notes')->label('Notes')->maxLength(5000)->nullable(),
                    ])
                    ->authorize(fn (): bool => NetworkAdminAccess::allows())
                    ->action(function (array $data): void {
                        abort_unless(NetworkAdminAccess::allows(), 403);
                        $offer = $this->getOwnerRecord();
                        abort_unless($offer instanceof AffiliateOffer, 403);
                        $site = app(SitesApi::class)->findByIdUnscoped($offer->site_id);
                        abort_unless($site !== null, 404);
                        $owner = OwnerContext::fromTypeAndIdOrFail($site->ownerType, $site->ownerId);
                        $actor = $this->authenticatedActor();
                        OwnerContext::withOwner($owner, fn () => app(ProposeOfferAgreement::class)->execute(
                            (string) $offer->getKey(),
                            (string) $data['affiliate_id'],
                            array_filter([
                                'rate_base_bp' => $data['rate_base_bp'] ?? null,
                                'rate_fixed_minor' => $data['rate_fixed_minor'] ?? null,
                                'network_fee_bp' => $data['network_fee_bp'] ?? null,
                                'currency' => $data['currency'] ?? null,
                                'settlement_responsibility' => $data['settlement_responsibility'] ?? 'merchant',
                                'payment_terms_days' => $data['payment_terms_days'] ?? 0,
                                'starts_at' => $data['starts_at'] ?? null,
                                'ends_at' => $data['ends_at'] ?? null,
                                'notes' => $data['notes'] ?? null,
                            ], static fn (mixed $value): bool => $value !== null && $value !== ''),
                            actorReference: $actor,
                        ));
                    }),
            ])
            ->actions([
                Action::make('accept')
                    ->label('Accept')
                    ->icon('heroicon-o-check')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (AffiliateOfferAgreement $record): bool => $record->status === AgreementStatus::Proposed)
                    ->authorize(fn (): bool => NetworkAdminAccess::allows())
                    ->action(function (AffiliateOfferAgreement $record): void {
                        abort_unless(NetworkAdminAccess::allows(), 403);
                        $this->withAgreementOwner($record, fn () => app(AcceptOfferAgreement::class)->execute((string) $record->getKey(), $this->authenticatedActor()));
                    }),
                Action::make('reject')
                    ->label('Reject')
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (AffiliateOfferAgreement $record): bool => $record->status === AgreementStatus::Proposed)
                    ->authorize(fn (): bool => NetworkAdminAccess::allows())
                    ->action(function (AffiliateOfferAgreement $record): void {
                        abort_unless(NetworkAdminAccess::allows(), 403);
                        $this->withAgreementOwner($record, fn () => app(RejectOfferAgreement::class)->execute((string) $record->getKey(), $this->authenticatedActor()));
                    }),
                Action::make('terminate')
                    ->label('Terminate')
                    ->icon('heroicon-o-no-symbol')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (AffiliateOfferAgreement $record): bool => $record->status === AgreementStatus::Accepted)
                    ->authorize(fn (): bool => NetworkAdminAccess::allows())
                    ->form([Textarea::make('reason')->label('Termination reason')->nullable()->maxLength(1000)])
                    ->action(function (AffiliateOfferAgreement $record, array $data): void {
                        abort_unless(NetworkAdminAccess::allows(), 403);
                        $this->withAgreementOwner($record, fn () => app(TerminateOfferAgreement::class)->execute((string) $record->getKey(), is_string($data['reason'] ?? null) ? $data['reason'] : null, $this->authenticatedActor()));
                    }),
                Action::make('renew')
                    ->label('Renew')
                    ->icon('heroicon-o-arrow-path')
                    ->color('info')
                    ->requiresConfirmation()
                    ->visible(fn (AffiliateOfferAgreement $record): bool => in_array($record->status, [AgreementStatus::Accepted, AgreementStatus::Superseded, AgreementStatus::Terminated], true))
                    ->authorize(fn (): bool => NetworkAdminAccess::allows())
                    ->action(function (AffiliateOfferAgreement $record): void {
                        abort_unless(NetworkAdminAccess::allows(), 403);
                        $this->withAgreementOwner($record, fn () => app(RenewOfferAgreement::class)->execute((string) $record->getKey(), [], $this->authenticatedActor()));
                    }),
            ])
            ->bulkActions([]);
    }

    private function authenticatedActor(): string
    {
        $actor = auth()->id();
        abort_if($actor === null, 403);

        return 'admin:' . (string) $actor;
    }

    private function withAgreementOwner(AffiliateOfferAgreement $record, callable $callback): mixed
    {
        $offer = $this->getOwnerRecord();
        abort_unless($offer instanceof AffiliateOffer && $record->offer_id === (string) $offer->getKey(), 403);
        $site = app(SitesApi::class)->findByIdUnscoped($offer->site_id);
        abort_unless($site !== null, 404);
        $owner = OwnerContext::fromTypeAndIdOrFail($site->ownerType, $site->ownerId);

        return OwnerContext::withOwner($owner, fn () => $callback());
    }
}
