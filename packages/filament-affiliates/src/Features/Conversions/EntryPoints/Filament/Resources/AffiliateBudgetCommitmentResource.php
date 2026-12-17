<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources;

use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBudgetCommitment;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateBudgetCommitmentResource\Pages\ListAffiliateBudgetCommitments;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateBudgetCommitmentResource\Pages\ViewAffiliateBudgetCommitment;
use BackedEnum;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

final class AffiliateBudgetCommitmentResource extends Resource
{
    protected static ?string $model = AffiliateBudgetCommitment::class;

    protected static ?string $tenantOwnershipRelationshipName = 'owner';

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-scale';

    protected static ?string $modelLabel = 'budget commitment';

    protected static ?string $pluralModelLabel = 'budget commitments';

    public static function getEloquentQuery(): Builder
    {
        return OwnerUiScope::apply(parent::getEloquentQuery(), includeGlobal: false);
    }

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-affiliates.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return config('filament-affiliates.resources.navigation_sort.affiliate_budget_commitments', 67);
    }

    public static function canViewAny(): bool
    {
        return FilamentPermission::hasAbility('affiliate.viewAny');
    }

    public static function canView(Model $record): bool
    {
        return FilamentPermission::hasAbility('affiliate.view');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canViewAny();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('scope_type')->label('Scope')->badge(),
                Tables\Columns\TextColumn::make('program_id')->label('Program')->copyable()->placeholder('—'),
                Tables\Columns\TextColumn::make('affiliate_id')->label('Affiliate')->copyable()->placeholder('—'),
                Tables\Columns\TextColumn::make('campaign_key')->label('Campaign')->placeholder('—'),
                Tables\Columns\TextColumn::make('currency')->label('Currency'),
                Tables\Columns\TextColumn::make('period_start')->label('Period Start')->date(),
                Tables\Columns\TextColumn::make('period_end')->label('Period End')->date(),
                Tables\Columns\TextColumn::make('ceiling_minor')->label('Ceiling (minor)')->placeholder('Unlimited'),
                Tables\Columns\TextColumn::make('committed_minor')->label('Committed (minor)'),
                Tables\Columns\TextColumn::make('released_minor')->label('Released (minor)'),
                Tables\Columns\TextColumn::make('outstanding')
                    ->label('Outstanding (minor)')
                    ->state(fn (AffiliateBudgetCommitment $record): int => $record->outstandingMinor()),
            ])
            ->defaultSort('period_start', 'desc');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Budget commitment')->schema([
                Grid::make(3)->schema([
                    TextEntry::make('scope_type')->label('Scope')->badge(),
                    TextEntry::make('scope_key')->label('Scope Key')->copyable(),
                    TextEntry::make('currency')->label('Currency'),
                    TextEntry::make('program_id')->label('Program')->copyable()->placeholder('—'),
                    TextEntry::make('affiliate_id')->label('Affiliate')->copyable()->placeholder('—'),
                    TextEntry::make('campaign_key')->label('Campaign')->placeholder('—'),
                    TextEntry::make('period_start')->label('Period Start')->date(),
                    TextEntry::make('period_end')->label('Period End')->date(),
                    TextEntry::make('ceiling_minor')->label('Ceiling (minor)')->placeholder('Unlimited'),
                    TextEntry::make('committed_minor')->label('Committed (minor)'),
                    TextEntry::make('released_minor')->label('Released (minor)'),
                ]),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAffiliateBudgetCommitments::route('/'),
            'view' => ViewAffiliateBudgetCommitment::route('/{record}'),
        ];
    }
}
