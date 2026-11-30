<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Actions;

use AIArmada\Engagement\Contracts\Bookmarkable;
use AIArmada\Engagement\Features\Interactions\Actions\ManageInteractionsAction;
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
                $record = ActionRecordResolver::requireCapability($record, Bookmarkable::class);
                app(ManageInteractionsAction::class)->removeBookmark($actor, $record);
            });
    }
}
