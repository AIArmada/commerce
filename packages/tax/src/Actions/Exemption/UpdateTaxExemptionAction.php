<?php

declare(strict_types=1);

namespace AIArmada\Tax\Actions\Exemption;

use AIArmada\Tax\Models\TaxExemption;
use AIArmada\Tax\Queries\TaxOwnerScope;
use AIArmada\Tax\Queries\TaxReferenceLock;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class UpdateTaxExemptionAction
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function execute(int | string $id, array $attributes): TaxExemption
    {
        return DB::transaction(function () use ($id, $attributes): TaxExemption {
            $zoneIds = [];

            if (array_key_exists('tax_zone_id', $attributes)) {
                $existing = TaxOwnerScope::apply(TaxExemption::query(), [])
                    ->whereKey($id)
                    ->first(['id', 'tax_zone_id']);

                if ($existing instanceof TaxExemption) {
                    $zoneIds = [$existing->tax_zone_id, $attributes['tax_zone_id']];
                }
            }

            TaxReferenceLock::lockZones($zoneIds);

            $exemption = TaxOwnerScope::lockWritable(TaxExemption::query(), [$id])->firstOrFail();
            $exemption->fill(Arr::only($attributes, [
                'exemptable_id',
                'exemptable_type',
                'tax_zone_id',
                'reason',
                'certificate_number',
                'document_path',
                'starts_at',
                'expires_at',
            ]));

            if (! $exemption->isPending() && $exemption->isDirty()) {
                throw new AuthorizationException('Only pending exemptions can be edited. Use the authorized lifecycle actions.');
            }

            if (! $exemption->save()) {
                throw new RuntimeException('Tax exemption update was cancelled.');
            }

            return $exemption;
        });
    }
}
