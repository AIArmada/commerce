<?php

declare(strict_types=1);

namespace AIArmada\Tax\Actions;

use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Queries\TaxOwnerScope;
use Illuminate\Support\Arr;
use RuntimeException;

final readonly class SaveTaxZoneAction
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function execute(array $attributes, int | string | null $id = null): TaxZone
    {
        return TaxZone::query()->getConnection()->transaction(function () use ($attributes, $id): TaxZone {
            TaxOwnerScope::resolve([]);

            $record = $id === null
                ? new TaxZone
                : TaxOwnerScope::lockWritable(TaxZone::query(), [$id])->firstOrFail();

            $record->fill(Arr::only($attributes, [
                'name',
                'code',
                'description',
                'type',
                'countries',
                'states',
                'postcodes',
                'is_additive',
                'jurisdiction_level',
                'requires_jurisdiction_confirmation',
                'priority',
                'is_default',
                'is_active',
                'prices_include_tax',
                'shipping_taxable',
            ]));

            if (! $record->save()) {
                throw new RuntimeException('Tax zone save was cancelled.');
            }

            return $record;
        });
    }
}
