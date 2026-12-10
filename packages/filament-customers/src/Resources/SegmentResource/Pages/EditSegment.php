<?php

declare(strict_types=1);

namespace AIArmada\FilamentCustomers\Resources\SegmentResource\Pages;

use AIArmada\Customers\Features\Segmentation\Api\SegmentationApi;
use AIArmada\FilamentCustomers\Resources\SegmentResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

class EditSegment extends EditRecord
{
    protected static string $resource = SegmentResource::class;

    /** @param array<string, mixed> $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $modelClass = static::getResource()::getModel();

        if (! $record instanceof $modelClass) {
            throw new InvalidArgumentException('Invalid segment record.');
        }

        app(SegmentationApi::class)->updateSegment((string) $record->getKey(), $data);

        return $record->refresh();
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\ViewAction::make(),
            Actions\DeleteAction::make()
                ->using(fn (Model $record): bool => app(SegmentationApi::class)->deleteSegment((string) $record->getKey())),
        ];
    }
}
