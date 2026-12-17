<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Queries;

use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentRemovalGuard;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateCustomerAssignment;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;

final readonly class AssertNoLiveCustomerAssignment implements CustomerAssignmentRemovalGuard
{
    public function hasLiveAssignments(string $affiliateId, int $connectionIdentity): bool
    {
        if (spl_object_id((new AffiliateCustomerAssignment)->getConnection()) !== $connectionIdentity) {
            throw new LogicException('Affiliate deletion requires a shared database connection.');
        }

        $identity = app(AffiliateProfileReader::class)->lock($affiliateId, $connectionIdentity, includeGlobal: true);

        if ($identity === null) {
            throw new LogicException('Customer assignment affiliate is unavailable in the assignment owner scope.');
        }

        return AffiliateCustomerAssignment::query()
            ->withoutOwnerScope()
            ->where('affiliate_id', $affiliateId)
            ->usableAt(CarbonImmutable::now()->utc())
            ->exists();
    }

    public function assertCanRemove(string $affiliateId, int $connectionIdentity): void
    {
        if ($this->hasLiveAssignments($affiliateId, $connectionIdentity)) {
            throw ValidationException::withMessages(['affiliate' => 'An affiliate with a live customer assignment cannot be deleted.']);
        }
    }

    public function excludeAffiliatesWithLiveAssignments(Builder $query, int $connectionIdentity): Builder
    {
        $affiliate = $this->affiliateModel($query->getModel());
        $connection = (new AffiliateCustomerAssignment)->getConnection();

        if (spl_object_id($connection) !== $connectionIdentity || $query->getConnection() !== $connection) {
            throw new LogicException('Affiliate operations require a shared database connection.');
        }

        $assignments = new AffiliateCustomerAssignment;

        $live = AffiliateCustomerAssignment::query()
            ->withoutOwnerScope()
            ->usableAt(CarbonImmutable::now()->utc())
            ->whereColumn($assignments->qualifyColumn('affiliate_id'), $affiliate->qualifyColumn('id'));

        return $query->whereNotExists($live->getQuery());
    }

    private function affiliateModel(Model $model): Affiliate
    {
        if (! $model instanceof Affiliate) {
            throw new InvalidArgumentException('Live customer assignment exclusion requires an affiliate query.');
        }

        return $model;
    }
}
