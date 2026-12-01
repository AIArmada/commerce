<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Identity\Queries;

use AIArmada\Affiliates\Features\Identity\Api\AffiliateAccessGuard;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use LogicException;

final readonly class GuardAffiliateAccess implements AffiliateAccessGuard
{
    public function assertConnection(int $connectionIdentity): void
    {
        if (spl_object_id((new Affiliate)->getConnection()) !== $connectionIdentity) {
            throw new LogicException('Affiliate operations require a shared database connection.');
        }
    }

    public function assertCanWrite(string $affiliateId, int $connectionIdentity): void
    {
        $this->assertConnection($connectionIdentity);
        $this->resolve($affiliateId, false);
    }

    public function lockForWrite(string $affiliateId, int $connectionIdentity): void
    {
        $this->assertConnection($connectionIdentity);
        $this->assertTransaction();
        $this->resolve($affiliateId, true);
    }

    public function lockedAffiliate(string $affiliateId): Affiliate
    {
        $this->assertTransaction();

        return $this->resolve($affiliateId, true, ['*']);
    }

    private function assertTransaction(): void
    {
        if ((new Affiliate)->getConnection()->transactionLevel() < 1) {
            throw new LogicException('Affiliate write locks require an active transaction.');
        }
    }

    /** @param list<string> $columns */
    private function resolve(string $affiliateId, bool $lock, array $columns = ['id']): Affiliate
    {
        if (! Str::isUuid($affiliateId)) {
            throw (new ModelNotFoundException)->setModel(Affiliate::class, [$affiliateId]);
        }

        $query = Affiliate::query()->forOwner(includeGlobal: false)->whereKey($affiliateId);

        if ($lock) {
            $query->lockForUpdate();
        }

        $affiliate = $query->first($columns);

        if ($affiliate !== null) {
            return $affiliate;
        }

        if (OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
            throw new AuthorizationException('Referenced record is not accessible in the current owner scope.');
        }

        throw (new ModelNotFoundException)->setModel(Affiliate::class, [$affiliateId]);
    }
}
