<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork\Features\Postbacks\EntryPoints\Filament\Resources\CreatorPostbackResource\Pages;

use AIArmada\AffiliateNetwork\Features\Postbacks\Api\PostbacksWriteApi;
use AIArmada\FilamentAffiliateNetwork\Features\Postbacks\EntryPoints\Filament\Resources\CreatorPostbackResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

final class EditCreatorPostback extends EditRecord
{
    protected static string $resource = CreatorPostbackResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        app(PostbacksWriteApi::class)->update((string) $record->getKey(), (string) $record->getAttribute('affiliate_id'), $data);

        return $record->refresh();
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make()->action(fn (Model $record) => app(PostbacksWriteApi::class)->delete((string) $record->getKey())),
        ];
    }
}
