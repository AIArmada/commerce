<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Payouts\EntryPoints\Filament\Resources;

use AIArmada\Affiliates\Features\Identity\Api\AffiliateAdministration;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateReferenceReader;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutAdministration;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\FilamentAffiliates\Features\Payouts\EntryPoints\Filament\Resources\AffiliatePayoutResource\Pages\CreateAffiliatePayout;
use AIArmada\FilamentAffiliates\Features\Payouts\EntryPoints\Filament\Resources\AffiliatePayoutResource\Pages\ListAffiliatePayouts;
use AIArmada\FilamentAffiliates\Features\Payouts\EntryPoints\Filament\Resources\AffiliatePayoutResource\Pages\ViewAffiliatePayout;
use AIArmada\FilamentAffiliates\Features\Payouts\EntryPoints\Filament\Resources\AffiliatePayoutResource\RelationManagers\ConversionsRelationManager;
use AIArmada\FilamentAffiliates\Features\Payouts\EntryPoints\Filament\Resources\AffiliatePayoutResource\RelationManagers\PayoutEventsRelationManager;
use BackedEnum;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

final class AffiliatePayoutResource extends Resource
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(PayoutAdministration::class)->payoutModelClass());
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        /** @var class-string<Model> $affiliateClass */
        $affiliateClass = app(AffiliateAdministration::class)->affiliateModelClass();
        $commercialPayee = static function (Builder $affiliateQuery): Builder {
            $model = $affiliateQuery->getModel();

            return method_exists($model, 'scopeWhereCommercialPurpose')
                ? $model->scopeWhereCommercialPurpose($affiliateQuery)
                : $affiliateQuery;
        };

        if (! OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
            /** @var Builder<Model> $unscopedQuery */
            $unscopedQuery = $query;

            return $unscopedQuery->whereHasMorph('payee', [$affiliateClass], $commercialPayee);
        }

        $scopedQuery = OwnerUiScope::apply($query, includeGlobal: false)
            ->whereHasMorph('payee', [$affiliateClass], $commercialPayee);

        /** @var Builder<Model> $modelQuery */
        $modelQuery = $scopedQuery;

        return $modelQuery;
    }

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?string $navigationLabel = 'Affiliate Payouts';

    protected static ?string $modelLabel = 'Payout';

    protected static ?string $pluralModelLabel = 'Payouts';

    public static function canCreate(): bool
    {
        return FilamentPermission::hasAnyAbility(['affiliates.payout.create', 'affiliate.payout', 'affiliates.payout.update']);
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->schema([
            Section::make('Payout Details')
                ->schema([
                    Forms\Components\Select::make('affiliate_id')
                        ->label('Affiliate')
                        ->getSearchResultsUsing(static fn (string $search): array => CreateAffiliatePayout::affiliateOptions($search))
                        ->getOptionLabelUsing(fn ($value): ?string => is_string($value) || is_int($value)
                            ? app(AffiliateReferenceReader::class)->commercialLabel((string) $value)
                            : null)
                        ->searchable()
                        ->live()
                        ->afterStateUpdated(static function (Set $set): void {
                            $set('conversion_ids', []);
                        })
                        ->required(),

                    Forms\Components\Select::make('conversion_ids')
                        ->label('Approved conversions')
                        ->multiple()
                        ->searchable()
                        ->getSearchResultsUsing(static fn (Get $get, ?string $search): array => CreateAffiliatePayout::conversionOptions(
                            $get('affiliate_id'),
                            $search,
                        ))
                        ->getOptionLabelsUsing(static fn (Get $get, array $values): array => CreateAffiliatePayout::conversionOptions(
                            $get('affiliate_id'),
                            null,
                            $values,
                        ))
                        ->disabled(static fn (Get $get): bool => blank($get('affiliate_id')))
                        ->required()
                        ->minItems(1)
                        ->helperText('Choose approved, unpaid conversions. The payout amount and currency are derived from these records.'),

                    Forms\Components\DateTimePicker::make('scheduled_at')
                        ->label('Scheduled At'),

                    Forms\Components\Textarea::make('notes')
                        ->label('Notes')
                        ->rows(3),

                    Forms\Components\Textarea::make('payout_override_reason')
                        ->label('Payout override reason')
                        ->helperText('Only disabled affiliates can use an audited override. Eligibility and override rules are enforced by the payout action.')
                        ->rows(2),
                ])
                ->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return AffiliatePayoutResource\Tables\AffiliatePayoutsTable::configure($table);
    }

    public static function infolist(Schema $schema): Schema
    {
        return AffiliatePayoutResource\Schemas\AffiliatePayoutInfolist::configure($schema);
    }

    public static function getRelations(): array
    {
        return [
            ConversionsRelationManager::class,
            PayoutEventsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAffiliatePayouts::route('/'),
            'create' => CreateAffiliatePayout::route('/create'),
            'view' => ViewAffiliatePayout::route('/{record}'),
        ];
    }

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-affiliates.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return config('filament-affiliates.resources.navigation_sort.affiliate_payouts', 62);
    }
}
