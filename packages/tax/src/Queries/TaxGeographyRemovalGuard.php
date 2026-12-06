<?php

declare(strict_types=1);

namespace AIArmada\Tax\Queries;

use AIArmada\Addressing\Contracts\GeographyRemovalGuard;
use AIArmada\Tax\Models\TaxZone;
use Illuminate\Validation\ValidationException;
use LogicException;

final readonly class TaxGeographyRemovalGuard implements GeographyRemovalGuard
{
    public function assertCanRemove(string $kind, string $id, int $connectionInstanceId): void
    {
        $zone = new TaxZone;
        $connection = $zone->getConnection();

        if (spl_object_id($connection) !== $connectionInstanceId || $connection->transactionLevel() < 1) {
            throw new LogicException('Tax geography removal checks require the shared transaction connection.');
        }

        $referenced = match ($kind) {
            'country' => TaxZone::query()->withoutOwnerScope()->where('country_id', $id)->exists(),
            'state' => TaxZone::query()->withoutOwnerScope()->where('state_id', $id)->exists(),
            'area' => $connection->table((string) config('tax.database.tables.tax_zone_areas', 'tax_zone_areas'))->where('address_area_id', $id)->exists(),
            default => throw new LogicException('Unsupported geography reference kind.'),
        };

        if ($referenced) {
            throw ValidationException::withMessages([$kind => 'Geography referenced by a tax jurisdiction cannot be deleted.']);
        }
    }
}
