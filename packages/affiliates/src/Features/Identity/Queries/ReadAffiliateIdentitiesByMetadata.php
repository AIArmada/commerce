<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Identity\Queries;

use AIArmada\Affiliates\Features\Identity\Api\AffiliateMetadataSelectionReader;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateReportingIdentity;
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

final readonly class ReadAffiliateIdentitiesByMetadata implements AffiliateMetadataSelectionReader
{
    public function globalMatchingIdsQuery(array $selections, int $connectionIdentity, ?string $factTable = null): QueryBuilder
    {
        $affiliate = new Affiliate;
        $connection = $affiliate->getConnection();

        if ($connectionIdentity !== spl_object_id($connection)) {
            throw new LogicException('Affiliate identity selection requires a shared database connection.');
        }

        $this->assertGlobalSelection($selections);

        $query = $connection->table('affiliates')
            ->select($affiliate->getQualifiedKeyName())
            ->where(static function (QueryBuilder $query): void {
                $query->where(static function (QueryBuilder $global): void {
                    $global->whereNull('owner_type')->whereNull('owner_id');
                })->orWhere(static function (QueryBuilder $owned): void {
                    $owned->whereNotNull('owner_type')->whereNotNull('owner_id');
                });
            })
            ->where(static function (QueryBuilder $query) use ($selections): void {
                foreach ($selections as $metadata) {
                    $query->orWhereJsonContains('metadata', $metadata);
                }
            });

        if ($factTable !== null) {
            foreach (['owner_type', 'owner_id'] as $column) {
                $identityColumn = $affiliate->qualifyColumn($column);
                $factColumn = $factTable.'.'.$column;
                $query->where(static function (QueryBuilder $match) use ($identityColumn, $factColumn): void {
                    $match->whereColumn($identityColumn, $factColumn)
                        ->orWhere(static function (QueryBuilder $global) use ($identityColumn, $factColumn): void {
                            $global->whereNull($identityColumn)->whereNull($factColumn);
                        });
                });
            }
        }

        return $query;
    }

    /** @param  list<array<string, mixed>>  $selections */
    public function findGlobalMatching(string $id, array $selections): ?Affiliate
    {
        return $this->globalSelection($selections)->whereKey($id)->first();
    }

    /**
     * @param  list<array<string, mixed>>  $selections
     * @return list<string>
     */
    public function globalIdsMatchingMetadata(array $selections): array
    {
        return array_values($this->globalSelection($selections)
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    /**
     * @param  list<string>  $ids
     * @param  list<array<string, mixed>>  $selections
     * @return array<string, AffiliateReportingIdentity>
     */
    public function globalReportingIdentities(array $ids, array $selections): array
    {
        return $this->globalSelection($selections)
            ->whereKey($ids)
            ->select(['id', 'code', 'name', 'owner_type', 'owner_id'])
            ->get()
            ->mapWithKeys(static fn (Affiliate $affiliate): array => [
                $affiliate->id => new AffiliateReportingIdentity(
                    $affiliate->lifecycleReference(),
                    $affiliate->code,
                    $affiliate->name,
                    $affiliate->contact_email,
                ),
            ])
            ->all();
    }

    /**
     * @param  list<array<string, mixed>>  $selections
     * @return Builder<Affiliate>
     */
    /** @param  list<array<string, mixed>>  $selections */
    private function assertGlobalSelection(array $selections): void
    {
        if (! OwnerContext::isExplicitGlobal()) {
            throw new AuthorizationException('Cross-owner profile reporting requires explicit global context.');
        }

        if ($selections === []) {
            throw new InvalidArgumentException('An explicit metadata selection is required.');
        }

        foreach ($selections as $metadata) {
            $this->assertMetadata($metadata);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $selections
     * @return Builder<Affiliate>
     */
    private function globalSelection(array $selections): Builder
    {
        $this->assertGlobalSelection($selections);

        return Affiliate::query()->withoutOwnerScope()
            ->where(static function (Builder $query): void {
                $query->where(static function (Builder $global): void {
                    $global->whereNull('owner_type')->whereNull('owner_id');
                })->orWhere(static function (Builder $owned): void {
                    $owned->whereNotNull('owner_type')->whereNotNull('owner_id');
                });
            })
            ->where(static function (Builder $query) use ($selections): void {
                foreach ($selections as $metadata) {
                    $query->orWhereJsonContains('metadata', $metadata);
                }
            });
    }

    /** @param  array<string, mixed>  $metadata */
    public function firstOwnedId(Model $owner, array $metadata): ?string
    {
        $this->assertPersistedIdentity($owner);
        $this->assertMetadata($metadata);
        $config = OwnerScopeConfigFactory::forModelClass(Affiliate::class);

        $id = Affiliate::query()
            ->forOwner($owner)
            ->where($config->ownerTypeColumn, $owner->getMorphClass())
            ->where($config->ownerIdColumn, (string) $owner->getKey())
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

    /**
     * @param  array<string, mixed>  $metadata
     * @return Builder<AffiliateClaim>
     */
    public function activeGlobalClaimIdsForType(string $claimantType, array $metadata): Builder
    {
        if (! OwnerContext::isExplicitGlobal()) {
            throw new AuthorizationException('Cross-owner claim reporting requires explicit global context.');
        }

        $this->assertMetadata($metadata);

        if ($claimantType === '') {
            throw new InvalidArgumentException('An explicit claimant type is required.');
        }

        return $this->activeClaims($claimantType, $metadata)
            ->select((new AffiliateClaim)->getQualifiedKeyName());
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
        if (! $identity->exists || $identity->getKey() === null) {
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
