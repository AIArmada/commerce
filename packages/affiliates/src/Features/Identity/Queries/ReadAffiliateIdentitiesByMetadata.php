<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Identity\Queries;

use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateClaim;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use LogicException;

final readonly class ReadAffiliateIdentitiesByMetadata
{
    /** @param array<string, mixed> $metadata */
    public function firstOwnedId(Model $owner, array $metadata): ?string
    {
        $this->assertPersistedIdentity($owner);
        $this->assertMetadata($metadata);
        $config = OwnerScopeConfigFactory::forModelClass(Affiliate::class);

        $id = Affiliate::query()
            ->forOwner($owner)
            ->where($config->ownerTypeColumn, $owner->getMorphClass())
            ->where($config->ownerIdColumn, $owner->getKey())
            ->whereJsonContains('metadata', $metadata)
            ->orderBy('id')
            ->value('id');

        return is_string($id) ? $id : null;
    }

    /**
     * @param array<string, mixed> $metadata
     * @return list<string>
     */
    public function activeGlobalIdsForClaimant(Model $claimant, array $metadata): array
    {
        $this->assertPersistedIdentity($claimant);
        $this->assertMetadata($metadata);

        return array_values(AffiliateClaim::query()
            ->globalOnly()
            ->where('claimant_type', $claimant->getMorphClass())
            ->where('claimant_id', (string) $claimant->getKey())
            ->where('status', 'active')
            ->whereNull('revoked_at')
            ->whereHas('affiliate', static function (Builder $query) use ($metadata): void {
                $query->globalOnly()->whereJsonContains('metadata', $metadata);
            })
            ->orderBy('affiliate_id')
            ->pluck('affiliate_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->unique()
            ->all());
    }

    private function assertPersistedIdentity(Model $identity): void
    {
        if (! $identity->exists || $identity->getKey() === null) {
            throw new InvalidArgumentException('A persisted identity is required.');
        }

        if ($identity->getConnection() !== (new Affiliate)->getConnection()
            || $identity->getConnection() !== (new AffiliateClaim)->getConnection()) {
            throw new LogicException('Affiliate identity reads require a shared database connection.');
        }
    }

    /** @param array<string, mixed> $metadata */
    private function assertMetadata(array $metadata): void
    {
        if ($metadata === []) {
            throw new InvalidArgumentException('An explicit metadata selection is required.');
        }
    }
}
