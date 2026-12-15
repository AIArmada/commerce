<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Actions;

use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventCorrectionClaims;
use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventIdentityConflict;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedMerchantCorrection;
use AIArmada\Affiliates\Features\Attribution\Models\MerchantEventCorrection;
use AIArmada\Affiliates\Features\Attribution\Models\MerchantEventPosting;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Database\QueryException;
use RuntimeException;

final class ClaimMerchantEventCorrection implements MerchantEventCorrectionClaims
{
    public function assertOrClaim(VerifiedMerchantCorrection $correction, string $route): void
    {
        $connection = (new MerchantEventCorrection)->getConnection();

        if ((new MerchantEventPosting)->getConnection() !== $connection) {
            throw new RuntimeException('Merchant correction claims require a shared database connection.');
        }

        OwnerContext::withOwner(null, static function () use ($connection, $correction, $route): void {
            $connection->transaction(static function () use ($correction, $route): void {
                self::assertOriginal($correction, $route);

                try {
                    $claim = MerchantEventCorrection::query()->firstOrCreate(
                        ['identity_key' => $correction->identityKey()],
                        [
                            'reference_key' => $correction->referenceKey(),
                            'original_identity_key' => $correction->originalIdentityKey(),
                            'terms_hash' => $correction->termsHash(),
                            'route' => $route,
                        ],
                    );
                } catch (QueryException $exception) {
                    if ((string) ($exception->errorInfo[0] ?? $exception->getCode()) !== '23505') {
                        throw $exception;
                    }

                    throw new MerchantEventIdentityConflict('Verified correction reference is already bound to another provider identity.', previous: $exception);
                }

                self::assertTerms($claim, $correction, $route);
            }, attempts: 3);
        });
    }

    public function assertClaimed(VerifiedMerchantCorrection $correction, string $route, int $connectionIdentity): void
    {
        $connection = (new MerchantEventCorrection)->getConnection();

        if (spl_object_id($connection) !== $connectionIdentity || $connection !== (new MerchantEventPosting)->getConnection()
            || $connection->transactionLevel() === 0) {
            throw new RuntimeException('Merchant correction acceptance requires a shared database transaction.');
        }

        OwnerContext::withOwner(null, static function () use ($correction, $route): void {
            self::assertOriginal($correction, $route);
            self::assertTerms(MerchantEventCorrection::query()->where('identity_key', $correction->identityKey())->first(), $correction, $route);
        });
    }

    private static function assertOriginal(VerifiedMerchantCorrection $correction, string $route): void
    {
        $original = MerchantEventPosting::query()->where('commercial_key', $correction->commercialKey())->first();

        if ($original === null || $original->identity_key !== $correction->originalIdentityKey() || $original->route !== $route) {
            throw new MerchantEventIdentityConflict('Verified correction does not match the original financial posting route.');
        }
    }

    private static function assertTerms(?MerchantEventCorrection $claim, VerifiedMerchantCorrection $correction, string $route): void
    {
        if ($claim === null || ! $claim->exists || $claim->reference_key !== $correction->referenceKey()
            || $claim->original_identity_key !== $correction->originalIdentityKey() || $claim->terms_hash !== $correction->termsHash()
            || $claim->route !== $route) {
            throw new MerchantEventIdentityConflict('Merchant correction has not been independently claimed with these exact terms.');
        }
    }
}
