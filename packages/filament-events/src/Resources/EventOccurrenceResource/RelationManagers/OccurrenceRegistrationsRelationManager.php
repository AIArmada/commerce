<?php

declare(strict_types=1);

namespace AIArmada\FilamentEvents\Resources\EventOccurrenceResource\RelationManagers;

use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRelationManagerOwnerContext;
use AIArmada\Events\Features\Registrations\Api\RegistrationsApi;
use AIArmada\FilamentEvents\Support\EventStatePresentation;
use Filament\Actions\ViewAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;

final class OccurrenceRegistrationsRelationManager extends RelationManager
{
    use VerifiesRelationManagerOwnerContext;

    protected static string $relationship = 'registrations';

    protected static ?string $title = 'Registrations';

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('registration_no')->searchable()->copyable(),
                Tables\Columns\TextColumn::make('registration_type')->badge(),
                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->color(static fn (mixed $state): string => EventStatePresentation::registrationColor($state)),
                Tables\Columns\TextColumn::make('total_participants'),
                Tables\Columns\TextColumn::make('registered_at')->dateTime()->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options(app(RegistrationsApi::class)->registrationStatusOptions()),
            ])
            ->headerActions([])
            ->actions([ViewAction::make()]);
    }
}
