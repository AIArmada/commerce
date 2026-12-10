<?php

declare(strict_types=1);

namespace AIArmada\FilamentDocs\Resources\DocSequenceResource\Pages;

use AIArmada\Docs\Features\Numbering\Api\NumberingApi;
use AIArmada\FilamentDocs\Resources\DocSequenceResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

final class EditDocSequence extends EditRecord
{
    protected static string $resource = DocSequenceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make()
                ->using(function (Model $record): bool {
                    app(NumberingApi::class)->deleteSequences([(string) $record->getKey()]);

                    return true;
                }),
        ];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $modelClass = static::getResource()::getModel();
        abort_unless($record instanceof $modelClass, 404);
        app(NumberingApi::class)->updateSequence((string) $record->getKey(), $data);

        return $record->refresh();
    }
}
