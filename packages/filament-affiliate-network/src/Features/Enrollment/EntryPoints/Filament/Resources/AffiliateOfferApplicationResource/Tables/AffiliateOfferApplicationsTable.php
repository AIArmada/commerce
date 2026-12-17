<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork\Features\Enrollment\EntryPoints\Filament\Resources\AffiliateOfferApplicationResource\Tables;

use AIArmada\AffiliateNetwork\Data\ApplicationStatus;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\OfferRecord;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\ApproveApplication;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\RejectApplication;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\RevokeApplication;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferApplication;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\AffiliateNetwork\Platform\ScopesByBelongsToOwner;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentAffiliateNetwork\Platform\NetworkAdminAccess;
use Filament\Actions;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

final class AffiliateOfferApplicationsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('offer.name')
                    ->label('Offer')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('affiliate_id')
                    ->label('Affiliate ID')
                    ->searchable()
                    ->copyable()
                    ->toggleable(),

                TextColumn::make('status')
                    ->badge()
                    ->color(fn (ApplicationStatus | string $state): string => $state instanceof ApplicationStatus ? $state->color() : (ApplicationStatus::tryFrom((string) $state)?->color() ?? 'gray')),

                TextColumn::make('reviewed_by')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('reviewed_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(self::statusOptions()),

                SelectFilter::make('offer_id')
                    ->label('Offer')
                    ->relationship('offer', 'name', modifyQueryUsing: fn (Builder $query): Builder => $query->withoutGlobalScope(ScopesByBelongsToOwner::class)),
            ])
            ->actions([
                Actions\Action::make('approve')
                    ->icon('heroicon-o-check')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (AffiliateOfferApplication $record): bool => $record->isPending())
                    ->disabled(fn (AffiliateOfferApplication $record): bool => ! self::isOfferSiteVerified($record))
                    ->tooltip(fn (AffiliateOfferApplication $record): ?string => self::isOfferSiteVerified($record)
                        ? null
                        : 'Verify the site before approving its applications.')
                    ->authorize(fn (): bool => NetworkAdminAccess::allows())
                    ->action(function (AffiliateOfferApplication $record): void {
                        abort_unless(NetworkAdminAccess::allows(), 403);
                        self::withApplicationOwnerContext($record, fn (): AffiliateOfferApplication => app(ApproveApplication::class)->execute(
                            $record,
                            self::getReviewerName(),
                        ));

                        Notification::make()
                            ->title('Application approved')
                            ->success()
                            ->send();
                    }),

                Actions\Action::make('reject')
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->form([
                        Textarea::make('reason')
                            ->label('Rejection Reason')
                            ->required()
                            ->maxLength(2000),
                    ])
                    ->visible(fn (AffiliateOfferApplication $record): bool => $record->isPending())
                    ->authorize(fn (): bool => NetworkAdminAccess::allows())
                    ->action(function (AffiliateOfferApplication $record, array $data): void {
                        abort_unless(NetworkAdminAccess::allows(), 403);
                        self::withApplicationOwnerContext($record, fn (): AffiliateOfferApplication => app(RejectApplication::class)->execute(
                            $record,
                            (string) $data['reason'],
                            self::getReviewerName(),
                        ));

                        Notification::make()
                            ->title('Application rejected')
                            ->warning()
                            ->send();
                    }),

                Actions\Action::make('revoke')
                    ->icon('heroicon-o-no-symbol')
                    ->color('danger')
                    ->form([
                        Textarea::make('reason')
                            ->label('Revocation Reason')
                            ->required()
                            ->maxLength(2000),
                    ])
                    ->visible(fn (AffiliateOfferApplication $record): bool => $record->isApproved())
                    ->authorize(fn (): bool => NetworkAdminAccess::allows())
                    ->action(function (AffiliateOfferApplication $record, array $data): void {
                        abort_unless(NetworkAdminAccess::allows(), 403);
                        self::withApplicationOwnerContext($record, fn (): AffiliateOfferApplication => app(RevokeApplication::class)->execute(
                            $record,
                            (string) $data['reason'],
                            self::getReviewerName(),
                        ));

                        Notification::make()
                            ->title('Application revoked')
                            ->warning()
                            ->send();
                    }),

                Actions\ViewAction::make(),
            ])
            ->bulkActions([
                Actions\BulkActionGroup::make([
                    Actions\BulkAction::make('approve_selected')
                        ->label('Approve Selected')
                        ->icon('heroicon-o-check')
                        ->color('success')
                        ->requiresConfirmation()
                        ->authorize(fn (): bool => NetworkAdminAccess::allows())
                        ->action(function (Collection $records): void {
                            abort_unless(NetworkAdminAccess::allows(), 403);
                            $reviewer = self::getReviewerName();

                            /** @var AffiliateOfferApplication $record */
                            foreach ($records as $record) {
                                if ($record->isPending()) {
                                    self::withApplicationOwnerContext($record, fn (): AffiliateOfferApplication => app(ApproveApplication::class)->execute($record, $reviewer));
                                }
                            }

                            Notification::make()
                                ->title('Applications approved')
                                ->success()
                                ->send();
                        }),
                ]),
            ])
            ->defaultSort('created_at', 'desc');
    }

    /**
     * @return array<string, string>
     */
    private static function statusOptions(): array
    {
        $options = [];

        foreach (ApplicationStatus::cases() as $status) {
            $options[$status->value] = $status->label();
        }

        return $options;
    }

    /**
     * Run an application mutation inside the offer site's owner context.
     *
     * The admin table lists applications cross-tenant (scope bypassed), but the
     * domain actions re-query under ScopesByBelongsToOwner via offer.site.
     * Entering that site's owner context keeps the re-query truthful when
     * owner scoping is enabled.
     *
     * @template TResult
     *
     * @param  callable(): TResult  $callback
     * @return TResult
     */
    private static function withApplicationOwnerContext(AffiliateOfferApplication $record, callable $callback): mixed
    {
        $offer = app(CatalogApi::class)->findOfferUnscoped((string) $record->offer_id);
        $site = $offer instanceof OfferRecord
            ? app(SitesApi::class)->findByIdUnscoped($offer->siteId)
            : null;

        $owner = $site === null
            ? null
            : OwnerContext::fromTypeAndId($site->ownerType, $site->ownerId);

        return OwnerContext::withOwner($owner, $callback);
    }

    private static function isOfferSiteVerified(AffiliateOfferApplication $record): bool
    {
        $siteId = AffiliateOffer::query()
            ->withoutGlobalScopes()
            ->whereKey($record->offer_id)
            ->value('site_id');

        return is_string($siteId) && app(SitesApi::class)->isVerified($siteId);
    }

    private static function getReviewerName(): ?string
    {
        /** @var Authenticatable|null $user */
        $user = auth()->user();

        if ($user === null) {
            return null;
        }

        $name = method_exists($user, 'getName')
            ? $user->getName()
            : ($user->name ?? $user->getAuthIdentifier());

        return $name === null ? null : (string) $name;
    }
}
