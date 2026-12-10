<?php

declare(strict_types=1);

namespace AIArmada\FilamentDocs\Resources\DocTemplateResource\Pages;

use AIArmada\Docs\Features\Templates\Api\TemplatesApi;
use AIArmada\FilamentDocs\Resources\DocTemplateResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

final class EditDocTemplate extends EditRecord
{
    protected static string $resource = DocTemplateResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\ViewAction::make()
                ->icon(Heroicon::OutlinedEye),
            Actions\DeleteAction::make()
                ->icon(Heroicon::OutlinedTrash)
                ->using(function (Model $record): bool {
                    app(TemplatesApi::class)->deleteTemplate((string) $record->getKey());

                    return true;
                }),
        ];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $modelClass = static::getResource()::getModel();
        abort_unless($record instanceof $modelClass, 404);
        app(TemplatesApi::class)->updateTemplate((string) $record->getKey(), $data);

        return $record->refresh();
    }
}
