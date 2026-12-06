<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Identity\Actions;

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Identity\Api\GlobalAffiliateIdentityData;
use AIArmada\Affiliates\Features\Identity\Api\IssuedGlobalAffiliateIdentity;
use AIArmada\Affiliates\Features\Identity\Api\IssuedIdentityProof;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateCredential;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateOwnershipCapability;
use AIArmada\Affiliates\States\Active;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

final readonly class CreateGlobalAffiliateIdentity
{
    public function __construct(
        private IssueActivityCredential $activity,
        private IssueOwnershipCapability $ownership,
    ) {}

    public function handle(GlobalAffiliateIdentityData $data): IssuedGlobalAffiliateIdentity
    {
        if (! OwnerContext::isExplicitGlobal() || mb_trim($data->code) === '' || mb_trim($data->name) === ''
            || mb_trim($data->purpose) === '' || mb_strtolower(mb_trim($data->purpose)) === Affiliate::PURPOSE_GENERAL
            || $data->identityMarker === [] || $data->activityCredentialTtlDays < 1 || $data->ownershipCapabilityTtlDays < 1) {
            throw new InvalidArgumentException('Explicit global scope and a non-commercial identity with positive proof lifetimes are required.');
        }

        $connection = (new Affiliate)->getConnection();
        if ($connection !== (new AffiliateCredential)->getConnection()
            || $connection !== (new AffiliateOwnershipCapability)->getConnection()) {
            throw new LogicException('Identity provisioning requires a shared database connection.');
        }

        return $connection->transaction(function () use ($data): IssuedGlobalAffiliateIdentity {
            $now = CarbonImmutable::now();
            $affiliate = new Affiliate([
                'code' => $data->code,
                'name' => $data->name,
                'description' => $data->description,
                'purpose' => $data->purpose,
                'metadata' => $data->identityMarker,
                'status' => Active::class,
                'commission_type' => CommissionType::Percentage,
                'commission_rate' => 0,
                'currency' => (string) config('affiliates.currency.default', 'MYR'),
                'activated_at' => $now,
            ]);

            if (! $affiliate->save() || $affiliate->owner_type !== null || $affiliate->owner_id !== null) {
                throw new RuntimeException('Global affiliate identity creation failed.');
            }

            $activity = $this->activity->handle($affiliate, ['ttl_days' => $data->activityCredentialTtlDays]);
            $ownership = $this->ownership->handle($affiliate, ['ttl_days' => $data->ownershipCapabilityTtlDays]);

            return new IssuedGlobalAffiliateIdentity(
                (string) $affiliate->getKey(),
                new IssuedIdentityProof(
                    (string) $activity['credential']->getKey(),
                    $activity['plaintext_secret'],
                    $activity['credential']->expires_at?->toImmutable(),
                ),
                new IssuedIdentityProof(
                    (string) $ownership['capability']->getKey(),
                    $ownership['plaintext_secret'],
                    $ownership['capability']->expires_at?->toImmutable(),
                ),
            );
        });
    }
}
