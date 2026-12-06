<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Queries;

use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateLifecycleReference;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Auth\Access\AuthorizationException;

final readonly class ReadOwnedConversionHistory
{
    public function __construct(private AffiliateProfileReader $profiles) {}

    /** @return list<array<string, mixed>> */
    public function handle(AffiliateLifecycleReference $reference): array
    {
        $connection = (new AffiliateConversion)->getConnection();
        $owner = OwnerContext::resolve();

        if ($owner === null || ! $owner->exists || $owner->getMorphClass() !== $reference->ownerType
            || (string) $owner->getKey() !== $reference->ownerId || $owner->getConnection() !== $connection) {
            throw new AuthorizationException('Conversion history requires the exact persisted owner.');
        }

        $profile = $this->profiles->find($reference->id, spl_object_id($connection));

        if ($profile === null || ! $reference->matches($profile->reference)) {
            throw new AuthorizationException('Conversion history requires the exact owned profile.');
        }

        return array_values(AffiliateConversion::query()
            ->where('affiliate_id', $reference->id)
            ->where('owner_type', $reference->ownerType)
            ->where('owner_id', $reference->ownerId)
            ->where('affiliate_code', $profile->code)
            ->orderBy('id')
            ->get()
            ->map(fn (AffiliateConversion $conversion): array => $conversion->getAttributes())
            ->all());
    }
}
