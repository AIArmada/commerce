<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Identity\Queries;

use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateClaim;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use InvalidArgumentException;
use LogicException;

final readonly class ReadAffiliateIdentitiesByMetadata
{
    /** @param  array<string, mixed>  $metadata */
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
     * @param  array<string, mixed>  $metadata
     * @return list<string>
     */
    public function activeGlobalIdsForClaimant(Model $claimant, array $metadata): array
    {
        $this->assertPersistedIdentity($claimant);
        $this->assertMetadata($metadata);

        return array_values($this->activeClaims($claimant->getMorphClass(), $metadata)
            ->where('claimant_id', (string) $claimant->getKey())
            ->orderBy('affiliate_id')
            ->pluck('affiliate_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->unique()
            ->all());
    }

    /** @param  array<string, mixed>  $metadata */
    public function activeGlobalClaimIdsForType(string $claimantType, array $metadata): QueryBuilder
    {
        if (OwnerContext::isExplicitGlobal() === false) {
            throw new AuthorizationException('Cross-owner claim reporting requires explicit global context.');
        }

        $this->assertMetadata($metadata);

        if ($claimantType === '') {
            throw new InvalidArgumentException('An explicit claimant type is required.');
        }

        return $this->activeClaims($claimantType, $metadata)
            ->select((new AffiliateClaim)->getQualifiedKeyName())
            ->toBase();
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return Builder<AffiliateClaim>
     */
    private function activeClaims(string $claimantType, array $metadata): Builder
    {
        if ((new Affiliate)->getConnection() !== (new AffiliateClaim)->getConnection()) {
            throw new LogicException('Affiliate identity reads require a shared database connection.');
        }

        return AffiliateClaim::query()
            ->globalOnly()
            ->where('claimant_type', $claimantType)
            ->where('status', 'active')
            ->whereNull('revoked_at')
            ->whereHas('affiliate', static function (Builder $query) use ($metadata): void {
                $query->globalOnly()->whereJsonContains('metadata', $metadata);
            });
    }

    private function assertPersistedIdentity(Model $identity): void
    {
        if ($identity->exists === false || $identity->getKey() === null) {
            throw new InvalidArgumentException('A persisted identity is required.');
        }

        if ($identity->getConnection() !== (new Affiliate)->getConnection()
            || $identity->getConnection() !== (new AffiliateClaim)->getConnection()) {
            throw new LogicException('Affiliate identity reads require a shared database connection.');
        }
    }

    /** @param  array<string, mixed>  $metadata */
    private function assertMetadata(array $metadata): void
    {
        if ($metadata === []) {
            throw new InvalidArgumentException('An explicit metadata selection is required.');
        }
    }
}
