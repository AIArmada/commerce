<?php

declare(strict_types=1);

namespace AIArmada\FilamentEvents\Resources\EventResource\RelationManagers;

use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRelationManagerOwnerContext;
use AIArmada\Events\Features\Venues\Api\VenuesApi;
use Filament\Actions\ViewAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class LocationsRelationManager extends RelationManager
{
    use VerifiesRelationManagerOwnerContext;

    protected static string $relationship = 'locations';

    protected static ?string $title = 'Locations';

    protected static ?string $recordTitleAttribute = 'label';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with('addresses'))
            ->columns([
                Tables\Columns\TextColumn::make('location_role')->badge(),
                Tables\Columns\TextColumn::make('label')->searchable(),
                Tables\Columns\TextColumn::make('city')
                    ->state(fn (Model $record): ?string => app(VenuesApi::class)->locationPrimaryAddress((string) $record->getKey())?->city),
                Tables\Columns\TextColumn::make('state')
                    ->state(fn (Model $record): ?string => app(VenuesApi::class)->locationPrimaryAddress((string) $record->getKey())?->state),
                Tables\Columns\TextColumn::make('country_code')
                    ->label('Country')
                    ->state(fn (Model $record): ?string => app(VenuesApi::class)->locationPrimaryAddress((string) $record->getKey())?->countryCode),
                Tables\Columns\TextColumn::make('status')->badge(),
            ])
            ->filters([])
            ->headerActions([])
            ->actions([
                ViewAction::make(),
            ]);
    }
}
