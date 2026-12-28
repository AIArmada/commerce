<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Identity\Actions;

use AIArmada\Affiliates\Exceptions\SealedIdentityException;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateCredential;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use SensitiveParameter;

final readonly class TouchActivityCredential
{
    public function __construct(private RevalidateIdentitySeal $seal) {}

    public function handle(string $affiliateId, #[SensitiveParameter] string $verifier): bool
    {
        $config = OwnerScopeConfigFactory::fromConfig('affiliates.owner');
        $owner = null;

        if ($config->enabled) {
            $owner = OwnerContext::resolve();
            OwnerContext::assertResolvedOrExplicitGlobal($owner);
        }

        $connection = (new Affiliate)->getConnection();
        if ($connection !== (new AffiliateCredential)->getConnection()) {
            throw new LogicException('Credential activity requires a shared database connection.');
        }

        return $connection->transaction(function () use ($affiliateId, $verifier, $owner, $config): bool {
            $affiliate = Affiliate::query()->forOwner(includeGlobal: false)->whereKey($affiliateId)->lockForUpdate()->first();
            if (! $affiliate instanceof Affiliate) {
                return false;
            }

            if ($config->enabled && ($affiliate->owner_type !== $owner?->getMorphClass()
                || $affiliate->owner_id !== ($owner === null ? null : (string) $owner->getKey()))) {
                return false;
            }

            $credential = AffiliateCredential::query()
                ->forOwner(includeGlobal: false)
                ->where('affiliate_id', $affiliateId)
                ->where('verifier_hash', hash('sha256', $verifier))
                ->lockForUpdate()
                ->first();

            if (! $credential instanceof AffiliateCredential) {
                return false;
            }

            try {
                $this->seal->handle($affiliate, $credential);
            } catch (SealedIdentityException | InvalidArgumentException) {
                return false;
            }

            if (! $credential->forceFill(['last_used_at' => CarbonImmutable::now()])->save()) {
                throw new RuntimeException('Credential activity was not persisted.');
            }

            return true;
        });
    }
}
