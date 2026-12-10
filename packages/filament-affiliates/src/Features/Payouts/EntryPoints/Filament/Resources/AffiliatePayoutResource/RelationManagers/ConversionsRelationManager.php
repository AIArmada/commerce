<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Payouts\EntryPoints\Filament\Resources\AffiliatePayoutResource\RelationManagers;

use AIArmada\Affiliates\Features\Conversions\Api\ConversionAdministration;
use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRelationManagerOwnerContext;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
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

        return $this->getOwnerRecord()->hasMany($conversionClass, 'affiliate_payout_id');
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
            ->columns([
                TextColumn::make('affiliate_code')
                    ->label('Affiliate')
                    ->badge()
                    ->color('primary'),
                TextColumn::make('external_reference')
                    ->label('Reference')
                    ->icon(Heroicon::OutlinedReceiptPercent)
                    ->placeholder('—'),
                TextColumn::make('commission_minor')
                    ->label('Commission')
                    ->formatStateUsing(fn (Model $record): string => MoneyFormatter::formatMinor((int) $record->getAttribute('commission_minor'), (string) $record->getAttribute('commission_currency')))
                    ->badge()
                    ->color('success'),
                TextColumn::make('status')
                    ->badge()
                    ->color('info'),
                TextColumn::make('occurred_at')
                    ->label('Occurred')
                    ->dateTime(),
            ])
            ->actions([])
            ->bulkActions([])
            ->emptyStateHeading('No conversions assigned');
    }
}
