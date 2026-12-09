<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Identity\Actions;

use AIArmada\Affiliates\Features\Identity\Models\AffiliateClaim;
use Carbon\CarbonImmutable;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

/**
 * Revoke a claim. The row is preserved as history: a revoked claim still
 * seals the affiliate and is never re-claimable or reassignable.
 */
final readonly class RevokeAffiliateClaim
{
    use AsAction;

    public function handle(AffiliateClaim $claim): void
    {
        $claim->getConnection()->transaction(function () use ($claim): void {
            $locked = AffiliateClaim::query()->lockForUpdate()->whereKey($claim->getKey())->firstOrFail();

            if (! $locked->isActive()) {
                return;
            }

            if (! $locked->forceFill(['status' => 'revoked', 'revoked_at' => CarbonImmutable::now()])->save()) {
                throw new RuntimeException('Affiliate claim revocation was vetoed.');
            }
        });
    }
}
