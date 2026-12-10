<?php

declare(strict_types=1);

namespace AIArmada\Tax\Actions;

use AIArmada\Tax\Models\TaxClass;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Queries\TaxOwnerScope;
use AIArmada\Tax\Queries\TaxReferenceLock;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final readonly class SaveTaxRateAction
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function execute(array $attributes, int | string | null $id = null): TaxRate
    {
        TaxOwnerScope::resolve([]);

        $attributes = Arr::only($attributes, [
            'zone_id',
            'tax_class',
            'name',
            'description',
            'rate',
            'is_compound',
            'is_shipping',
            'priority',
            'is_active',
            'effective_from',
            'effective_until',
        ]);

        if ($id === null) {
            $record = new TaxRate;

            return $record->getConnection()->transaction(function () use ($record, $attributes): TaxRate {
                $this->lockSubmittedReferences($attributes, $record->getConnectionName());

                return $this->save($record, $attributes);
            });
        }

        $query = TaxRate::query();

        return $query->getConnection()->transaction(function () use ($query, $id, $attributes): TaxRate {
            $this->lockSubmittedReferences($attributes, $query->getModel()->getConnectionName());

            $record = TaxOwnerScope::lockWritable($query, [$id])->firstOrFail();

            return $this->save($record, $attributes);
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function lockSubmittedReferences(array $attributes, ?string $connection): void
    {
        if (array_key_exists('zone_id', $attributes)) {
            $zoneId = $attributes['zone_id'];

            if ((! is_string($zoneId) && ! is_int($zoneId)) || (string) $zoneId === '') {
                throw new AuthorizationException('Tax zone is not accessible in the current owner scope.');
            }

            TaxReferenceLock::lockZones([(string) $zoneId], $connection);
        }

        if (array_key_exists('tax_class', $attributes)) {
            $taxClass = $attributes['tax_class'];

            if (! is_string($taxClass) || mb_trim($taxClass) === '') {
                throw ValidationException::withMessages([
                    'tax_class' => 'A tax class is required.',
                ]);
            }

            TaxReferenceLock::lockClasses([TaxClass::canonicalSlug($taxClass)], $connection);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function save(TaxRate $record, array $attributes): TaxRate
    {
        $record->fill($attributes);

        if (! $record->save()) {
            throw new RuntimeException('Tax rate save was cancelled.');
        }

        return $record;
    }
}
