<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork\Features\Sites\EntryPoints\Filament\Actions;

use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\FilamentAffiliateNetwork\Platform\NetworkAdminAccess;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;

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
            ->action(function (Model $record): array {
                abort_unless(NetworkAdminAccess::allows(), 403);

                $result = app(CatalogApi::class)->syncSiteOffers((string) $record->getKey());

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
