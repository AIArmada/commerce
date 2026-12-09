<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Identity\Actions;

use AIArmada\Affiliates\Exceptions\SealedIdentityException;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateOwnershipCapability;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use LogicException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

/**
 * Issue a one-time ownership capability for an affiliate. While an active
 * capability exists, no replacement is issued: a lost capability is
 * permanently unverifiable.
 */
final readonly class IssueOwnershipCapability
{
    use AsAction;

    /**
     * @param  array{ttl_days?: int, expires_at?: CarbonImmutable, label?: string}  $options
     * @return array{capability: AffiliateOwnershipCapability, plaintext_secret: string}
     */
    public function handle(Affiliate $affiliate, array $options = []): array
    {
        $connection = $affiliate->getConnection();
        if ($connection !== (new AffiliateOwnershipCapability)->getConnection() || $connection !== (new Affiliate)->getConnection()) {
            throw new LogicException('Identity proof issuance requires a shared database connection.');
        }

        return $connection->transaction(function () use ($affiliate, $options): array {
            $affiliate = Affiliate::query()->whereKey($affiliate->getKey())->lockForUpdate()->firstOrFail();
            if ($affiliate->identity_sealed_at !== null) {
                throw SealedIdentityException::forAffiliate((string) $affiliate->getKey());
            }

            $now = CarbonImmutable::now();

            $activeExists = AffiliateOwnershipCapability::query()
                ->where('affiliate_id', $affiliate->getKey())
                ->where('status', 'active')
                ->whereNull('revoked_at')
                ->whereNull('consumed_at')
                ->where(static fn ($query): mixed => $query->whereNull('expires_at')->orWhere('expires_at', '>', $now))
                ->exists();

            if ($activeExists) {
                throw new InvalidArgumentException('An active ownership capability already exists for this affiliate.');
            }

            $secret = bin2hex(random_bytes(32));
            $expiresAt = $options['expires_at'] ?? $now->addDays((int) ($options['ttl_days'] ?? 30));

            $capability = new AffiliateOwnershipCapability([
                'affiliate_id' => $affiliate->getKey(),
                'owner_type' => $affiliate->owner_type,
                'owner_id' => $affiliate->owner_id,
                'verifier_hash' => hash('sha256', $secret),
                'status' => 'active',
                'label' => $options['label'] ?? null,
                'issued_at' => $now,
                'expires_at' => $expiresAt,
            ]);

            if (! $capability->save()) {
                throw new RuntimeException('Identity proof issuance was vetoed.');
            }

            return ['capability' => $capability, 'plaintext_secret' => $secret];
        });
    }
}
