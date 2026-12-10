<?php

declare(strict_types=1);

namespace AIArmada\FilamentTicketing\Resources;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Ticketing\Features\Passes\Api\PassesApi;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Contracts\HasColor;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

final class PassResource extends Resource
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(PassesApi::class)->passModelClass());
    }

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-ticket';

    public static function canViewAny(): bool
    {
        return FilamentPermission::hasAbility('pass.viewAny');
    }

    public static function canView(Model $record): bool
    {
        return FilamentPermission::hasAbility('pass.view') && OwnerUiScope::canAccessRecord($record);
    }

    public static function canCreate(): bool
    {
        return FilamentPermission::hasAbility('pass.create') && OwnerUiScope::canCreate(static::getModel());
    }

    public static function canEdit(Model $record): bool
    {
        return FilamentPermission::hasAbility('pass.update') && OwnerUiScope::canMutateRecord($record);
    }

    public static function canDelete(Model $record): bool
    {
        return FilamentPermission::hasAbility('pass.delete') && OwnerUiScope::canMutateRecord($record);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canViewAny();
    }

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-ticketing.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        $sort = config('filament-ticketing.resources.navigation_sort.pass');

        return is_numeric($sort) ? (int) $sort : null;
    }

    public static function getEloquentQuery(): Builder
    {
        return OwnerUiScope::apply(parent::getEloquentQuery(), includeGlobal: false)
            ->with(['ticketType', 'holder']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('pass_no')->searchable(),
                Tables\Columns\TextColumn::make('ticketType.name')->label('Ticket Type'),
                Tables\Columns\TextColumn::make('holder.name')->label('Holder'),
                Tables\Columns\TextColumn::make('holder.email')->label('Email'),
                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->color(fn (mixed $state): string | array | null => $state instanceof HasColor ? $state->getColor() : 'gray'),
                Tables\Columns\TextColumn::make('issued_at')->dateTime(),
                Tables\Columns\TextColumn::make('used_at')->dateTime(),
                Tables\Columns\TextColumn::make('created_at')->dateTime()->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options([
                        'pending' => 'Pending',
                        'issued' => 'Issued',
                        'activated' => 'Activated',
                        'used' => 'Used',
                        'cancelled' => 'Cancelled',
                        'revoked' => 'Revoked',
                        'voided' => 'Voided',
                        'expired' => 'Expired',
                    ]),
            ])
            ->actions([
                ViewAction::make(),
            ])
            ->bulkActions([])
            ->defaultSort('created_at', 'desc');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Section::make('Pass Details')
                    ->schema([
                        TextEntry::make('pass_no'),
                        TextEntry::make('ticketType.name')->label('Ticket Type'),
                        TextEntry::make('holder.name')->label('Holder Name'),
                        TextEntry::make('holder.email')->label('Holder Email'),
                        TextEntry::make('qr_code')->label('QR Code'),
                        TextEntry::make('barcode')->label('Barcode'),
                        TextEntry::make('status')->badge(),
                        TextEntry::make('issued_at')->dateTime(),
                        TextEntry::make('activated_at')->dateTime(),
                        TextEntry::make('used_at')->dateTime(),
                        TextEntry::make('cancelled_at')->dateTime(),
                        TextEntry::make('revoked_at')->dateTime(),
                        TextEntry::make('voided_at')->dateTime(),
                        TextEntry::make('expired_at')->dateTime(),
                        TextEntry::make('transfer_expires_at')->dateTime(),
                        TextEntry::make('status_reason'),
                    ])->columns(2),
            ]);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => PassResource\Pages\ListPasses::route('/'),
            'view' => PassResource\Pages\ViewPass::route('/{record}'),
        ];
    }
}
