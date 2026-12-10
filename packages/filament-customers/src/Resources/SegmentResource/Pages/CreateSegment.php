<?php

declare(strict_types=1);

namespace AIArmada\FilamentCustomers\Resources\SegmentResource\Pages;

use AIArmada\Customers\Features\Segmentation\Api\SegmentationApi;
use AIArmada\FilamentCustomers\Resources\SegmentResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateSegment extends CreateRecord
{
    protected static string $resource = SegmentResource::class;

    /** @param array<string, mixed> $data */
    protected function handleRecordCreation(array $data): Model
    {
        $segment = app(SegmentationApi::class)->createSegment($data);
        $model = static::getResource()::getModel();

        return $model::query()->findOrFail($segment->id);
    }
}
