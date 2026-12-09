<?php

declare(strict_types=1);

namespace AIArmada\FilamentRewards\Resources\RewardBenefitItemResource\Tables;

use AIArmada\FilamentRewards\Queries\RewardProgramScopeQuery;
use AIArmada\FilamentRewards\Support\RewardAdminPresenter;
use AIArmada\Rewards\Enums\RewardBenefitItemStatus;
use AIArmada\Rewards\Features\Benefits\Api\RewardBenefitAdminApi;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class RewardBenefitItemsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => RewardProgramScopeQuery::withProgramTitle($query))
            ->defaultSort('title')
            ->columns([
                TextColumn::make('title')->searchable(),
                TextColumn::make('benefit_key')->label('Key')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('program_title')
                    ->label('Program')
                    ->state(fn (Model $record): string => (string) ($record->getAttribute('program_title') ?? $record->getAttribute('program_id'))),
                TextColumn::make('cost')->state(fn (Model $record): string => (bool) $record->getAttribute('direct_entitlement') ? 'direct' : ((string) $record->getAttribute('cost_points') . ' ' . (string) $record->getAttribute('cost_unit'))),
                TextColumn::make('stock')
                    ->state(fn (Model $record): string => ((int) $record->getAttribute('stock_available')) . ' / ' . (string) $record->getAttribute('capacity')),
                TextColumn::make('status')->badge(),
            ])
            ->filters([
                SelectFilter::make('status')->options(['active' => 'Active', 'retired' => 'Retired']),
            ])
            ->recordActions([
                Action::make('retire')
                    ->label('Retire')
                    ->icon(Heroicon::OutlinedArchiveBox)
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalHeading('Retire catalog item')
                    ->modalDescription('Outstanding grants keep reconciling against frozen terms; only new redemptions stop.')
                    ->schema([Textarea::make('reason')->label('Reason')->required()->maxLength(2000)->rows(3)])
                    ->visible(fn (Model $record): bool => $record->getAttribute('status') === RewardBenefitItemStatus::Active)
                    ->action(function (Model $record, array $data): void {
                        $staff = RewardAdminPresenter::staffActor();
                        abort_unless($staff !== null, 403);
                        abort_unless($staff instanceof Authorizable && Gate::forUser($staff)->allows('retire', $record), 403);

                        try {
                            app(RewardBenefitAdminApi::class)->retireBenefitItem((string) $record->getKey(), 'user', (string) $staff->getAuthIdentifier(), RewardAdminPresenter::staffRole(), (string) $data['reason']);
                        } catch (InvalidArgumentException $exception) {
                            throw ValidationException::withMessages(['reason' => $exception->getMessage()]);
                        }

                        Notification::make()->title('Catalog item retired')->success()->send();
                    }),
            ]);
    }
}
