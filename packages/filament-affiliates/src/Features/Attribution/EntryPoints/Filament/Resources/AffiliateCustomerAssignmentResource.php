<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Attribution\EntryPoints\Filament\Resources;

use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentAdministration;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateCustomerAssignment;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\FilamentAffiliates\Features\Attribution\EntryPoints\Filament\Resources\AffiliateCustomerAssignmentResource\Pages\ListAffiliateCustomerAssignments;
use AIArmada\FilamentAffiliates\Features\Attribution\EntryPoints\Filament\Resources\AffiliateCustomerAssignmentResource\Pages\ViewAffiliateCustomerAssignment;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

final class AffiliateCustomerAssignmentResource extends Resource
{
    protected static ?string $model = AffiliateCustomerAssignment::class;

    protected static ?string $tenantOwnershipRelationshipName = 'owner';

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-user-plus';

    protected static ?string $modelLabel = 'customer assignment';

    protected static ?string $pluralModelLabel = 'customer assignments';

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
        return config('filament-affiliates.resources.navigation_sort.affiliate_customer_assignments', 65);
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
                Tables\Columns\TextColumn::make('customer_type')->label('Customer Type'),
                Tables\Columns\TextColumn::make('customer_id')->label('Customer')->copyable(),
                Tables\Columns\TextColumn::make('affiliate_id')->label('Affiliate')->copyable(),
                Tables\Columns\TextColumn::make('program_id')->label('Program')->placeholder('All programs'),
                Tables\Columns\TextColumn::make('status')->badge(),
                Tables\Columns\TextColumn::make('conversions_used')->label('Conversions'),
                Tables\Columns\TextColumn::make('conversion_limit')->label('Limit')->placeholder('Unlimited'),
                Tables\Columns\TextColumn::make('expires_at')->label('Expires')->dateTime()->placeholder('Lifetime'),
                Tables\Columns\TextColumn::make('assigned_at')->label('Assigned')->dateTime(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->options([
                    'active' => 'Active',
                    'expired' => 'Expired',
                    'terminated' => 'Terminated',
                ]),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('terminate')
                    ->authorize(fn (): bool => FilamentPermission::hasAbility('affiliate.update'))
                    ->label('Terminate')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (AffiliateCustomerAssignment $record): bool => $record->status === 'active')
                    ->schema([
                        Textarea::make('reason')->label('Reason')->required(),
                    ])
                    ->action(function (AffiliateCustomerAssignment $record, array $data): void {
                        abort_unless(FilamentPermission::hasAbility('affiliate.update'), 403);

                        app(CustomerAssignmentAdministration::class)->terminate((string) $record->getKey(), (string) $data['reason']);

                        Notification::make()->title('Customer assignment terminated')->success()->send();
                    }),
            ])
            ->defaultSort('assigned_at', 'desc');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Assignment')->schema([
                Grid::make(3)->schema([
                    TextEntry::make('customer_type')->label('Customer Type'),
                    TextEntry::make('customer_id')->label('Customer')->copyable(),
                    TextEntry::make('status')->badge(),
                    TextEntry::make('affiliate_id')->label('Affiliate')->copyable(),
                    TextEntry::make('program_id')->label('Program')->copyable()->placeholder('All programs'),
                    TextEntry::make('conversions_used')->label('Conversions Used'),
                    TextEntry::make('conversion_limit')->label('Conversion Limit')->placeholder('Unlimited'),
                    TextEntry::make('assigned_at')->label('Assigned')->dateTime(),
                    TextEntry::make('expires_at')->label('Expires')->dateTime()->placeholder('Lifetime'),
                    TextEntry::make('terminated_at')->label('Terminated')->dateTime()->placeholder('—'),
                    TextEntry::make('termination_reason')->label('Termination Reason')->placeholder('—'),
                ]),
                TextEntry::make('consent')
                    ->label('Consent Evidence')
                    ->formatStateUsing(fn ($state): string => $state ? json_encode($state, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) : '—')
                    ->prose()
                    ->markdown(),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAffiliateCustomerAssignments::route('/'),
            'view' => ViewAffiliateCustomerAssignment::route('/{record}'),
        ];
    }
}
