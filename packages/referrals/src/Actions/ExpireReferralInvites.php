<?php

declare(strict_types=1);

namespace AIArmada\Referrals\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\Referrals\Enums\ReferralInviteStatus;
use AIArmada\Referrals\Models\ReferralInvite;
use AIArmada\Referrals\Models\ReferralProgram;
use AIArmada\Referrals\Support\ReferralDatabase;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use RuntimeException;
use Throwable;

final readonly class ExpireReferralInvites
{
    public function handle(CarbonImmutable $now): int
    {
        $config = OwnerScopeConfigFactory::forModelClass(ReferralProgram::class);

        if (! $config->enabled) {
            return $this->expireCurrentOwner($now);
        }

        $typeColumn = $config->ownerTypeColumn;
        $idColumn = $config->ownerIdColumn;
        $pageSize = 500;
        $offset = 0;
        $expiredCount = 0;

        do {
            $ownerTuples = ReferralProgram::query()
                ->withoutOwnerScope()
                ->select([$typeColumn . ' as owner_type', $idColumn . ' as owner_id'])
                ->distinct()
                ->orderBy($typeColumn)
                ->orderBy($idColumn)
                ->offset($offset)
                ->limit($pageSize)
                ->get();

            $expiredCount += OwnerScopeOverride::withoutIncludeGlobal(
                fn (): int => $this->expireEveryOwner($ownerTuples, $now),
            );

            $offset += $pageSize;
        } while ($ownerTuples->count() === $pageSize);

        return $expiredCount;
    }

    /**
     * @param  iterable<ReferralProgram>  $ownerTuples
     */
    private function expireEveryOwner(iterable $ownerTuples, CarbonImmutable $now): int
    {
        $expiredCount = 0;

        foreach ($ownerTuples as $tuple) {
            $ownerType = $tuple->getAttribute('owner_type');
            $ownerId = $tuple->getAttribute('owner_id');

            if ($ownerType === null && $ownerId === null) {
                $expiredCount += OwnerContext::withOwner(null, fn (): int => $this->expireCurrentOwner($now));

                continue;
            }

            if (! is_string($ownerType) || (! is_string($ownerId) && ! is_int($ownerId))) {
                report(new RuntimeException(sprintf('Skipped referral programs with invalid owner [%s:%s].', (string) $ownerType, (string) $ownerId)));

                continue;
            }

            try {
                $owner = OwnerContext::fromTypeAndIdOrFail($ownerType, $ownerId);
            } catch (Throwable) {
                report(new RuntimeException(sprintf('Skipped referral programs with unresolved owner [%s:%s].', $ownerType, (string) $ownerId)));

                continue;
            }

            if ($owner === null) {
                continue;
            }

            $expiredCount += OwnerContext::withOwner($owner, fn (): int => $this->expireCurrentOwner($now));
        }

        return $expiredCount;
    }

    private function expireCurrentOwner(CarbonImmutable $now): int
    {
        $count = 0;

        ReferralInvite::query()
            ->whereIn('program_id', ReferralProgram::query()->select('id'))
            ->whereIn('status', [ReferralInviteStatus::Pending->value, ReferralInviteStatus::Accepted->value])
            ->whereNotNull('expired_at')
            ->where('expired_at', '<=', $now)
            ->chunkById(500, function (Collection $dueInvites) use ($now, &$count): void {
                $count += ReferralDatabase::connection()->transaction(function () use ($dueInvites, $now): int {
                    $invites = ReferralInvite::query()
                        ->whereIn('program_id', ReferralProgram::query()->select('id'))
                        ->whereIn('status', [ReferralInviteStatus::Pending->value, ReferralInviteStatus::Accepted->value])
                        ->whereNotNull('expired_at')
                        ->where('expired_at', '<=', $now)
                        ->whereIn('id', $dueInvites->modelKeys())
                        ->lockForUpdate()
                        ->get();

                    $expired = 0;

                    foreach ($invites as $invite) {
                        $invite->status = ReferralInviteStatus::Expired;

                        if (! $invite->save()) {
                            throw new RuntimeException('Referral invite expiry was cancelled.');
                        }

                        $expired++;
                    }

                    return $expired;
                });
            });

        return $count;
    }
}
