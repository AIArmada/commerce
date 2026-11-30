<?php

declare(strict_types=1);

namespace AIArmada\Tax\Services;

use AIArmada\Tax\Contracts\TaxJurisdictionPolicyInterface;
use InvalidArgumentException;

final class ConfiguredTaxJurisdictionPolicy implements TaxJurisdictionPolicyInterface
{
    public function select(array $candidates, string $taxClass, array $context): array
    {
        $confirmed = $context['confirmed_tax_zone_codes'] ?? null;

        if ($confirmed !== null && (! is_array($confirmed) || ! array_is_list($confirmed))) {
            throw new InvalidArgumentException('Confirmed tax jurisdictions must be a list of zone codes.');
        }

        $byCode = [];

        foreach ($candidates as $zone) {
            $byCode[$zone->code] = $zone;
        }

        foreach ($confirmed ?? [] as $code) {
            if (! is_string($code) || ! isset($byCode[$code]) || ! $byCode[$code]->requires_jurisdiction_confirmation) {
                throw new InvalidArgumentException('A confirmed tax jurisdiction does not match the applicable confirmation-required zones.');
            }
        }

        $selected = [];

        foreach ($candidates as $zone) {
            if ($zone->requires_jurisdiction_confirmation && $confirmed === null) {
                throw new InvalidArgumentException('Tax jurisdiction applicability must be confirmed by a trusted collection and sourcing policy.');
            }

            if (! $zone->requires_jurisdiction_confirmation || in_array($zone->code, $confirmed ?? [], true)) {
                $selected[] = $zone->id;
            }
        }

        return $selected;
    }
}
