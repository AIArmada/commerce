<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\Queries;

use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Features\Programs\Api\ProgramCommissionTerms;
use AIArmada\Affiliates\Features\Programs\Api\ProgramReferenceReader;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

final readonly class ProgramReferenceQuery implements ProgramReferenceReader
{
    public function commissionTerms(string $id, int $connectionIdentity, ?CarbonImmutable $at = null, bool $lock = true): ProgramCommissionTerms
    {
        $connection = (new AffiliateProgram)->getConnection();
        $this->assertSharedConnection($connectionIdentity);

        if ($lock && $connection->transactionLevel() < 1) {
            throw new LogicException('Commission terms require an active database transaction.');
        }

        if (! Str::isUuid($id)) {
            throw (new ModelNotFoundException)->setModel(AffiliateProgram::class, [$id]);
        }

        $program = AffiliateProgram::query()
            ->when($lock, static fn ($query) => $query->sharedLock())
            ->findOrFail($id);

        return $this->projectTerms($program, $at ?? CarbonImmutable::now());
    }

    public function projectTerms(AffiliateProgram $program, CarbonImmutable $at): ProgramCommissionTerms
    {
        return new ProgramCommissionTerms(
            $program->commission_type,
            $program->default_commission_rate_basis_points,
            mb_strtoupper((string) ($program->getAttribute('currency') ?? config('affiliates.currency.default', 'MYR'))),
            $program->status === ProgramStatus::Active
                && ($program->starts_at === null || $program->starts_at->lessThanOrEqualTo($at))
                && ($program->ends_at === null || $program->ends_at->greaterThanOrEqualTo($at)),
        );
    }

    public function assertReadable(string $id): void
    {
        if (! Str::isUuid($id)) {
            throw (new ModelNotFoundException)->setModel(AffiliateProgram::class, [$id]);
        }

        AffiliateProgram::query()->findOrFail($id);
    }

    public function assertSharedConnection(int $connectionIdentity): void
    {
        if (spl_object_id((new AffiliateProgram)->getConnection()) !== $connectionIdentity) {
            throw new LogicException('Program references require a shared database connection.');
        }
    }

    public function assertWritable(string $id, int $connectionIdentity): void
    {
        $this->assertSharedConnection($connectionIdentity);

        if (! Str::isUuid($id)) {
            throw new AuthorizationException('Invalid program reference.');
        }

        if (OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
            OwnerWriteGuard::findOrFailForOwner(AffiliateProgram::class, $id);

            return;
        }

        $this->assertReadable($id);
    }

    public function lockForAdministration(string $id, int $connectionIdentity): void
    {
        $connection = (new AffiliateProgram)->getConnection();

        if (spl_object_id($connection) !== $connectionIdentity || $connection->transactionLevel() < 1) {
            throw new LogicException('Program administration requires a shared active database transaction.');
        }

        if (! Str::isUuid($id)) {
            throw (new ModelNotFoundException)->setModel(AffiliateProgram::class, [$id]);
        }

        if (OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
            OwnerWriteGuard::findOrFailForOwner(AffiliateProgram::class, $id);
        }

        AffiliateProgram::query()->lockForUpdate()->findOrFail($id);
    }

    public function existsForOwner(string $id, ?string $ownerType, string | int | null $ownerId, int $connectionIdentity, bool $includeGlobal = false): bool
    {
        $this->assertSharedConnection($connectionIdentity);

        if (! Str::isUuid($id)) {
            return false;
        }

        if (! OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
            return AffiliateProgram::query()->whereKey($id)->exists();
        }

        $owner = OwnerContext::fromTypeAndId($ownerType, $ownerId);

        return AffiliateProgram::query()->forOwner($owner, $includeGlobal)->whereKey($id)->exists();
    }

    public function exists(string $id): bool
    {
        if (! Str::isUuid($id)) {
            return false;
        }

        if (! OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
            return AffiliateProgram::query()->whereKey($id)->exists();
        }

        try {
            OwnerWriteGuard::findOrFailForOwner(
                AffiliateProgram::class,
                $id,
                includeGlobal: OwnerScopeConfigFactory::fromConfig('affiliates.owner')->includeGlobal,
            );

            return true;
        } catch (AuthorizationException | InvalidArgumentException | RuntimeException) {
            return false;
        }
    }

    /** @return array<string, string> */
    public function options(string $search = '', int $limit = 50, ?bool $includeGlobal = null): array
    {
        $query = AffiliateProgram::query()->forOwner(includeGlobal: $includeGlobal ?? OwnerScopeConfigFactory::fromConfig('affiliates.owner')->includeGlobal);
        $search = mb_trim($search);

        if ($search !== '') {
            $query->where(function ($builder) use ($search): void {
                LikeSearch::whereLike($builder, 'name', LikeSearch::contains($search));
            });
        }

        /** @var array<string, string> $options */
        $options = $query->orderBy('name')->orderBy('id')->limit(max(1, min(100, $limit)))->pluck('name', 'id')->all();

        return $options;
    }

    public function labels(array $ids, ?bool $includeGlobal = null): array
    {
        $ids = array_values(array_filter($ids, Str::isUuid(...)));

        if ($ids === []) {
            return [];
        }

        /** @var array<string, string> $labels */
        $labels = AffiliateProgram::query()
            ->forOwner(includeGlobal: $includeGlobal ?? OwnerScopeConfigFactory::fromConfig('affiliates.owner')->includeGlobal)
            ->whereKey($ids)
            ->pluck('name', 'id')
            ->all();

        return $labels;
    }

    public function label(string $id, ?bool $includeGlobal = null): ?string
    {
        return $this->labels([$id], $includeGlobal)[$id] ?? null;
    }
}
