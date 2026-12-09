<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Actions;

use AIArmada\Engagement\Features\Interactions\Api\InteractionsApi;
use AIArmada\FilamentEngagement\Support\ActionRecordResolver;
use AIArmada\FilamentEngagement\Support\AuthenticatedUser;
use Filament\Actions\Action;

final class RemoveBookmarkAction
{
    public static function make(): Action
    {
        return Action::make('removeBookmark')
            ->label('Remove Bookmark')
            ->icon('heroicon-o-bookmark-slash')
            ->color('danger')
            ->requiresConfirmation()
            ->action(function ($livewire, $record): void {
                $record = ActionRecordResolver::resolveOrFail($record);
                $actor = AuthenticatedUser::resolveActor();
                app(InteractionsApi::class)->removeBookmarkByIdentity($actor->getMorphClass(), (string) $actor->getKey(), $record->getMorphClass(), (string) $record->getKey());
            });
    }
}
