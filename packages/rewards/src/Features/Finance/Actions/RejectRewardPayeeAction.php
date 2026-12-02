<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Finance\Actions;

use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\Rewards\Enums\RewardPayeeStatus;
use AIArmada\Rewards\Features\Finance\Models\RewardPayee;
use AIArmada\Rewards\Support\RewardLedgerEntries;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

/**
 * Staff rejection of a pending payee registration, with reason evidence.
 * Only Pending rows reject; the recipient keeps any live Verified
 * destination and may register again.
 */
final readonly class RejectRewardPayeeAction
{
    use AsAction;

    public function handle(
        RewardPayee $payee,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        string $reason,
        ?CarbonInterface $decidedAt = null,
    ): RewardPayee {
        RewardLedgerEntries::assertActor($actorType, $actorId, $actorRole);

        if ($actorType !== 'user' || ! in_array($actorRole, ['staff', 'admin'], true)) {
            throw new InvalidArgumentException('Payee rejection requires a staff/admin user identity.');
        }

        $reason = mb_trim($reason);

        if ($reason === '' || mb_strlen($reason) > 2000) {
            throw new InvalidArgumentException('Payee rejection needs a reason of 1..2000 characters.');
        }

        $decided = $decidedAt === null
            ? CarbonImmutable::now('UTC')
            : CarbonImmutable::parse($decidedAt)->setTimezone('UTC');

        $id = $payee->getKey();

        if (! is_string($id) || ! Str::isUuid($id)) {
            throw new InvalidArgumentException('Payee identifier must be a UUID.');
        }

        return (new RewardPayee)->getConnection()->transaction(function () use ($id, $actorId, $reason, $decided): RewardPayee {
            $locked = OwnerScopeOverride::withoutIncludeGlobal(fn (): RewardPayee => RewardPayee::query()->whereKey($id)->lockForUpdate()->firstOrFail());

            if ($locked->status !== RewardPayeeStatus::Pending) {
                throw new InvalidArgumentException('Only a pending payee registration can be rejected.');
            }

            if ($actorId === (string) $locked->recipient_id) {
                throw new InvalidArgumentException('Payee self-decision is prohibited: the decider must not be the recipient.');
            }

            $evidence = $locked->evidence ?? [];
            $evidence['rejection_reason'] = $reason;
            $evidence['decided_by'] = $actorId;

            if (! $locked->forceFill([
                'status' => RewardPayeeStatus::Rejected,
                'evidence' => $evidence,
                'rejected_at' => $decided,
            ])->save()) {
                throw new RuntimeException('Payee rejection was cancelled.');
            }

            return $locked;
        });
    }
}
