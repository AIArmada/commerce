<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Actions;

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateLifecycleReference;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use LogicException;

final readonly class DisarmAffiliateTracking
{
    public function __construct(private AffiliateProfileReader $profiles) {}

    public function handle(AffiliateLifecycleReference $reference, bool $expireAttributions): void
    {
        $connection = (new AffiliateLink)->getConnection();

        if ($connection !== (new AffiliateAttribution)->getConnection()) {
            throw new LogicException('Tracking disarm requires a shared database connection.');
        }

        $connection->transaction(function () use ($reference, $expireAttributions, $connection): void {
            $profile = $this->profiles->lock($reference->id, spl_object_id($connection));

            if ($profile === null || ! $reference->matches($profile->reference)) {
                throw new AuthorizationException('Affiliate reference is outside the authorized identity.');
            }

            $now = CarbonImmutable::now();

            AffiliateLink::query()
                ->where('affiliate_id', $reference->id)
                ->whereNull('deactivated_at')
                ->update(['deactivated_at' => $now]);

            if ($expireAttributions) {
                AffiliateAttribution::query()
                    ->where('affiliate_id', $reference->id)
                    ->where('owner_type', $reference->ownerType)
                    ->where('owner_id', $reference->ownerId)
                    ->where(static fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $now))
                    ->update(['expires_at' => $now]);
            }
        });
    }
}
