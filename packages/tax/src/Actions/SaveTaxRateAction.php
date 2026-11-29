<?php

declare(strict_types=1);

namespace AIArmada\Tax\Actions;

use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Queries\TaxOwnerScope;
use AIArmada\Tax\Queries\TaxReferenceLock;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class SaveTaxRateAction
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function execute(array $attributes, int | string | null $id = null): TaxRate
    {
        return DB::transaction(function () use ($attributes, $id): TaxRate {
            TaxOwnerScope::resolve([]);

            $zoneIds = [];
            $classSlugs = [];

            if ($id === null) {
                $zoneIds[] = $attributes['zone_id'] ?? null;
                $classSlugs[] = $attributes['tax_class'] ?? null;
            } else {
                $existing = TaxOwnerScope::apply(TaxRate::query(), [])
                    ->whereKey($id)
                    ->first(['id', 'zone_id', 'tax_class']);

                if ($existing instanceof TaxRate) {
                    if (array_key_exists('zone_id', $attributes)) {
                        $zoneIds = [$existing->zone_id, $attributes['zone_id']];
                    }

                    if (array_key_exists('tax_class', $attributes)) {
                        $classSlugs = [$existing->tax_class, $attributes['tax_class']];
                    }
                }
            }

            TaxReferenceLock::lockZones($zoneIds);
            TaxReferenceLock::lockClasses($classSlugs);

            $record = $id === null
                ? new TaxRate
                : TaxOwnerScope::lockWritable(TaxRate::query(), [$id])->firstOrFail();

            $record->fill(Arr::only($attributes, [
                'zone_id',
                'tax_class',
                'name',
                'description',
                'rate',
                'is_compound',
                'is_shipping',
                'priority',
                'is_active',
            ]));

            if (! $record->save()) {
                throw new RuntimeException('Tax rate save was cancelled.');
            }

            return $record;
        });
    }
}
