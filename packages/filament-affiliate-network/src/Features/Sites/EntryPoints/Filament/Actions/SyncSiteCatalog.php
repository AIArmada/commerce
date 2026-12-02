<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork\Features\Sites\EntryPoints\Filament\Actions;

use AIArmada\AffiliateNetwork\Features\Catalog\Actions\SyncSiteOffers;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\FilamentAffiliateNetwork\Platform\NetworkAdminAccess;
use Filament\Actions\Action;
use Filament\Notifications\Notification;

final class SyncSiteCatalog
{
    public static function make(): Action
    {
        return Action::make('sync_catalog')
            ->label('Sync catalog')
            ->icon('heroicon-o-arrow-path')
            ->color('info')
            ->requiresConfirmation()
            ->authorize(fn (): bool => NetworkAdminAccess::allows())
            ->action(function (AffiliateSite $record): array {
                abort_unless(NetworkAdminAccess::allows(), 403);

                $result = app(SyncSiteOffers::class)->execute($record->toRecord());

                $notification = Notification::make()
                    ->title('Catalog sync complete')
                    ->body(sprintf(
                        '%d program(s): %d created, %d updated, %d skipped, %d failed.',
                        $result['programs'],
                        $result['created'],
                        $result['updated'],
                        $result['skipped'],
                        $result['failed'],
                    ));

                if ($result['failed'] > 0) {
                    $notification->warning();
                } else {
                    $notification->success();
                }

                $notification->send();

                return $result;
            });
    }
}
