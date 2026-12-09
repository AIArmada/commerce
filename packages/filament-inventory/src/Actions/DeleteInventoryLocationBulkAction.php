<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Actions;

use AIArmada\Inventory\Features\Stock\Actions\SaveInventoryLocation;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use Filament\Actions\DeleteBulkAction;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use Throwable;

final readonly class DeleteInventoryLocationBulkAction
{
    public static function make(?string $name = null): DeleteBulkAction
    {
        return DeleteBulkAction::make($name)
            ->authorizeIndividualRecords('delete')
            ->using(static function (DeleteBulkAction $action, Collection | LazyCollection $records, SaveInventoryLocation $saveLocation): void {
                $reported = false;

                foreach ($records as $record) {
                    try {
                        if (! $record instanceof InventoryLocation
                            || ! $saveLocation->delete($record)) {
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
