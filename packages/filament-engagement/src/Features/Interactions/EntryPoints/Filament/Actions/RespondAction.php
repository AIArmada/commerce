<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Actions;

use AIArmada\Engagement\Contracts\Respondable;
use AIArmada\Engagement\Features\Interactions\Actions\ManageInteractionsAction;
use AIArmada\FilamentEngagement\Support\ActionRecordResolver;
use AIArmada\FilamentEngagement\Support\AuthenticatedUser;
use Filament\Actions\Action;
use Filament\Forms;

final class RespondAction
{
    public static function make(): Action
    {
        return Action::make('respond')
            ->label('Respond')
            ->icon('heroicon-o-hand-thumb-up')
            ->form([
                Forms\Components\Select::make('response_type')
                    ->options(['interested' => 'Interested', 'going' => 'Going', 'maybe' => 'Maybe', 'not_going' => 'Not Going'])
                    ->required(),
            ])
            ->action(function (array $data, $record): void {
                $record = ActionRecordResolver::resolveOrFail($record);
                $actor = AuthenticatedUser::resolveActor();
                $record = ActionRecordResolver::requireCapability($record, Respondable::class);
                app(ManageInteractionsAction::class)->respond($actor, $record, $data['response_type']);
            });
    }
}
