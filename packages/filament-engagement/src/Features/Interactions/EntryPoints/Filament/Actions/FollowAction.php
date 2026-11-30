<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Actions;

use AIArmada\Engagement\Contracts\Followable;
use AIArmada\Engagement\Features\Interactions\Actions\ManageInteractionsAction;
use AIArmada\FilamentEngagement\Support\ActionRecordResolver;
use AIArmada\FilamentEngagement\Support\AuthenticatedUser;
use Filament\Actions\Action;

final class FollowAction
{
    public static function make(): Action
    {
        return Action::make('follow')
            ->label('Follow')
            ->icon('heroicon-o-heart')
            ->action(function ($livewire, $record): void {
                $record = ActionRecordResolver::requireCapability(ActionRecordResolver::resolveOrFail($record), Followable::class);
                app(ManageInteractionsAction::class)->follow(AuthenticatedUser::resolve(), $record);
            });
    }
}
