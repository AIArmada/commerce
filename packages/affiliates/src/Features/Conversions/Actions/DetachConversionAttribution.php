<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Actions;

use AIArmada\Affiliates\Features\Conversions\Api\ConversionAttributionMaintenance;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use LogicException;

final readonly class DetachConversionAttribution implements ConversionAttributionMaintenance
{
    public function assertUnreferenced(array $attributionIds, int $connectionIdentity): void
    {
        $connection = (new AffiliateConversion)->getConnection();

        if (spl_object_id($connection) !== $connectionIdentity || $connection->transactionLevel() === 0) {
            throw new LogicException('Conversion reference validation requires an active removal transaction.');
        }

        if ($attributionIds !== [] && AffiliateConversion::withoutGlobalScopes()->whereIn('affiliate_attribution_id', $attributionIds)->exists()) {
            throw new LogicException('Attribution cleanup cannot remove referenced conversion history.');
        }
    }

    public function detachAttributions(array $attributionIds, int $connectionIdentity): void
    {
        $connection = (new AffiliateConversion)->getConnection();

        if (spl_object_id($connection) !== $connectionIdentity || $connection->transactionLevel() === 0) {
            throw new LogicException('Detaching conversion attribution requires an active removal transaction.');
        }

        if ($attributionIds === []) {
            return;
        }

        $query = AffiliateConversion::query()->whereIn('affiliate_attribution_id', $attributionIds);
        $all = AffiliateConversion::withoutGlobalScopes()->whereIn('affiliate_attribution_id', $attributionIds);

        if ($query->count() !== $all->count()) {
            throw new LogicException('Attribution removal cannot detach conversions outside the current owner scope.');
        }

        $query->update(['affiliate_attribution_id' => null]);
    }
}
