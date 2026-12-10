<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Actions;

use AIArmada\Inventory\Features\Traceability\Api\TraceabilityApi;
use Filament\Actions\DeleteAction;
use Illuminate\Database\Eloquent\Model;

final readonly class DeleteTraceabilityAction
{
    public static function make(?string $name = null): DeleteAction
    {
        return DeleteAction::make($name)
            ->using(static fn (Model $record, TraceabilityApi $traceabilityApi): bool => $traceabilityApi->deleteTraceabilityRecord((string) $record->getKey()));
    }
}
