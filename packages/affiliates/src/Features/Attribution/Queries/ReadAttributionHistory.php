<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Queries;

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateLifecycleReference;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Auth\Access\AuthorizationException;
use LogicException;

final readonly class ReadAttributionHistory
{
    public function __construct(private AffiliateProfileReader $profiles) {}

    /** @return array{links: list<array<string, mixed>>, attributions: list<array<string, mixed>>, touchpoints: list<array<string, mixed>>} */
    public function handle(AffiliateLifecycleReference $reference): array
    {
        $connection = (new AffiliateAttribution)->getConnection();

        if ($connection !== (new AffiliateLink)->getConnection() || $connection !== (new AffiliateTouchpoint)->getConnection()) {
            throw new LogicException('Attribution history requires a shared database connection.');
        }

        $owner = OwnerContext::resolve();

        if ($owner === null || ! $owner->exists || $owner->getMorphClass() !== $reference->ownerType
            || (string) $owner->getKey() !== $reference->ownerId || $owner->getConnection() !== $connection) {
            throw new AuthorizationException('Attribution history requires the exact persisted owner.');
        }

        $profile = $this->profiles->find($reference->id, spl_object_id($connection));

        if ($profile === null || ! $reference->matches($profile->reference)) {
            throw new AuthorizationException('Attribution history requires the exact owned profile.');
        }

        return [
            'links' => array_values(AffiliateLink::query()
                ->where('affiliate_id', $reference->id)
                ->orderBy('id')
                ->get()
                ->map(fn (AffiliateLink $link): array => $link->getAttributes())
                ->all()),
            'attributions' => array_values(AffiliateAttribution::query()
                ->where('affiliate_id', $reference->id)
                ->where('owner_type', $reference->ownerType)
                ->where('owner_id', $reference->ownerId)
                ->where('affiliate_code', $profile->code)
                ->orderBy('id')
                ->get()
                ->map(fn (AffiliateAttribution $attribution): array => $attribution->getAttributes())
                ->all()),
            'touchpoints' => array_values(AffiliateTouchpoint::query()
                ->where('affiliate_id', $reference->id)
                ->where('owner_type', $reference->ownerType)
                ->where('owner_id', $reference->ownerId)
                ->where('affiliate_code', $profile->code)
                ->orderBy('id')
                ->get()
                ->map(fn (AffiliateTouchpoint $touchpoint): array => $touchpoint->getAttributes())
                ->all()),
        ];
    }
}
