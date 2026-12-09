<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork\Features\Sites\EntryPoints\Filament\Resources\AffiliateSiteResource\Pages;

use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentAffiliateNetwork\Features\Sites\EntryPoints\Filament\Actions\SyncSiteCatalog;
use AIArmada\FilamentAffiliateNetwork\Features\Sites\EntryPoints\Filament\Resources\AffiliateSiteResource;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

final class EditAffiliateSite extends EditRecord
{
    protected static string $resource = AffiliateSiteResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $owner = OwnerContext::fromTypeAndId(
            self::stringOrNull($record->getAttribute('owner_type')),
            self::ownerIdOrNull($record->getAttribute('owner_id')),
        );

        return $this->record = OwnerContext::withOwner($owner, function () use ($record, $data): Model {
            app(SitesApi::class)->updateSite((string) $record->getKey(), $data);

            return $record->refresh();
        });
    }

    protected function getHeaderActions(): array
    {
        return [
            SyncSiteCatalog::make(),
            Actions\Action::make('rotate_catalog_token')
                ->label('Rotate catalog token')
                ->icon('heroicon-o-key')
                ->color('warning')
                ->requiresConfirmation()
                ->modalDescription('The previous token stops working immediately. Copy the new token now — it is shown once.')
                ->action(function (Model $record): void {
                    $owner = OwnerContext::fromTypeAndId(
                        self::stringOrNull($record->getAttribute('owner_type')),
                        self::ownerIdOrNull($record->getAttribute('owner_id')),
                    );

                    $token = OwnerContext::withOwner($owner, fn (): string => app(SitesApi::class)->rotateCatalogToken((string) $record->getKey()));

                    Notification::make()
                        ->title('New catalog token')
                        ->body($token)
                        ->persistent()
                        ->send();
                }),
            Actions\DeleteAction::make(),
        ];
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private static function ownerIdOrNull(mixed $value): string | int | null
    {
        return is_string($value) || is_int($value) ? $value : null;
    }
}
