<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources\SignalSegmentResource\Pages;

use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources\SignalSegmentResource;
use AIArmada\Signals\Features\Reporting\Api\SegmentAdministration;
use AIArmada\Signals\Features\Reporting\Models\SignalSegment;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class CreateSignalSegment extends CreateRecord
{
    protected static string $resource = SignalSegmentResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            $id = app(SegmentAdministration::class)->create($data);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'data.conditions' => $exception->getMessage(),
            ]);
        }

        return SignalSegment::query()->findOrFail($id);
    }

    public function getTitle(): string
    {
        return 'Create audience segment';
    }

    public function getSubheading(): string
    {
        return 'Use simple rules to group people or sessions you want to analyze together later.';
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
