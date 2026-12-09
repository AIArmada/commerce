<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Identity\Actions;

use AIArmada\Affiliates\Features\Identity\Api\AffiliateLifecycleReference;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateCredential;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use LogicException;
use RuntimeException;

final readonly class RevokeAffiliateActivityCredentials
{
    public function handle(AffiliateLifecycleReference $reference): void
    {
        $connection = (new Affiliate)->getConnection();

        if ($connection !== (new AffiliateCredential)->getConnection()) {
            throw new LogicException('Credential revocation requires a shared database connection.');
        }

        $connection->transaction(function () use ($reference): void {
            $affiliate = Affiliate::query()->forOwner(includeGlobal: false)->lockForUpdate()->findOrFail($reference->id);

            if (! $reference->matches($affiliate->lifecycleReference())) {
                throw new AuthorizationException('Affiliate reference is outside the authorized identity.');
            }

            $now = CarbonImmutable::now();

            AffiliateCredential::query()
                ->where('affiliate_id', $reference->id)
                ->where('owner_type', $reference->ownerType)
                ->where('owner_id', $reference->ownerId)
                ->where('status', 'active')
                ->lockForUpdate()
                ->eachById(static function (AffiliateCredential $credential) use ($now): void {
                    if (! $credential->forceFill(['status' => 'revoked', 'revoked_at' => $now])->save()) {
                        throw new RuntimeException('Credential revocation was vetoed.');
                    }
                });
        });
    }
}
