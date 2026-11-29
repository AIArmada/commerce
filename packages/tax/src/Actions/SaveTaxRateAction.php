<?php

declare(strict_types=1);

namespace AIArmada\Tax\Actions;

use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Queries\TaxOwnerScope;
use Illuminate\Support\Arr;
use RuntimeException;

final readonly class SaveTaxRateAction
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function execute(array $attributes, int | string | null $id = null): TaxRate
    {
        TaxOwnerScope::resolve([]);

        $record = $id === null
            ? new TaxRate
            : TaxOwnerScope::apply(TaxRate::query(), [])->whereKey($id)->firstOrFail();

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
    }
}
