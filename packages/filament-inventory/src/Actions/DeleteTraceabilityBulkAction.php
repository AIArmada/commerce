<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Actions;

use AIArmada\Inventory\Features\Traceability\Api\TraceabilityApi;
use Filament\Actions\DeleteBulkAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use Throwable;

final readonly class DeleteTraceabilityBulkAction
{
    public static function make(?string $name = null): DeleteBulkAction
    {
        return DeleteBulkAction::make($name)
            ->authorizeIndividualRecords('delete')
            ->using(static function (DeleteBulkAction $action, Collection | LazyCollection $records, TraceabilityApi $traceabilityApi): void {
                $reported = false;

                foreach ($records as $record) {
                    try {
                        if (! $record instanceof Model
                            || ! $traceabilityApi->deleteTraceabilityRecord((string) $record->getKey())) {
                            $action->reportBulkProcessingFailure();
                        }
                    } catch (Throwable $exception) {
                        $action->reportBulkProcessingFailure();

                        if (! $reported) {
                            report($exception);
                            $reported = true;
                        }
                    }
                }
            });
    }
}
