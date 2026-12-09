<?php

declare(strict_types=1);

namespace AIArmada\FilamentPricing\Actions;

use AIArmada\Pricing\Actions\DeletePriceList;
use AIArmada\Pricing\Actions\SavePrice;
use AIArmada\Pricing\Actions\SavePriceTier;
use AIArmada\Pricing\Models\Price;
use AIArmada\Pricing\Models\PriceList;
use AIArmada\Pricing\Models\PriceTier;
use Filament\Actions\DeleteBulkAction;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use Throwable;

final readonly class DeletePricingBulkAction
{
    public static function make(?string $name = null): DeleteBulkAction
    {
        return DeleteBulkAction::make($name)
            ->authorizeIndividualRecords('delete')
            ->using(static function (DeleteBulkAction $action, Collection | LazyCollection $records, DeletePriceList $deleteList, SavePrice $savePrice, SavePriceTier $saveTier): void {
                $reported = false;

                foreach ($records as $record) {
                    try {
                        $deleted = match (true) {
                            $record instanceof PriceList => $deleteList->execute($record),
                            $record instanceof Price => $savePrice->delete($record),
                            $record instanceof PriceTier => $saveTier->delete($record),
                            default => false,
                        };

                        if (! $deleted) {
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
